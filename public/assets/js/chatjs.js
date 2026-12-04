const CFG = window.CHAT;
const ME = CFG.me;
const WS_URL = CFG.wsUrl || `${location.protocol === "https:" ? "wss" : "ws"}://${location.hostname}:${CFG.wsPort}`;
const ICE_SERVERS = CFG.iceServers || [{ urls: "stun:stun.l.google.com:19302" }];

let ws = null;
let activeUser = null;
let reconnectDelay = 1000;
let conversations = []; // [{id, name, last, last_at, last_mine, last_delivered, last_read, last_id, unread}]
let filter = "all";
const online = new Set();
const typingUntil = new Map(); // userId -> timestamp the "typing…" label expires
const drafts = new Map(); // userId -> unsent text

const $ = (id) => document.getElementById(id);
const $list = $("chatList");
const $search = $("chatSearch");
const $peerName = $("peerName");
const $peerAvatar = $("peerAvatar");
const $status = $("peerStatus");
const $messages = $("messages");
const $input = $("msgInput");
const $send = $("sendBtn");
const $banner = $("connBanner");
const $videoCallBtn = $("videoCallBtn");
const $voiceCallBtn = $("voiceCallBtn");
const $scrollDown = $("scrollDownBtn");
const $newCount = $("newCount");
const $emojiPanel = $("emojiPanel");
const $menu = $("menu");

const isPhone = () => window.matchMedia("(max-width: 768px)").matches;
const isTouch = window.matchMedia("(pointer: coarse)").matches;

/* ---------- Helpers ---------- */
async function api(url) {
    const res = await fetch(url, { headers: { Accept: "application/json" } });
    if (res.status === 401 || res.status === 419) {
        location.href = "/login"; // session expired
        throw new Error("Not logged in");
    }
    if (!res.ok) throw new Error(`${url} failed: ${res.status}`);
    return res.json();
}

function wsSend(payload) {
    if (!ws || ws.readyState !== WebSocket.OPEN) return false;
    ws.send(JSON.stringify(payload));
    return true;
}

let toastTimer = null;
function toast(text, ms = 3500) {
    const $t = $("toast");
    $t.textContent = text;
    $t.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => ($t.hidden = true), ms);
}

function avatarColor(id) {
    return `hsl(${(Number(id) * 67) % 360} 35% 38%)`;
}

function setAvatar(el, user) {
    el.textContent = (user.name || "?").charAt(0).toUpperCase();
    el.style.background = avatarColor(user.id);
}

function timeOf(date) {
    return date.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
}

function dayLabel(date) {
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);
    if (date.toDateString() === today.toDateString()) return "Today";
    if (date.toDateString() === yesterday.toDateString()) return "Yesterday";
    if (today - date < 6 * 864e5) return date.toLocaleDateString([], { weekday: "long" });
    return date.toLocaleDateString([], { day: "numeric", month: "short", year: "numeric" });
}

function listTime(iso) {
    if (!iso) return "";
    const d = new Date(iso);
    const label = dayLabel(d);
    if (label === "Today") return timeOf(d);
    if (label === "Yesterday" || !label.match(/\d/)) return label;
    return d.toLocaleDateString([], { day: "2-digit", month: "2-digit", year: "2-digit" });
}

/**
 * Message status ticks:
 *   sent       ✓  grey  – saved, but not on their device yet (they're offline)
 *   delivered  ✓✓ grey  – reached their device, not opened yet
 *   read       ✓✓ blue  – they opened the chat
 */
const TICKS = {
    sent: { cls: "bi-check2", title: "Sent" },
    delivered: { cls: "bi-check2-all", title: "Delivered" },
    read: { cls: "bi-check2-all read", title: "Read" },
};
const TICK_RANK = { sent: 0, delivered: 1, read: 2 };

function tickState(delivered, read) {
    return read ? "read" : delivered ? "delivered" : "sent";
}

function tickIcon(state) {
    const i = document.createElement("i");
    setTick(i, state);
    return i;
}

function setTick(i, state) {
    i.className = "tick bi " + TICKS[state].cls;
    i.title = TICKS[state].title;
    i.dataset.state = state;
}

/** Upgrade ticks on my messages in the open chat (never downgrade read → delivered). */
function upgradeTicks(state) {
    $messages.querySelectorAll(".msg.sent .tick").forEach((t) => {
        if (TICK_RANK[t.dataset.state] < TICK_RANK[state]) setTick(t, state);
    });
}

/* ---------- WebSocket ---------- */
async function connect() {
    let token;
    try {
        ({ token } = await api("/chat/token"));
    } catch (e) {
        console.warn(e);
        return scheduleReconnect();
    }

    ws = new WebSocket(WS_URL);

    ws.onopen = () => ws.send(JSON.stringify({ type: "auth", token }));

    ws.onmessage = (event) => {
        let m;
        try {
            m = JSON.parse(event.data);
        } catch {
            return;
        }
        handleServerEvent(m);
    };

    ws.onclose = () => {
        online.clear();
        renderList();
        updatePeerStatus();
        scheduleReconnect();
    };

    ws.onerror = () => console.warn("WebSocket error – is `php artisan chat:serve` running on " + WS_URL + "?");
}

function scheduleReconnect() {
    showBanner(`Offline – reconnecting in ${Math.round(reconnectDelay / 1000)}s…`);
    setTimeout(connect, reconnectDelay);
    reconnectDelay = Math.min(reconnectDelay * 2, 15000);
}

function showBanner(text) {
    $banner.textContent = text;
    $banner.hidden = false;
}

let firstAuth = true;
function handleServerEvent(m) {
    switch (m.type) {
        case "auth_ok":
            reconnectDelay = 1000;
            $banner.hidden = true;
            online.clear();
            (m.online || []).forEach((id) => online.add(Number(id)));
            if (!firstAuth) {
                // catch up on anything missed while disconnected
                loadConversations();
                if (activeUser) loadHistory(activeUser);
            }
            firstAuth = false;
            renderList();
            updatePeerStatus();
            if (activeUser && isViewing(activeUser.id)) markRead(activeUser.id);
            break;
        case "auth_failed":
            console.warn("WS auth failed");
            break;
        case "presence":
            m.online ? online.add(Number(m.user)) : online.delete(Number(m.user));
            renderList();
            updatePeerStatus();
            onPeerPresence(Number(m.user), m.online);
            break;
        case "message":
            onMessage(m);
            break;
        case "typing":
            onTyping(Number(m.from));
            break;
        case "read":
            onRead(Number(m.by));
            break;
        case "delivered":
            onDelivered(Number(m.to));
            break;
        case "read_sync": {
            const c = findConv(Number(m.with));
            if (c) c.unread = 0;
            renderList();
            break;
        }
        case "error":
            toast("Server error – please try again.");
            break;
        default:
            if (m.type.startsWith("call:")) handleCallEvent(m);
    }
}

/* ---------- Conversations list ---------- */
function findConv(id) {
    return conversations.find((c) => c.id === id);
}

async function loadConversations() {
    try {
        conversations = (await api("/chat/conversations")).map((c) => ({ ...c, id: Number(c.id) }));
        renderList();
    } catch (e) {
        console.warn(e);
        if (!conversations.length) $list.innerHTML = '<div class="list-empty">Could not load chats. Pull to refresh or reload the page.</div>';
    }
}

function isTyping(id) {
    return (typingUntil.get(id) || 0) > Date.now();
}

function renderList() {
    const q = $search.value.trim().toLowerCase();
    let items = conversations.filter((c) => !q || c.name.toLowerCase().includes(q));
    if (filter === "unread") items = items.filter((c) => c.unread > 0);
    if (filter === "online") items = items.filter((c) => online.has(c.id));

    updateUnreadTotals();
    $list.innerHTML = "";

    if (!items.length) {
        const msg = q ? `No one found for “${$search.value.trim()}”` : filter === "unread" ? "No unread chats" : filter === "online" ? "Nobody is online right now" : "No other users yet";
        const div = document.createElement("div");
        div.className = "list-empty";
        div.textContent = msg;
        $list.appendChild(div);
        return;
    }

    for (const c of items) {
        const item = document.createElement("button");
        item.type = "button";
        item.className = "chat-item" + (activeUser && activeUser.id === c.id ? " active" : "") + (c.unread ? " has-unread" : "");

        const avatar = document.createElement("div");
        avatar.className = "avatar md";
        setAvatar(avatar, c);
        if (online.has(c.id)) {
            const dot = document.createElement("span");
            dot.className = "dot";
            dot.title = "online";
            avatar.appendChild(dot);
        }

        const meta = document.createElement("div");
        meta.className = "chat-meta";

        const row = document.createElement("div");
        row.className = "chat-row";
        const name = document.createElement("span");
        name.className = "chat-name";
        name.textContent = c.name;
        const time = document.createElement("span");
        time.className = "chat-time";
        time.textContent = listTime(c.last_at);
        row.append(name, time);

        const row2 = document.createElement("div");
        row2.className = "chat-row";
        const last = document.createElement("div");
        last.className = "chat-last";
        const text = document.createElement("span");
        text.className = "text";
        if (isTyping(c.id)) {
            last.classList.add("typing");
            text.textContent = "typing…";
        } else if (drafts.get(c.id) && !(activeUser && activeUser.id === c.id)) {
            text.textContent = "Draft: " + drafts.get(c.id);
        } else {
            if (c.last && c.last_mine) last.appendChild(tickIcon(tickState(c.last_delivered, c.last_read)));
            text.textContent = c.last || "Tap to start chatting";
        }
        last.appendChild(text);
        row2.appendChild(last);
        if (c.unread) {
            const badge = document.createElement("span");
            badge.className = "badge";
            badge.textContent = c.unread > 99 ? "99+" : c.unread;
            row2.appendChild(badge);
        }

        meta.append(row, row2);
        item.append(avatar, meta);
        item.onclick = () => openChat({ id: c.id, name: c.name });
        $list.appendChild(item);
    }
}

function updateUnreadTotals() {
    const total = conversations.reduce((n, c) => n + (c.unread || 0), 0);
    document.title = (total ? `(${total}) ` : "") + "Chat";
    const $rail = $("railUnread");
    $rail.textContent = total > 99 ? "99+" : total;
    $rail.hidden = !total;
}

$search.addEventListener("input", renderList);

document.querySelectorAll(".chip").forEach((chip) =>
    chip.addEventListener("click", () => {
        document.querySelectorAll(".chip").forEach((x) => x.classList.remove("active"));
        chip.classList.add("active");
        filter = chip.dataset.filter;
        renderList();
    })
);

$("newChatBtn").onclick = () => {
    $search.value = "";
    document.querySelector('.chip[data-filter="all"]').click();
    $search.focus();
};

/* ---------- Menu ---------- */
$("menuBtn").onclick = (e) => {
    e.stopPropagation();
    $menu.hidden = !$menu.hidden;
    $("menuBtn").setAttribute("aria-expanded", String(!$menu.hidden));
};

document.addEventListener("click", (e) => {
    if (!$menu.hidden && !$menu.contains(e.target)) $menu.hidden = true;
    if (!$emojiPanel.hidden && !$emojiPanel.contains(e.target) && !$("emojiBtn").contains(e.target)) $emojiPanel.hidden = true;
});

document.addEventListener("keydown", (e) => {
    if (e.key !== "Escape") return;
    $menu.hidden = true;
    $emojiPanel.hidden = true;
});

/* ---------- Sidebar collapse (desktop) ---------- */
function setSidebarCollapsed(collapsed) {
    document.body.classList.toggle("sidebar-collapsed", collapsed);
    $("railChatsBtn").classList.toggle("active", !collapsed);
    try {
        localStorage.setItem("chat.sidebarCollapsed", collapsed ? "1" : "0");
    } catch {}
}

function toggleSidebar() {
    // can't hide the list when no chat is open: there'd be nothing to show
    const collapse = !document.body.classList.contains("sidebar-collapsed") && !!activeUser;
    setSidebarCollapsed(collapse);
}

$("railChatsBtn").onclick = toggleSidebar;
$("sidebarToggle").onclick = toggleSidebar;

/* ---------- Opening / closing a chat ---------- */
function isViewing(id) {
    return !!activeUser && activeUser.id === id && !document.hidden && (!isPhone() || document.body.classList.contains("chat-open"));
}

async function openChat(user) {
    if (activeUser && activeUser.id === user.id && document.body.classList.contains("chat-open")) return;
    saveDraft();

    activeUser = user;
    document.body.classList.add("chat-open");
    $("welcomePane").hidden = true;
    $("conversation").hidden = false;
    $peerName.textContent = user.name;
    setAvatar($peerAvatar, user);
    updatePeerStatus();

    // phone: the browser/Android back button returns to the list
    if (isPhone() && !(history.state && history.state.chat)) history.pushState({ chat: user.id }, "");

    $input.value = drafts.get(user.id) || "";
    autoGrow();
    updateSendBtn();
    $emojiPanel.hidden = true;
    if (!isTouch) $input.focus();

    renderList();
    await loadHistory(user);
    if (activeUser === user) markRead(user.id);
}

function closeChat() {
    saveDraft();
    activeUser = null;
    document.body.classList.remove("chat-open");
    $("conversation").hidden = true;
    $("welcomePane").hidden = false;
    setSidebarCollapsed(false);
    renderList();
}

$("backBtn").onclick = () => {
    if (history.state && history.state.chat) history.back(); // triggers popstate → closeChat
    else closeChat();
};

window.addEventListener("popstate", () => {
    if (document.body.classList.contains("chat-open") && isPhone()) closeChat();
});

/* ---------- Messages ---------- */
let lastRendered = null; // { day, sender } of the last bubble, for date separators and grouping
let unseenBelow = 0;

function nearBottom() {
    return $messages.scrollHeight - $messages.scrollTop - $messages.clientHeight < 120;
}

function scrollToBottom(smooth) {
    $messages.scrollTo({ top: $messages.scrollHeight, behavior: smooth ? "smooth" : "auto" });
    unseenBelow = 0;
    $scrollDown.hidden = true;
}

async function loadHistory(user) {
    $messages.innerHTML = '<div class="loading">Loading messages…</div>';
    try {
        const rows = await api("/chat/history/" + user.id);
        if (activeUser !== user) return; // user opened another chat meanwhile
        $messages.innerHTML = "";
        lastRendered = null;
        if (!rows.length) {
            $messages.innerHTML = `<div class="no-msgs">No messages yet.<br>Say hi to ${escapeHtml(user.name)} 👋</div>`;
        }
        rows.forEach((m) => appendMessage(m));
        scrollToBottom(false);
    } catch (e) {
        console.warn(e);
        if (activeUser === user) $messages.innerHTML = '<div class="loading">Could not load messages.</div>';
    }
}

function escapeHtml(s) {
    const d = document.createElement("div");
    d.textContent = s;
    return d.innerHTML;
}

/** m = {id, sender_id, body, created_at, delivered_at, read_at} */
function appendMessage(m, live = false) {
    const placeholder = $messages.querySelector(".no-msgs, .loading");
    if (placeholder) placeholder.remove();

    const wasNearBottom = nearBottom();
    const date = new Date(m.created_at);
    const day = date.toDateString();
    const mine = Number(m.sender_id) === ME;

    if (!lastRendered || lastRendered.day !== day) {
        const sep = document.createElement("div");
        sep.className = "day";
        sep.textContent = dayLabel(date);
        $messages.appendChild(sep);
        lastRendered = { day, sender: null };
    }

    const div = document.createElement("div");
    div.className = "msg " + (mine ? "sent" : "received") + (lastRendered.sender !== Number(m.sender_id) ? " first" : "");
    div.dataset.id = m.id;

    const text = document.createElement("span");
    text.textContent = m.body; // textContent prevents XSS

    const meta = document.createElement("span");
    meta.className = "meta";
    meta.append(timeOf(date));
    if (mine) meta.appendChild(tickIcon(tickState(!!m.delivered_at, !!m.read_at)));

    div.append(text, meta);
    $messages.appendChild(div);
    lastRendered.sender = Number(m.sender_id);

    if (!live) return;
    if (mine || wasNearBottom) {
        scrollToBottom(true);
    } else {
        unseenBelow++;
        $newCount.textContent = unseenBelow;
        $newCount.hidden = false;
        $scrollDown.hidden = false;
    }
}

$messages.addEventListener("scroll", () => {
    if (nearBottom()) {
        unseenBelow = 0;
        $scrollDown.hidden = true;
        $newCount.hidden = true;
    } else if ($messages.scrollHeight - $messages.scrollTop - $messages.clientHeight > 400) {
        $scrollDown.hidden = false;
    }
});

$scrollDown.onclick = () => scrollToBottom(true);

function onMessage(m) {
    const mine = m.from === ME;
    const other = mine ? m.to : m.from;
    typingUntil.delete(other);

    const c = findConv(other);
    if (!c) {
        loadConversations(); // new user
    } else {
        Object.assign(c, { last: m.body, last_at: m.created_at, last_mine: mine, last_delivered: !!m.delivered, last_read: false, last_id: m.id });
        if (!mine && !isViewing(other)) c.unread = (c.unread || 0) + 1;
        conversations.sort((a, b) => (b.last_id || 0) - (a.last_id || 0));
    }

    if (activeUser && activeUser.id === other) {
        appendMessage({ id: m.id, sender_id: m.from, body: m.body, created_at: m.created_at, delivered_at: m.delivered ? m.created_at : null, read_at: null }, true);
        if (!mine && isViewing(other)) markRead(other);
        updatePeerStatus();
    }
    renderList();
}

function markRead(id) {
    const c = findConv(id);
    if (c) c.unread = 0;
    renderList();

    // save it (so the count stays cleared after a refresh) ...
    fetch("/chat/read/" + id, {
        method: "POST",
        headers: {
            Accept: "application/json",
            "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]').content,
        },
    }).catch((e) => console.warn("mark read failed", e));

    // ... and tell the sender live, for the blue ticks
    wsSend({ type: "read", with: id });
}

function onRead(by) {
    const c = findConv(by);
    if (c && c.last_mine) c.last_read = c.last_delivered = true;
    if (activeUser && activeUser.id === by) upgradeTicks("read");
    renderList();
}

function onDelivered(to) {
    const c = findConv(to);
    if (c && c.last_mine) c.last_delivered = true;
    if (activeUser && activeUser.id === to) upgradeTicks("delivered");
    renderList();
}

// back to the tab / app: messages on screen are now read
document.addEventListener("visibilitychange", () => {
    if (!document.hidden && activeUser && isViewing(activeUser.id)) {
        const c = findConv(activeUser.id);
        if (c && c.unread) markRead(activeUser.id);
    }
});

/* ---------- Online / typing status ---------- */
function updatePeerStatus() {
    if (!activeUser) return;
    const typing = isTyping(activeUser.id);
    const isOnline = online.has(activeUser.id);
    $status.textContent = typing ? "typing…" : isOnline ? "online" : "offline";
    $status.className = "peer-status" + (typing ? " typing" : isOnline ? " online" : "");
}

function onTyping(from) {
    typingUntil.set(from, Date.now() + 3000);
    updatePeerStatus();
    renderList();
    setTimeout(() => {
        if (!isTyping(from)) {
            updatePeerStatus();
            renderList();
        }
    }, 3100);
}

/* ---------- Composer ---------- */
let lastTypingSent = 0;

function autoGrow() {
    $input.style.height = "20px";
    $input.style.height = Math.min($input.scrollHeight, 120) + "px";
}

function updateSendBtn() {
    $send.disabled = $input.value.trim() === "";
}

function saveDraft() {
    if (!activeUser) return;
    const text = $input.value;
    if (text.trim()) drafts.set(activeUser.id, text);
    else drafts.delete(activeUser.id);
}

$input.addEventListener("input", () => {
    autoGrow();
    updateSendBtn();
    if (activeUser && $input.value.trim() && Date.now() - lastTypingSent > 2000) {
        lastTypingSent = Date.now();
        wsSend({ type: "typing", to: activeUser.id });
    }
});

$input.addEventListener("keydown", (e) => {
    // desktop: Enter sends, Shift+Enter new line. Phone: Enter adds a new line, tap the send button.
    if (e.key === "Enter" && !e.shiftKey && !e.isComposing && !isTouch) {
        e.preventDefault();
        sendMessage();
    }
});

function sendMessage() {
    const body = $input.value.trim();
    if (!body || !activeUser) return;
    if (body.length > 2000) return toast("Message is too long (max 2000 characters).");
    if (!wsSend({ type: "message", to: activeUser.id, body })) {
        toast("You're offline – the message was not sent. Reconnecting…");
        return;
    }
    $input.value = "";
    drafts.delete(activeUser.id);
    lastTypingSent = 0;
    autoGrow();
    updateSendBtn();
    if (isTouch) $input.focus(); // keep the keyboard open on phones
}

$send.onclick = sendMessage;
// keep focus in the textarea when tapping send, so the phone keyboard doesn't close
$send.addEventListener("mousedown", (e) => e.preventDefault());

/* ---------- Emoji picker ---------- */
const EMOJIS = "😀 😃 😄 😁 😆 😅 😂 🤣 😊 😇 🙂 😉 😍 🥰 😘 😋 😜 🤪 😎 🤩 🥳 😏 😒 😔 😢 😭 😤 😡 🤯 😳 🥺 😱 🤔 🤭 🤫 🙄 😴 🤗 👍 👎 👌 ✌️ 🤞 🙏 👏 🙌 💪 👋 ❤️ 🧡 💛 💚 💙 💜 🖤 💔 💯 🔥 ✨ 🎉 🎂 🎁 ☕ 🍕 ⚽ 🚀 ✅ ❌ ⭐".split(" ");

function buildEmojiPanel() {
    for (const e of EMOJIS) {
        const b = document.createElement("button");
        b.type = "button";
        b.textContent = e;
        b.addEventListener("mousedown", (ev) => ev.preventDefault()); // keep the textarea focused
        b.onclick = () => insertAtCursor(e);
        $emojiPanel.appendChild(b);
    }
}

function insertAtCursor(text) {
    const start = $input.selectionStart ?? $input.value.length;
    const end = $input.selectionEnd ?? $input.value.length;
    $input.value = $input.value.slice(0, start) + text + $input.value.slice(end);
    $input.selectionStart = $input.selectionEnd = start + text.length;
    $input.dispatchEvent(new Event("input"));
    if (!isTouch) $input.focus();
}

$("emojiBtn").onclick = () => {
    if (!$emojiPanel.childElementCount) buildEmojiPanel();
    $emojiPanel.hidden = !$emojiPanel.hidden;
};

/* ---------- Keep the layout above the phone keyboard ---------- */
function fitToViewport() {
    const h = window.visualViewport ? window.visualViewport.height : window.innerHeight;
    const keepBottom = activeUser && nearBottom();
    document.documentElement.style.setProperty("--app-h", h + "px");
    window.scrollTo(0, 0); // iOS scrolls the page when the keyboard opens
    if (keepBottom) scrollToBottom(false);
}

if (window.visualViewport) {
    window.visualViewport.addEventListener("resize", fitToViewport);
} else {
    window.addEventListener("resize", fitToViewport);
}
fitToViewport();

/* ---------- Initial state ---------- */
try {
    if (localStorage.getItem("chat.sidebarCollapsed") === "1") setSidebarCollapsed(false); // never start with the list hidden
} catch {}
setAvatar($("meAvatar"), { id: ME, name: $("meAvatar").textContent.trim() });

/* =====================================================================
 * Video / voice calls (WebRTC). The WebSocket only carries signaling;
 * audio and video go directly between the two browsers.
 * ===================================================================== */
const $overlay = $("callOverlay");
const $callName = $("callName");
const $callAvatar = $("callAvatar");
const $callState = $("callState");
const $localVideo = $("localVideo");
const $remoteVideo = $("remoteVideo");
const $incoming = $("incomingCall");
const $muteBtn = $("muteBtn");
const $cameraBtn = $("cameraBtn");

const RING_TIMEOUT_MS = 45000;

/**
 * call = {
 *   peer: {id, name}, media: "video"|"audio", role: "caller"|"callee",
 *   state: "outgoing"|"incoming"|"connecting"|"connected",
 *   pc, localStream, offer, pendingIce: [], ringTimer, durationTimer, startedAt
 * }
 */
let call = null;
let hideOverlayTimer = null;
let ringtone = null;

$videoCallBtn.onclick = () => activeUser && startCall(activeUser, "video");
$voiceCallBtn.onclick = () => activeUser && startCall(activeUser, "audio");
$("hangupBtn").onclick = () => hangUp();
$("acceptBtn").onclick = () => acceptCall();
$("rejectBtn").onclick = () => rejectCall();
$muteBtn.onclick = toggleMute;
$cameraBtn.onclick = toggleCamera;

window.addEventListener("beforeunload", () => {
    if (call) wsSend({ type: "call:end", to: call.peer.id });
});

/* ---------- Low-latency settings ---------- */

// Echo cancellation etc. are processed inside the browser in real time (no added delay)
// and prevent the feedback loop you get with speakers.
const AUDIO = { echoCancellation: true, noiseSuppression: true, autoGainControl: true, channelCount: 1 };
// 720p30 is smooth and cheap to encode, so the encoder never falls behind.
const VIDEO = { width: { ideal: 1280 }, height: { ideal: 720 }, frameRate: { ideal: 30, max: 30 }, facingMode: "user" };

/** Make the receiver play media as soon as it arrives instead of buffering it. */
function lowLatencyReceiver(receiver) {
    try {
        if ("jitterBufferTarget" in receiver) receiver.jitterBufferTarget = 0; // Chrome 114+, ms
        else if ("playoutDelayHint" in receiver) receiver.playoutDelayHint = 0; // older Chrome, seconds
    } catch (e) {
        console.warn("jitter buffer", e);
    }
}

/**
 * When the network is busy, keep the frame rate and drop resolution instead of
 * queueing frames (queued frames = delay). Audio gets network priority.
 */
async function lowLatencySenders(pc) {
    for (const sender of pc.getSenders()) {
        if (!sender.track) continue;
        try {
            const params = sender.getParameters();
            if (!params.encodings || !params.encodings.length) params.encodings = [{}];
            if (sender.track.kind === "video") {
                sender.track.contentHint = "motion";
                params.degradationPreference = "maintain-framerate";
                params.encodings[0].maxBitrate = 2_500_000;
                params.encodings[0].maxFramerate = 30;
            } else {
                params.encodings[0].priority = "high";
                params.encodings[0].networkPriority = "high";
            }
            await sender.setParameters(params);
        } catch (e) {
            console.warn("sender params", e);
        }
    }
}

async function getMedia(media) {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        throw new Error("Calls need a secure page: open the app on http://localhost or over HTTPS.");
    }
    // Try the best combination first, then whatever devices exist.
    const attempts = media === "video" ? [{ audio: AUDIO, video: VIDEO }, { audio: AUDIO }, { video: VIDEO }] : [{ audio: AUDIO }];

    for (const constraints of attempts) {
        try {
            return await navigator.mediaDevices.getUserMedia(constraints);
        } catch (e) {
            if (e.name === "NotAllowedError" || e.name === "SecurityError") {
                throw new Error("Microphone/camera permission was denied. Allow it from the icon in the address bar and try again.");
            }
            // NotFoundError (no device), NotReadableError (device used by another app/browser),
            // OverconstrainedError: try the next combination
            console.warn("getUserMedia", constraints, e.name, e.message);
        }
    }

    return null; // no usable microphone or camera: join the call receive-only
}

/** Tell the user what the other side won't get from them. */
function mediaNote(stream, media) {
    const hasAudio = !!stream && stream.getAudioTracks().length > 0;
    const hasVideo = !!stream && stream.getVideoTracks().length > 0;
    const name = call.peer.name;

    if (!hasAudio && (media === "audio" || !hasVideo)) {
        return `No microphone${media === "video" ? " or camera" : ""} found – you can ${media === "video" ? "see and " : ""}hear ${name}, but they can't ${media === "video" ? "see or " : ""}hear you.`;
    }
    if (!hasAudio) return `No microphone found – ${name} can see you but can't hear you.`;
    if (media === "video" && !hasVideo) return `No camera found – ${name} can hear you but can't see you.`;
    return "";
}

function createPeerConnection() {
    const pc = new RTCPeerConnection({
        iceServers: ICE_SERVERS,
        bundlePolicy: "max-bundle", // audio + video share one connection: faster setup
        rtcpMuxPolicy: "require",
        iceCandidatePoolSize: 2, // start gathering network candidates before they're needed
    });

    pc.onicecandidate = (e) => {
        if (e.candidate && call) wsSend({ type: "call:ice", to: call.peer.id, candidate: e.candidate.toJSON() });
    };

    pc.ontrack = (e) => {
        lowLatencyReceiver(e.receiver);
        // some browsers fire ontrack without a stream: build one from the track
        const stream = e.streams[0] || $remoteVideo.srcObject || new MediaStream();
        if (!e.streams[0] && !stream.getTracks().includes(e.track)) stream.addTrack(e.track);
        if ($remoteVideo.srcObject !== stream) $remoteVideo.srcObject = stream;
        $remoteVideo.play().catch(() => {});
    };

    pc.onconnectionstatechange = () => {
        if (!call || call.pc !== pc) return;
        switch (pc.connectionState) {
            case "connected":
                markConnected();
                break;
            case "disconnected":
                setCallState("Reconnecting…");
                break;
            case "failed":
                wsSend({ type: "call:end", to: call.peer.id });
                endCall("Connection failed. Calls across different networks need a TURN server.");
                break;
        }
    };

    return pc;
}

/**
 * Send whatever local tracks we have. The caller also adds receive-only slots for
 * missing devices so it still gets the other person's audio/video.
 * (The callee's slots come from the offer via setRemoteDescription.)
 */
function attachLocalStream(stream) {
    call.localStream = stream;
    call.note = mediaNote(stream, call.media);

    const kinds = call.media === "video" ? ["audio", "video"] : ["audio"];
    for (const kind of kinds) {
        const track = stream && stream.getTracks().find((t) => t.kind === kind);
        if (track) {
            call.pc.addTrack(track, stream);
        } else if (call.role === "caller") {
            call.pc.addTransceiver(kind, { direction: "recvonly" });
        }
    }

    $localVideo.srcObject = stream;
}

function stopStream(stream) {
    if (stream) stream.getTracks().forEach((t) => t.stop());
}

async function startCall(user, media) {
    if (call) return;
    if (!ws || ws.readyState !== WebSocket.OPEN) return toast("You're offline – reconnecting to the chat server…");
    if (!online.has(user.id)) return toast(`${user.name} is offline right now.`);

    call = { peer: user, media, role: "caller", state: "outgoing", pendingIce: [] };
    showCallScreen("Calling…");

    try {
        const stream = await getMedia(media);
        if (!call) return stopStream(stream); // hung up while waiting for permission
        call.pc = createPeerConnection();
        attachLocalStream(stream);
        showCallScreen("Calling…");

        const offer = await call.pc.createOffer();
        await call.pc.setLocalDescription(offer);
        lowLatencySenders(call.pc);
        wsSend({ type: "call:offer", to: user.id, media: call.media, sdp: call.pc.localDescription });

        call.ringTimer = setTimeout(() => {
            if (call && call.state === "outgoing") {
                wsSend({ type: "call:end", to: user.id });
                endCall("No answer");
            }
        }, RING_TIMEOUT_MS);
    } catch (e) {
        console.error(e);
        if (call) wsSend({ type: "call:end", to: user.id });
        endCall(e.message || "Could not start the call");
    }
}

function handleCallEvent(m) {
    const from = Number(m.from);

    switch (m.type) {
        case "call:offer":
            if (call) {
                // already in a call
                wsSend({ type: "call:reject", to: from, reason: "busy" });
                return;
            }
            call = {
                peer: { id: from, name: m.fromName || "Unknown" },
                media: m.media,
                role: "callee",
                state: "incoming",
                offer: m.sdp,
                pendingIce: [],
            };
            showIncoming();
            call.ringTimer = setTimeout(() => {
                if (call && call.state === "incoming") endCall();
            }, RING_TIMEOUT_MS);
            break;

        case "call:answer":
            if (!call || call.peer.id !== from || call.role !== "caller" || !call.pc) return;
            clearTimeout(call.ringTimer);
            call.state = "connecting";
            setCallState("Connecting…");
            call.pc
                .setRemoteDescription(m.sdp)
                .then(flushIce)
                .catch((e) => {
                    console.error(e);
                    endCall("Call setup failed");
                });
            break;

        case "call:ice":
            if (!call || call.peer.id !== from || !m.candidate) return;
            if (call.pc && call.pc.remoteDescription) {
                call.pc.addIceCandidate(m.candidate).catch((e) => console.warn("ICE", e));
            } else {
                call.pendingIce.push(m.candidate); // arrives before the offer is accepted
            }
            break;

        case "call:reject":
            if (call && call.peer.id === from) endCall(m.reason === "busy" ? `${call.peer.name} is on another call` : "Call declined");
            break;

        case "call:end":
            if (call && call.peer.id === from) endCall(call.state === "incoming" ? undefined : "Call ended");
            break;

        case "call:unavailable":
            if (call && call.peer.id === from) endCall(`${call.peer.name} is offline`);
            break;

        case "call:handled":
            // answered or declined in another tab of this account
            if (call && call.role === "callee" && call.state === "incoming" && call.peer.id === Number(m.with)) endCall();
            break;
    }
}

async function acceptCall() {
    if (!call || call.state !== "incoming") return;
    clearTimeout(call.ringTimer);
    stopRingtone();
    $incoming.hidden = true;
    call.state = "connecting";
    showCallScreen("Connecting…");

    try {
        const stream = await getMedia(call.media);
        if (!call) return stopStream(stream);
        call.pc = createPeerConnection();
        await call.pc.setRemoteDescription(call.offer);
        attachLocalStream(stream);
        showCallScreen("Connecting…");

        const answer = await call.pc.createAnswer();
        await call.pc.setLocalDescription(answer);
        lowLatencySenders(call.pc);
        wsSend({ type: "call:answer", to: call.peer.id, sdp: call.pc.localDescription });
        await flushIce();
    } catch (e) {
        console.error(e);
        if (call) wsSend({ type: "call:reject", to: call.peer.id, reason: "declined" });
        endCall(e.message || "Could not answer the call");
    }
}

function rejectCall() {
    if (!call) return;
    wsSend({ type: "call:reject", to: call.peer.id, reason: "declined" });
    endCall();
}

function hangUp() {
    if (!call) return hideCallScreen();
    wsSend({ type: "call:end", to: call.peer.id });
    endCall("Call ended");
}

async function flushIce() {
    if (!call || !call.pc) return;
    const queued = call.pendingIce.splice(0);
    for (const c of queued) {
        try {
            await call.pc.addIceCandidate(c);
        } catch (e) {
            console.warn("ICE", e);
        }
    }
}

function onPeerPresence(userId, isOnline) {
    // peer closed the app before the call was connected
    if (!isOnline && call && call.peer.id === userId && call.state !== "connected") {
        endCall(call.state === "incoming" ? undefined : `${call.peer.name} went offline`);
    }
}

function markConnected() {
    if (!call || call.state === "connected") return;
    call.state = "connected";
    call.startedAt = Date.now();
    $overlay.classList.add("connected");
    const tick = () => {
        if (!call) return;
        const s = Math.floor((Date.now() - call.startedAt) / 1000);
        setCallState(`${String(Math.floor(s / 60)).padStart(2, "0")}:${String(s % 60).padStart(2, "0")}`);
    };
    tick();
    call.durationTimer = setInterval(tick, 1000);
    call.statsTimer = setInterval(() => showStats(call && call.pc), 1000);
}

/**
 * Live quality line on the call screen, e.g.
 * "Direct (LAN) · ping 2 ms · buffer 18 ms · 1280×720 30 fps"
 * ping = network round trip, buffer = time the receiver holds media before playing it.
 */
const lastJitter = {};
async function showStats(pc) {
    const $stats = $("callStats");
    if (!pc) return;
    try {
        const report = await pc.getStats();
        let pair, video, audio;
        const byId = {};
        report.forEach((s) => {
            byId[s.id] = s;
            if (s.type === "candidate-pair" && (s.nominated || s.selected) && s.state === "succeeded") pair = s;
            if (s.type === "inbound-rtp" && s.kind === "video") video = s;
            if (s.type === "inbound-rtp" && s.kind === "audio") audio = s;
        });

        const parts = [];
        if (pair) {
            const local = byId[pair.localCandidateId];
            const type = local && local.candidateType;
            parts.push(type === "host" ? "Direct (LAN)" : type === "relay" ? "Via TURN relay" : "Direct (internet)");
            if (pair.currentRoundTripTime !== undefined) parts.push(`ping ${Math.round(pair.currentRoundTripTime * 1000)} ms`);
        }
        // jitter buffer delay of the last second (not the call average)
        const inbound = video || audio;
        if (inbound && inbound.jitterBufferEmittedCount) {
            const prev = lastJitter[inbound.id] || { d: 0, n: 0 };
            const dn = inbound.jitterBufferEmittedCount - prev.n;
            if (dn > 0) parts.push(`buffer ${Math.round(((inbound.jitterBufferDelay - prev.d) / dn) * 1000)} ms`);
            lastJitter[inbound.id] = { d: inbound.jitterBufferDelay, n: inbound.jitterBufferEmittedCount };
        }
        if (video && video.frameWidth) parts.push(`${video.frameWidth}×${video.frameHeight} ${Math.round(video.framesPerSecond || 0)} fps`);

        $stats.textContent = parts.join(" · ");
        $stats.hidden = !parts.length;
    } catch (e) {
        $stats.hidden = true;
    }
}

/** Tear down the call. With a message, the call screen shows it briefly before closing. */
function endCall(message) {
    const c = call;
    call = null;
    stopRingtone();
    $incoming.hidden = true;

    if (c) {
        clearTimeout(c.ringTimer);
        clearInterval(c.durationTimer);
        clearInterval(c.statsTimer);
        if (c.localStream) c.localStream.getTracks().forEach((t) => t.stop());
        if (c.pc) {
            c.pc.onicecandidate = c.pc.ontrack = c.pc.onconnectionstatechange = null;
            c.pc.close();
        }
    }

    $localVideo.srcObject = null;
    $remoteVideo.srcObject = null;

    if (message && !$overlay.hidden) {
        setCallState(message);
        hideOverlayTimer = setTimeout(hideCallScreen, 1800);
    } else {
        if (message) toast(message);
        hideCallScreen();
    }
}

/* ---------- Call UI ---------- */
function showIncoming() {
    $("incomingName").textContent = call.peer.name;
    $("incomingAvatar").textContent = call.peer.name.charAt(0).toUpperCase();
    $("incomingKind").textContent = call.media === "audio" ? "Incoming voice call" : "Incoming video call";
    $incoming.hidden = false;
    startRingtone();
}

function showCallScreen(state) {
    clearTimeout(hideOverlayTimer);
    $callName.textContent = call.peer.name;
    $callAvatar.textContent = call.peer.name.charAt(0).toUpperCase();
    $overlay.classList.toggle("audio", call.media === "audio");
    $overlay.classList.toggle("video", call.media === "video");
    $overlay.classList.remove("connected");

    // before devices are known (undefined) show the normal controls
    const s = call.localStream;
    const hasAudio = s === undefined || (!!s && s.getAudioTracks().length > 0);
    const hasVideo = call.media === "video" && (s === undefined || (!!s && s.getVideoTracks().length > 0));
    $muteBtn.hidden = !hasAudio;
    $cameraBtn.hidden = !hasVideo;
    $localVideo.hidden = !hasVideo;
    $("callNote").textContent = call.note || "";
    $("callNote").hidden = !call.note;
    $("callStats").hidden = true;

    $muteBtn.classList.remove("off");
    $cameraBtn.classList.remove("off");
    $muteBtn.innerHTML = '<i class="bi bi-mic-fill"></i>';
    $cameraBtn.innerHTML = '<i class="bi bi-camera-video-fill"></i>';
    setCallState(state);
    $overlay.hidden = false;
}

function hideCallScreen() {
    clearTimeout(hideOverlayTimer);
    if (!call) $overlay.hidden = true;
}

function setCallState(text) {
    $callState.textContent = text;
}

function toggleMute() {
    if (!call || !call.localStream) return;
    const track = call.localStream.getAudioTracks()[0];
    if (!track) return;
    track.enabled = !track.enabled;
    $muteBtn.classList.toggle("off", !track.enabled);
    $muteBtn.innerHTML = track.enabled ? '<i class="bi bi-mic-fill"></i>' : '<i class="bi bi-mic-mute-fill"></i>';
}

function toggleCamera() {
    if (!call || !call.localStream) return;
    const track = call.localStream.getVideoTracks()[0];
    if (!track) return;
    track.enabled = !track.enabled;
    $cameraBtn.classList.toggle("off", !track.enabled);
    $cameraBtn.innerHTML = track.enabled ? '<i class="bi bi-camera-video-fill"></i>' : '<i class="bi bi-camera-video-off-fill"></i>';
}

/* Simple ringtone with Web Audio (no audio file needed). Browsers may block it
 * until the user has interacted with the page; the popup still shows. */
function startRingtone() {
    stopRingtone();
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const beep = () => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.frequency.value = 440;
            gain.gain.setValueAtTime(0.15, ctx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.8);
            osc.connect(gain).connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.8);
        };
        beep();
        ringtone = { ctx, timer: setInterval(beep, 2000) };
    } catch {
        ringtone = null;
    }
}

function stopRingtone() {
    if (!ringtone) return;
    clearInterval(ringtone.timer);
    ringtone.ctx.close().catch(() => {});
    ringtone = null;
}

/* ---------- Start ---------- */
connect();
loadConversations();
