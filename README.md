# Chat — real-time messaging, video & voice calls

A one-to-one chat app built on **Laravel 13** with a **Ratchet WebSocket server** for real-time messaging and **WebRTC** for video/voice calls.

- Live messages with **sent / delivered / read** ticks
- **Unread counts**, **online status**, **"typing…"** indicator
- **Video & voice calls** directly between browsers, tuned for low delay
- **Mobile-friendly**: separate list/chat screens on phones, collapsible sidebar on desktop
- Auto-reconnect, drafts per chat, emoji picker, date separators

---

## Table of contents

1. [Quick start](#1-quick-start)
2. [Architecture](#2-architecture)
3. [Project structure](#3-project-structure)
4. [Configuration (.env)](#4-configuration-env)
5. [How it works — the flows](#5-how-it-works--the-flows)
   - [5.1 Login and socket connection](#51-login-and-socket-connection)
   - [5.2 Sending a message](#52-sending-a-message)
   - [5.3 Message ticks: sent → delivered → read](#53-message-ticks-sent--delivered--read)
   - [5.4 Unread counts](#54-unread-counts)
   - [5.5 Online status and typing](#55-online-status-and-typing)
   - [5.6 Video / voice calls](#56-video--voice-calls)
   - [5.7 Reconnecting](#57-reconnecting)
6. [WebSocket protocol reference](#6-websocket-protocol-reference)
7. [HTTP routes](#7-http-routes)
8. [Database](#8-database)
9. [Frontend (UI) behaviour](#9-frontend-ui-behaviour)
10. [Testing calls locally](#10-testing-calls-locally)
11. [Troubleshooting](#11-troubleshooting)
12. [Deploying to production](#12-deploying-to-production)
13. [Clone and use it — step by step](#13-clone-and-use-it--step-by-step)

---

## 1. Quick start

**Requirements:** PHP 8.3+, Composer, MySQL, Node.js (only for Vite / `composer run dev`).

```bash
composer install
cp .env.example .env          # then set DB_* for your MySQL
php artisan key:generate
php artisan migrate
```

Create a couple of users to chat with:

```bash
php artisan tinker
>>> App\Models\User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'password' => 'secret123']);
>>> App\Models\User::create(['name' => 'Bob',   'email' => 'bob@example.com',   'password' => 'secret123']);
```

Run everything (web server, queue, Vite **and** the WebSocket server) with one command:

```bash
composer run dev
```

Or run the two servers the chat needs yourself, in two terminals:

```bash
php artisan serve           # web app  → http://localhost:8000
php artisan chat:serve      # sockets  → ws://localhost:8080
```

Open http://localhost:8000, log in as Alice, and in a private window log in as Bob.

> ⚠️ **Restart `php artisan chat:serve` after every change to its PHP code** (`app/Chat/*`, `app/Console/Commands/ChatServe.php`, models it uses).
> It is a long-running process: it loads the code once at start-up and keeps running the old version until restarted.
> Changes to the web app (controllers, views, `public/assets/js/chatjs.js`) only need a browser refresh (Ctrl+F5).

---

## 2. Architecture

There are **two servers** and **two kinds of traffic**:

```mermaid
flowchart LR
    subgraph Browser A
        UA[Chat page<br/>chatjs.js]
    end
    subgraph Browser B
        UB[Chat page<br/>chatjs.js]
    end

    subgraph Server
        WEB["Laravel web app<br/>php artisan serve :8000<br/>(pages, history, login)"]
        WS["WebSocket server<br/>php artisan chat:serve :8080<br/>(live events, call signaling)"]
        DB[(MySQL<br/>users, messages)]
        CACHE[(Cache<br/>one-time socket tokens)]
    end

    UA -- HTTP --> WEB
    UB -- HTTP --> WEB
    UA <-- WebSocket --> WS
    UB <-- WebSocket --> WS
    WEB --> DB
    WS --> DB
    WEB -- writes token --> CACHE
    WS -- reads token --> CACHE
    UA <-. "audio / video - WebRTC, peer-to-peer" .-> UB
```

| Part | What it does | Why |
|---|---|---|
| **Laravel web app** (`:8000`) | Login, the chat page, chat list, message history, marking messages read, issuing socket tokens | Normal request/response work; uses the session cookie for auth |
| **WebSocket server** (`:8080`) | Keeps a live connection to every open tab: pushes new messages, ticks, online/typing status, and relays call setup messages | HTTP can't push to the browser; a socket can, instantly |
| **MySQL** | Stores users and messages (with `delivered_at` / `read_at`) | Both servers read/write it |
| **Cache** (`CACHE_STORE=file`) | Hands a one-time login token from the web app to the socket server | They are separate processes, so they need shared storage |
| **WebRTC** | Audio/video goes **directly between the two browsers** | Lowest possible delay; the server never handles media |

---

## 3. Project structure

Only the files that make up the chat:

```
app/
├── Chat/
│   ├── ChatServer.php              ← WebSocket logic: auth, messages, ticks, presence, typing, call relay
│   ├── ChatWsServer.php            ← Ratchet WsServer with the handshake fix (see §11)
│   └── Handshake/
│       ├── LenientResponse.php         ← PSR-7 response that accepts int header values
│       └── LenientResponseFactory.php
├── Console/Commands/ChatServe.php  ← `php artisan chat:serve` – starts the socket server
├── Http/Controllers/
│   ├── LoginController.php         ← login / logout
│   └── ChatController.php          ← chat page, token, conversations, history, mark-read
└── Models/
    ├── User.php
    └── Message.php                 ← sender_id, receiver_id, body, delivered_at, read_at

config/services.php                 ← 'chat' section: socket port/URL, STUN/TURN servers
database/migrations/
├── 2026_11_25_110523_create_messages_table.php
└── 2026_12_04_120000_add_delivered_at_to_messages_table.php
public/assets/js/chatjs.js          ← all browser logic: UI, socket client, WebRTC calls
resources/views/
├── welcome.blade.php               ← chat page (HTML + CSS)
└── auth/login.blade.php
routes/web.php                      ← HTTP routes
```

---

## 4. Configuration (.env)

| Variable | Default | Meaning |
|---|---|---|
| `CHAT_WS_PORT` | `8080` | Port `chat:serve` listens on |
| `CHAT_WS_URL` | *(empty)* | Full socket URL the browser uses. Empty = `ws://<same host as the page>:CHAT_WS_PORT`. Set it when the socket is behind a proxy, e.g. `wss://chat.example.com/ws` |
| `CHAT_STUN_URL` | `stun:stun.l.google.com:19302` | STUN server: lets browsers discover their public address for calls |
| `CHAT_TURN_URL` | *(empty)* | Optional TURN relay, e.g. `turn:turn.example.com:3478`. Needed for calls between different networks (see §5.6) |
| `CHAT_TURN_USERNAME` / `CHAT_TURN_CREDENTIAL` | *(empty)* | TURN login |
| `CACHE_STORE` | `file` | Must be a store **both processes share** (`file`, `database`, `redis`) — not `array` |
| `DB_*` | | MySQL connection, used by both servers |

These are read in [config/services.php](config/services.php) under `chat` and passed to the page as `window.CHAT` by `ChatController@index`.

`php artisan chat:serve` options: `--host=0.0.0.0` (default, reachable from other devices on your network) and `--port=` (overrides `CHAT_WS_PORT`).

---

## 5. How it works — the flows

### 5.1 Login and socket connection

The socket server is a separate process and cannot read the Laravel session. So the page asks the web app for a **one-time token** (valid 60 s) and presents it to the socket server.

```mermaid
sequenceDiagram
    autonumber
    participant B as Browser
    participant W as Laravel web app
    participant C as Cache
    participant S as Socket server
    participant D as MySQL

    B->>W: POST /login (email, password)
    W-->>B: session cookie, redirect to /
    B->>W: GET / (chat page)
    W-->>B: HTML + window.CHAT {me, wsPort, iceServers}
    B->>W: GET /chat/conversations
    W-->>B: chat list with unread counts
    B->>W: GET /chat/token
    W->>C: put ws_token:<random> = userId (60 s)
    W-->>B: {token}
    B->>S: open ws://host:8080
    B->>S: {type: "auth", token}
    S->>C: pull ws_token:<token> (deleted on read = one-time use)
    alt token valid
        S-->>B: {type: "auth_ok", online: [ids]}
        S-->>B: (others) {type: "presence", user, online: true}
        S->>D: mark messages waiting for this user as delivered
        S-->>B: (senders) {type: "delivered", to: userId}
    else invalid / expired
        S-->>B: {type: "auth_failed"} and close
    end
```

The server keeps two maps in memory: connection → user, and user → all their open connections (so one user can have several tabs/devices; every event goes to all of them).

### 5.2 Sending a message

```mermaid
sequenceDiagram
    autonumber
    participant A as Alice's browser
    participant S as Socket server
    participant D as MySQL
    participant B as Bob's browser(s)

    A->>S: {type: "message", to: Bob, body}
    S->>S: validate (logged in, 1–2000 chars, Bob exists, not yourself)
    S->>D: INSERT message (delivered_at = now if Bob is connected)
    S-->>A: {type: "message", id, from, to, body, created_at, delivered}
    S-->>B: same payload, to every tab Bob has open
    Note over A,B: Both sides render the message from the server's echo,<br/>so what you see is always what was saved.
```

Messages are only sent over the socket. If the socket is down, the UI shows "You're offline – the message was not sent" instead of losing the message silently.

### 5.3 Message ticks: sent → delivered → read

| Tick | State | Meaning |
|---|---|---|
| ✓ grey | **sent** | Saved, but the receiver had no open connection (offline) |
| ✓✓ grey | **delivered** | It reached the receiver's device |
| ✓✓ **blue** | **read** | The receiver opened the chat |

```mermaid
stateDiagram-v2
    [*] --> Sent: Bob offline when sent
    [*] --> Delivered: Bob online when sent
    Sent --> Delivered: Bob connects (server marks his waiting messages delivered → "delivered" event to Alice)
    Delivered --> Read: Bob opens the chat ("read" event to Alice)
    Sent --> Read: Bob opens the chat
    Read --> [*]
```

How each step is recorded:

- **Delivered** — `messages.delivered_at`. Set at insert if the receiver is connected; otherwise set by `ChatServer::markDeliveredFor()` when the receiver's first connection authenticates. The sender gets `{type: "delivered", to}`.
- **Read** — `messages.read_at`. When you open a chat (or come back to the tab with that chat open), the page does **both**:
  1. `POST /chat/read/{user}` — saves it in the database through the web app, so it sticks even if the socket server is down;
  2. socket `{type: "read", with}` — the socket server tells the sender live (`{type: "read", by}`) and turns their ticks blue.
- Ticks only ever move forward (never blue → grey).

### 5.4 Unread counts

- `GET /chat/conversations` counts messages **to me** with `read_at IS NULL`, grouped by sender → green badge per chat.
- While the page is open, new incoming messages increase the badge locally unless that chat is open and visible.
- The total is shown in the tab title — `(3) Chat` — and on the chat icon in the desktop rail.
- Opening the chat clears the badge and saves the read (§5.3), so it does not come back on refresh. Other open tabs of the same user are told via `{type: "read_sync"}`.

### 5.5 Online status and typing

- **Online** — the socket server knows who is connected. When a user's *first* tab connects it broadcasts `presence {online: true}`; when their *last* tab closes, `presence {online: false}`. The full list arrives in `auth_ok`. Shown as a green dot on avatars and "online/offline" in the chat header.
- **Typing** — while you type, the page sends `{type: "typing", to}` at most every 2 s. The server just relays it (nothing is stored). The receiver shows "typing…" for 3 s after the last signal, in the header and the chat list.

### 5.6 Video / voice calls

Calls use **WebRTC**. The socket server only relays the *setup messages* ("signaling"); audio and video go **straight between the two browsers** and never touch the server.

```mermaid
sequenceDiagram
    autonumber
    participant A as Alice (caller)
    participant S as Socket server
    participant B as Bob (callee)

    A->>A: getUserMedia (camera + mic)
    A->>A: create RTCPeerConnection, add tracks, createOffer
    A->>S: call:offer {to: Bob, sdp, media: "video"}
    alt Bob offline
        S-->>A: call:unavailable
    else Bob online
        S-->>B: call:offer {from: Alice, fromName, sdp, media}
        B->>B: show incoming-call popup + ringtone
        Note over A,B: ICE candidates (network addresses) flow both ways as call:ice.<br/>Bob queues them until he accepts.
        alt Bob accepts
            B->>B: getUserMedia, setRemoteDescription(offer), createAnswer
            B->>S: call:answer {to: Alice, sdp}
            S-->>A: call:answer
            S-->>B: (Bob's other tabs) call:handled → stop ringing
            A->>A: setRemoteDescription(answer)
            A<<->>B: direct audio/video (DTLS-SRTP encrypted)
        else Bob declines / busy
            B->>S: call:reject {reason: "declined" | "busy"}
            S-->>A: call:reject
        end
    end
    A->>S: call:end (hang up)
    S-->>B: call:end
```

Details worth knowing:

- **Busy:** if you're already in a call, a new offer is auto-rejected with `busy`.
- **No answer:** the call stops ringing after 45 s.
- **Missing devices:** the page tries camera+mic → mic only → camera only. With no devices at all it still joins *receive-only*: you see/hear the other person and a note explains they can't see/hear you.
- **Low delay:** the receiver plays media immediately (`jitterBufferTarget = 0`); when the network is busy, the sender keeps 30 fps and lowers resolution instead of queueing frames; audio gets network priority; echo cancellation / noise suppression are on. During a call a stats line shows e.g. `Direct (LAN) · ping 2 ms · buffer 10 ms · 1280×720 30 fps`.
- **Secure page required:** browsers only allow camera/mic on `https://` or `http://localhost`. See §10.
- **Different networks:** STUN works on the same network and behind most home routers. Mobile data / strict office firewalls need a **TURN** relay (`CHAT_TURN_*`). Without it such calls end with "Connection failed".

### 5.7 Reconnecting

If the socket closes (server restart, Wi-Fi drop), the page shows "Offline – reconnecting…" and retries after 1 s, 2 s, 4 s … up to every 15 s, each time with a fresh token. After reconnecting it reloads the chat list and the open chat, so nothing missed while offline is lost. An ongoing call is **not** dropped by a socket reconnect, because the media flows directly between browsers.

---

## 6. WebSocket protocol reference

All messages are JSON objects with a `type`. Only `auth` is accepted before authenticating.

**Browser → server**

| type | fields | effect |
|---|---|---|
| `auth` | `token` | Log the connection in (token from `GET /chat/token`) |
| `message` | `to`, `body` | Save and deliver a message (max 2000 chars) |
| `typing` | `to` | Relayed to `to` as `typing {from}` |
| `read` | `with` | Mark messages from `with` as delivered+read; sender gets `read {by}` |
| `call:offer` | `to`, `sdp`, `media` (`video`/`audio`) | Start a call |
| `call:answer` | `to`, `sdp` | Accept a call |
| `call:ice` | `to`, `candidate` | Network candidate for the call |
| `call:reject` | `to`, `reason` (`declined`/`busy`) | Decline |
| `call:end` | `to` | Hang up / cancel |

**Server → browser**

| type | fields | when |
|---|---|---|
| `auth_ok` | `online` (user ids) | Authenticated |
| `auth_failed` | | Bad/expired token (connection is closed) |
| `message` | `id`, `from`, `to`, `body`, `created_at`, `delivered` | New message (to sender and receiver) |
| `presence` | `user`, `online` | Someone came online / went offline |
| `typing` | `from` | Someone is typing to you |
| `delivered` | `to` | Your messages to `to` reached their device |
| `read` | `by` | `by` read your messages |
| `read_sync` | `with` | You read `with`'s chat in another tab |
| `call:offer` / `call:answer` / `call:ice` / `call:reject` / `call:end` | same as above + `from` (+ `fromName` on offer) | Relayed call signaling |
| `call:unavailable` | `from` | The person you called is offline |
| `call:handled` | `with` | You answered/declined in another tab: stop ringing here |
| `error` | `message` | Server failed to process your message |

---

## 7. HTTP routes

All chat routes require login (`auth` middleware).

| Method | URL | Controller | Returns |
|---|---|---|---|
| GET | `/login` | `LoginController@showLogin` | Login form |
| POST | `/login` | `LoginController@login` | Logs in, redirects to `/` |
| POST | `/logout` | `LoginController@logout` | Logs out |
| GET | `/` | `ChatController@index` | Chat page |
| GET | `/chat/token` | `ChatController@token` | `{token}` — one-time socket token, 60 s |
| GET | `/chat/conversations` | `ChatController@conversations` | All other users: last message, time, ticks, `unread` |
| GET | `/chat/history/{user}` | `ChatController@history` | Last 100 messages with that user |
| POST | `/chat/read/{user}` | `ChatController@markRead` | Marks their messages to you read (CSRF token required) |
| GET | `/chat/users?q=` | `ChatController@users` | User search by name (the UI filters the list locally; kept for API use) |

---

## 8. Database

`messages`

| Column | Type | Meaning |
|---|---|---|
| `id` | bigint | |
| `sender_id` | FK → users | Who sent it |
| `receiver_id` | FK → users | Who it's for |
| `body` | text | Message text (max 2000 chars, enforced by the socket server) |
| `delivered_at` | timestamp, null | When it reached the receiver's device (✓✓ grey) |
| `read_at` | timestamp, null | When the receiver opened the chat (✓✓ blue) |
| `created_at` / `updated_at` | timestamps | |

Indexes: `(sender_id, receiver_id)`, `(receiver_id, delivered_at)`. Deleting a user deletes their messages (cascade).

Messages are stored as plain text. They travel encrypted only if the site is served over HTTPS/WSS (§12). Calls are always encrypted by WebRTC.

---

## 9. Frontend (UI) behaviour

Everything is in [public/assets/js/chatjs.js](public/assets/js/chatjs.js) and [resources/views/welcome.blade.php](resources/views/welcome.blade.php) — plain JavaScript and CSS, no build step needed.

| Screen size | Layout |
|---|---|
| **Phone** (≤ 768 px) | Chat list and chat are separate full screens. ← button or the phone's Back button returns to the list. Composer stays above the keyboard. Enter = new line, tap ➤ to send. |
| **Tablet** (≤ 1024 px) | Narrower list (320 px) |
| **Desktop** | Icon rail + list + chat. Collapse/expand the list with the sidebar button in the chat header or the chat icon in the rail. Enter = send, Shift+Enter = new line. |

Other features: filters (All / Unread / Online), live search, drafts kept per chat, emoji picker, date separators (Today / Yesterday / weekday), "↓ new messages" button when scrolled up, toast notices instead of browser alerts, layout adapts to notched phones (`safe-area-inset`).

---

## 10. Testing calls locally

**Two windows on one PC.** Use Chrome for both (two different browsers can't share one camera). Log in as user 1 normally and user 2 in an Incognito window. Wear headphones, otherwise the speakers feed into the mic and you hear echo.

**PC without a webcam.** Start a Chrome with a fake camera and mic (test picture + beep) — Win+R:

```
chrome.exe --user-data-dir=%TEMP%\chat-test --use-fake-device-for-media-stream --use-fake-ui-for-media-stream http://localhost:8000
```

**Phone on the same Wi-Fi.**

1. Start the web app reachable from the network: `php artisan serve --host=0.0.0.0`
2. Allow the ports through Windows Firewall (admin PowerShell):
   ```powershell
   New-NetFirewallRule -DisplayName "Laravel chat" -Direction Inbound -Protocol TCP -LocalPort 8000,8080 -Action Allow
   ```
3. On the phone open `http://<PC-IP>:8000` (find the IP with `ipconfig`).
4. Camera/mic are blocked on plain `http://<IP>`. For testing only, in phone Chrome open `chrome://flags/#unsafely-treat-insecure-origin-as-secure`, enable it, add `http://<PC-IP>:8000`, relaunch.

The call stats line should say **Direct (LAN)** with a ping of a few ms.

---

## 11. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Console: `WebSocket connection to 'ws://…:8080/' failed`, close code 1006 | `chat:serve` isn't running, or is running **old code** — restart it. Check the port: `netstat -ano \| findstr 8080` |
| Changes to the socket server have no effect | Restart `php artisan chat:serve` (it never reloads code by itself) |
| Socket handshake fails with `Header value must be a string…` | `guzzlehttp/psr7` v3 rejects the integer header `ratchet/rfc6455` sends. Already fixed by `ChatWsServer` + `Handshake/LenientResponse*` — make sure `ChatServe` uses `ChatWsServer`, not Ratchet's `WsServer` |
| Socket closes right after connecting, on localhost | Too many cookies for `localhost` (browsers send all of them to every port). The server allows 32 KB of headers; clear old localhost cookies if you still hit it |
| `auth_failed` in the console | Token expired (> 60 s) or `CACHE_STORE=array` (not shared between processes). Use `file`, `database` or `redis` |
| "Calls need a secure page…" | Opened via `http://<IP>`. Use `localhost`, HTTPS, or the Chrome flag in §10 |
| "Requested device not found" / no camera | No camera/mic visible to the browser. Check Windows Settings → Privacy → Camera / Microphone, or use the fake-camera Chrome in §10. The call still connects receive-only |
| Call rings but ends with "Connection failed" | The two devices are on different networks and need a TURN server (`CHAT_TURN_*`) |
| Unread count comes back after refresh | Fixed: reads are saved via `POST /chat/read/{user}`. If it still happens, check the browser console for that request failing (e.g. 419 = page open too long, refresh it) |
| Ticks stay ✓ although the other person is online | Their `chat:serve` connection is from an old server version — restart `chat:serve` and refresh both browsers |

Socket server output (connections, auth, errors) is printed in the `chat:serve` terminal; errors are also written to `storage/logs/laravel.log`.

---

## 12. Deploying to production

1. **HTTPS is required** for calls. Serve the app over HTTPS and the socket over **WSS** through the same domain, e.g. with nginx:

   ```nginx
   location /ws {
       proxy_pass http://127.0.0.1:8080;
       proxy_http_version 1.1;
       proxy_set_header Upgrade $http_upgrade;
       proxy_set_header Connection "upgrade";
       proxy_set_header Host $host;
       proxy_read_timeout 120s;   # server pings every 30 s
   }
   ```

   and set `CHAT_WS_URL=wss://your-domain/ws`. Keep port 8080 closed to the outside.

2. **Keep `chat:serve` running** with a process manager, and restart it on each deploy. Supervisor example:

   ```ini
   [program:chat-socket]
   command=php /var/www/app/artisan chat:serve --host=127.0.0.1
   autostart=true
   autorestart=true
   stdout_logfile=/var/www/app/storage/logs/chat-socket.log
   redirect_stderr=true
   ```

3. **TURN server** for calls across networks (e.g. coturn or a hosted service) → `CHAT_TURN_URL`, `CHAT_TURN_USERNAME`, `CHAT_TURN_CREDENTIAL`.

4. **One socket server process.** Online users and connections live in that process's memory, so run a single `chat:serve`. Scaling to several would need a shared pub/sub (e.g. Redis) between them.

---

## 13. Clone and use it — step by step

### Part A — Install

**Step 1. Install the tools** (once per computer)

| Tool | Version | Check with | Windows tip |
|---|---|---|---|
| PHP | 8.3 or newer | `php -v` | XAMPP includes PHP and MySQL |
| Composer | 2.x | `composer -V` | https://getcomposer.org/download |
| MySQL / MariaDB | any recent | — | Start it from the XAMPP Control Panel |
| Git | any | `git --version` | https://git-scm.com |
| Node.js | 20+ (optional) | `node -v` | Only needed for `composer run dev` |

**Step 2. Clone the project**

```bash
git clone https://github.com/devdharmender/chat-application.git
cd chat-application
```

**Step 3. Install PHP packages**

```bash
composer install
```

**Step 4. Create the `.env` file and app key**

```bash
cp .env.example .env        # Windows CMD: copy .env.example .env
php artisan key:generate
```

**Step 5. Create the database**

Make sure MySQL is running, then create an empty database named `websoket`. Use phpMyAdmin (http://localhost/phpmyadmin → *New*), or:

```bash
mysql -u root -e "CREATE DATABASE websoket CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```

If your MySQL user or password is not `root` with an empty password, edit these lines in `.env`:

```env
DB_DATABASE=websoket
DB_USERNAME=root
DB_PASSWORD=
```

**Step 6. Create the tables**

```bash
php artisan migrate
```

**Step 7. Create users to chat with**

There is no sign-up page, so create users from the terminal (repeat for each person):

```bash
php artisan tinker --execute="App\Models\User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'password' => 'secret123']);"
php artisan tinker --execute="App\Models\User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'secret123']);"
```

The password is hashed automatically.

### Part B — Run

**Step 8. Start both servers.** Open **two terminals** in the project folder and leave both running:

```bash
# terminal 1 – the website
php artisan serve
```

```bash
# terminal 2 – the real-time socket server
php artisan chat:serve
```

You should see `Chat WebSocket server running on ws://0.0.0.0:8080` in terminal 2.

> Shortcut: if Node.js is installed, run `npm install` once, then `composer run dev` starts everything in one terminal.

### Part C — Use

**Step 9. Log in as two people**

1. Open **http://localhost:8000** → log in as **alice@example.com** / `secret123`.
2. Open an **Incognito / private window** → http://localhost:8000 → log in as **bob@example.com** / `secret123`.
   (A private window is needed because one browser window can only be logged in as one user.)

**Step 10. Chat**

1. In Alice's window, click **Bob** in the chat list. His status shows **online**.
2. Type a message and press **Enter** (on a phone, tap the green ➤ button).
3. It appears instantly in Bob's window with an **unread badge** in his list.
4. Watch the ticks in Alice's window: **✓ grey** → **✓✓ grey** (delivered) → **✓✓ blue** once Bob opens the chat.
5. While Bob types, Alice sees **typing…**

**Step 11. Make a call**

1. In an open chat, click the **camera icon** (video call) or **phone icon** (voice call) at the top right.
2. The browser asks for camera/microphone permission → **Allow**.
3. The other person gets an incoming-call popup → green button to **accept**, red to **decline**.
4. During the call: **mic** button = mute, **camera** button = camera on/off, **red** button = hang up. The small line under the name shows connection quality (e.g. `Direct (LAN) · ping 2 ms`).

> No webcam on this PC? See [§10](#10-testing-calls-locally) for a Chrome shortcut with a fake camera, and how to test from your phone.

**Step 12. Other things you can do**

- **Search** people with the search box. **Filter** with *All / Unread / Online*.
- **Collapse the chat list** on desktop with the sidebar button in the chat header.
- **Emoji**: smiley button next to the message box.
- **Logout**: ⋮ menu at the top of the chat list (or the exit icon on the far left on desktop).

### Part D — Updating later

When you pull new code:

```bash
git pull
composer install
php artisan migrate
```

Then **restart `php artisan chat:serve`** (Ctrl+C, run it again) and refresh the browser with **Ctrl+F5**.

Something not working? See [§11 Troubleshooting](#11-troubleshooting).
