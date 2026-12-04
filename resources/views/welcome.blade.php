<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    {{-- viewport-fit=cover: use the full screen on notched phones;
         interactive-widget: the on-screen keyboard shrinks the page, so the composer stays above it --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="theme-color" content="#1c1e1f">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Chat</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --bg: #111b21;
            --rail: #161717;
            --panel: #1c1e1f;
            --panel-2: #202c33;
            --hover: #2a2f32;
            --border: #2a3942;
            --text: #e9edef;
            --muted: #8696a0;
            --accent: #21c063;
            --bubble-out: #144d37;
            --bubble-in: #242626;
            --chat-bg: #0b0d0e;
            --read: #53bdeb;
            --sidebar-w: 400px;
            --app-h: 100dvh;
            --safe-top: env(safe-area-inset-top, 0px);
            --safe-bottom: env(safe-area-inset-bottom, 0px);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html,
        body {
            height: 100%;
            overflow: hidden;
        }

        body {
            font-family: "Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            -webkit-tap-highlight-color: transparent;
        }

        button {
            background: none;
            border: 0;
            color: inherit;
            cursor: pointer;
            font: inherit;
        }

        button:disabled {
            opacity: .4;
            cursor: default;
        }

        button:focus-visible,
        textarea:focus-visible,
        input:focus-visible {
            outline: 2px solid var(--accent);
            outline-offset: 2px;
        }

        [hidden] {
            display: none !important;
        }

        .app {
            display: flex;
            height: var(--app-h);
        }

        /* ---------- Left icon rail (desktop) ---------- */
        .rail {
            width: 64px;
            flex-shrink: 0;
            background: var(--rail);
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 12px 0;
            gap: 8px;
        }

        .rail .spacer {
            flex: 1;
        }

        .rail-btn {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: grid;
            place-items: center;
            font-size: 20px;
            color: var(--muted);
            position: relative;
        }

        .rail-btn:hover,
        .rail-btn.active {
            background: var(--hover);
            color: var(--text);
        }

        .rail-btn .count {
            position: absolute;
            top: 0;
            right: -2px;
            min-width: 18px;
            height: 18px;
            padding: 0 5px;
            border-radius: 9px;
            background: var(--accent);
            color: #0b141a;
            font-size: 11px;
            font-weight: 700;
            display: grid;
            place-items: center;
        }

        .avatar {
            position: relative;
            border-radius: 50%;
            background: #3b4a54;
            display: grid;
            place-items: center;
            font-weight: 600;
            color: #fff;
            flex-shrink: 0;
        }

        .avatar.sm {
            width: 36px;
            height: 36px;
            font-size: 15px;
        }

        .avatar.md {
            width: 48px;
            height: 48px;
            font-size: 19px;
        }

        .avatar .dot {
            position: absolute;
            right: 0;
            bottom: 0;
            width: 13px;
            height: 13px;
            border-radius: 50%;
            background: var(--accent);
            border: 2px solid var(--panel);
        }

        /* ---------- Chat list ---------- */
        .sidebar {
            width: var(--sidebar-w);
            flex-shrink: 0;
            background: var(--panel);
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            overflow: hidden;
            transition: width .2s ease, border-width .2s ease;
        }

        /* fixed-width content, so it slides out instead of squashing while the panel animates closed */
        .sidebar-inner {
            width: var(--sidebar-w);
            height: 100%;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }

        body.sidebar-collapsed .sidebar {
            width: 0;
            border-right-width: 0;
        }

        .sidebar-head {
            position: relative;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: calc(14px + var(--safe-top)) 16px 6px;
        }

        .sidebar-head h1 {
            font-size: 22px;
        }

        .head-actions {
            display: flex;
            gap: 4px;
            align-items: center;
        }

        .icon-btn {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: grid;
            place-items: center;
            font-size: 19px;
            flex-shrink: 0;
        }

        .icon-btn:hover:not(:disabled) {
            background: var(--hover);
        }

        .icon-btn.primary {
            background: var(--accent);
            color: #0b141a;
        }

        .menu {
            position: absolute;
            right: 16px;
            top: calc(56px + var(--safe-top));
            z-index: 30;
            min-width: 220px;
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 6px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, .45);
        }

        .menu .who {
            padding: 10px 12px;
            border-bottom: 1px solid var(--border);
            margin-bottom: 4px;
        }

        .menu .who small {
            display: block;
            color: var(--muted);
            font-size: 12px;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .menu button {
            width: 100%;
            text-align: left;
            padding: 10px 12px;
            border-radius: 8px;
            display: flex;
            gap: 10px;
            align-items: center;
        }

        .menu button:hover {
            background: var(--hover);
        }

        .search {
            margin: 8px 16px;
            background: var(--panel-2);
            border-radius: 22px;
            display: flex;
            align-items: center;
            padding: 0 14px;
            gap: 10px;
            height: 42px;
            color: var(--muted);
        }

        .search input {
            flex: 1;
            min-width: 0;
            background: none;
            border: 0;
            outline: 0;
            color: var(--text);
            font-size: 15px;
        }

        .chips {
            display: flex;
            gap: 8px;
            padding: 6px 16px 10px;
            overflow-x: auto;
            scrollbar-width: none;
        }

        .chip {
            padding: 6px 14px;
            border-radius: 18px;
            border: 1px solid var(--border);
            font-size: 13px;
            color: var(--muted);
            white-space: nowrap;
        }

        .chip.active {
            background: #103629;
            border-color: #103629;
            color: var(--accent);
        }

        .chip:hover:not(.active) {
            background: var(--hover);
        }

        .chat-list {
            flex: 1;
            overflow-y: auto;
            overscroll-behavior: contain;
            padding: 0 8px calc(8px + var(--safe-bottom));
        }

        .chat-item {
            display: flex;
            gap: 14px;
            padding: 11px 10px;
            border-radius: 10px;
            cursor: pointer;
            align-items: center;
            width: 100%;
            text-align: left;
        }

        .chat-item:hover {
            background: var(--hover);
        }

        .chat-item.active {
            background: var(--panel-2);
        }

        .chat-meta {
            flex: 1;
            min-width: 0;
        }

        .chat-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
        }

        .chat-name {
            font-size: 16px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .chat-time {
            font-size: 12px;
            color: var(--muted);
            flex-shrink: 0;
        }

        .chat-item.has-unread .chat-time {
            color: var(--accent);
        }

        .chat-last {
            font-size: 14px;
            color: var(--muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            display: flex;
            align-items: center;
            gap: 3px;
        }

        .chat-last .text {
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .chat-last.typing {
            color: var(--accent);
        }

        .badge {
            min-width: 20px;
            height: 20px;
            padding: 0 6px;
            border-radius: 10px;
            background: var(--accent);
            color: #0b141a;
            font-size: 12px;
            font-weight: 700;
            display: grid;
            place-items: center;
            flex-shrink: 0;
        }

        .list-empty {
            text-align: center;
            color: var(--muted);
            font-size: 14px;
            padding: 40px 16px;
        }

        .tick {
            font-size: 15px;
            line-height: 1;
            color: var(--muted);
        }

        .tick.read {
            color: var(--read);
        }

        /* ---------- Conversation ---------- */
        .main {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-width: 0;
            background: var(--chat-bg);
        }

        .welcome {
            margin: auto;
            text-align: center;
            color: var(--muted);
            padding: 24px;
        }

        .welcome i {
            font-size: 64px;
            display: block;
            margin-bottom: 12px;
        }

        .welcome h2 {
            color: var(--text);
            font-weight: 500;
            margin-bottom: 6px;
        }

        .conversation {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }

        .main-head {
            min-height: 60px;
            background: var(--panel);
            display: flex;
            align-items: center;
            gap: 6px;
            padding: var(--safe-top) 10px 0;
            border-bottom: 1px solid var(--border);
            flex-shrink: 0;
        }

        .peer {
            display: flex;
            align-items: center;
            gap: 12px;
            flex: 1;
            min-width: 0;
        }

        .peer>div:last-child {
            min-width: 0;
        }

        .peer-name {
            font-size: 16px;
            font-weight: 500;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .peer-status {
            font-size: 12.5px;
            color: var(--muted);
            min-height: 16px;
        }

        .peer-status.online,
        .peer-status.typing {
            color: var(--accent);
        }

        .back-btn {
            display: none;
        }

        .messages-wrap {
            position: relative;
            flex: 1;
            min-height: 0;
            display: flex;
        }

        .messages {
            flex: 1;
            overflow-y: auto;
            overscroll-behavior: contain;
            padding: 16px 7% 12px;
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .messages .loading,
        .messages .no-msgs {
            margin: auto;
            color: var(--muted);
            font-size: 14px;
            text-align: center;
        }

        .day {
            position: sticky;
            top: 0;
            z-index: 1;
            align-self: center;
            background: var(--panel-2);
            color: var(--muted);
            font-size: 12px;
            padding: 5px 12px;
            border-radius: 8px;
            margin: 10px 0;
            box-shadow: 0 1px 2px rgba(0, 0, 0, .3);
        }

        .msg {
            max-width: min(65%, 560px);
            padding: 6px 9px 6px 10px;
            border-radius: 8px;
            font-size: 14.5px;
            line-height: 1.4;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            color: var(--text);
        }

        .msg.first {
            margin-top: 8px;
        }

        .msg.sent {
            align-self: flex-end;
            background: var(--bubble-out);
        }

        .msg.received {
            align-self: flex-start;
            background: var(--bubble-in);
        }

        .msg.sent.first {
            border-top-right-radius: 2px;
        }

        .msg.received.first {
            border-top-left-radius: 2px;
        }

        .msg .meta {
            float: right;
            display: inline-flex;
            align-items: center;
            gap: 3px;
            margin: 6px 0 -4px 10px;
            font-size: 11px;
            color: #a6b3ba;
            white-space: nowrap;
        }

        .scroll-down {
            position: absolute;
            right: 16px;
            bottom: 12px;
            width: 42px;
            height: 42px;
            border-radius: 50%;
            background: var(--panel-2);
            border: 1px solid var(--border);
            display: grid;
            place-items: center;
            font-size: 20px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, .4);
        }

        .scroll-down .badge {
            position: absolute;
            top: -6px;
            right: -4px;
        }

        /* ---------- Composer (stays at the bottom, above the keyboard) ---------- */
        .composer {
            position: relative;
            flex-shrink: 0;
            background: var(--panel);
            padding: 8px 10px calc(8px + var(--safe-bottom));
            display: flex;
            align-items: flex-end;
            gap: 6px;
        }

        .composer .field {
            flex: 1;
            min-width: 0;
            background: var(--panel-2);
            border-radius: 22px;
            padding: 11px 16px;
            display: flex;
        }

        .composer textarea {
            width: 100%;
            background: none;
            border: 0;
            outline: 0;
            resize: none;
            color: var(--text);
            font: inherit;
            font-size: 15px;
            line-height: 20px;
            max-height: 120px;
            height: 20px;
        }

        .composer .icon-btn {
            margin-bottom: 2px;
        }

        .send-btn {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            background: var(--accent);
            color: #0b141a;
            display: grid;
            place-items: center;
            font-size: 18px;
            flex-shrink: 0;
        }

        .emoji-panel {
            position: absolute;
            left: 10px;
            bottom: calc(100% + 6px);
            z-index: 20;
            width: min(340px, calc(100vw - 20px));
            max-height: 240px;
            overflow-y: auto;
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 8px;
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(40px, 1fr));
            box-shadow: 0 10px 30px rgba(0, 0, 0, .45);
        }

        .emoji-panel button {
            font-size: 22px;
            height: 40px;
            border-radius: 8px;
        }

        .emoji-panel button:hover {
            background: var(--hover);
        }

        /* ---------- Banner / toast ---------- */
        .conn-banner {
            position: fixed;
            top: calc(8px + var(--safe-top));
            left: 50%;
            transform: translateX(-50%);
            z-index: 40;
            max-width: calc(100% - 24px);
            background: #5c3b00;
            color: #ffd27a;
            font-size: 13px;
            text-align: center;
            padding: 7px 14px;
            border-radius: 18px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, .4);
        }

        .toast {
            position: fixed;
            left: 50%;
            bottom: calc(90px + var(--safe-bottom));
            transform: translateX(-50%);
            z-index: 70;
            max-width: calc(100% - 32px);
            background: #e9edef;
            color: #111b21;
            padding: 10px 16px;
            border-radius: 10px;
            font-size: 14px;
            box-shadow: 0 6px 20px rgba(0, 0, 0, .4);
        }

        /* ---------- Tablet ---------- */
        @media (max-width: 1024px) {
            :root {
                --sidebar-w: 320px;
            }

            .messages {
                padding-inline: 4%;
            }
        }

        /* ---------- Phone: list and chat are separate screens ---------- */
        @media (max-width: 768px) {
            .rail {
                display: none;
            }

            .sidebar,
            body.sidebar-collapsed .sidebar {
                width: 100%;
                border-right: 0;
                transition: none;
            }

            .sidebar-inner {
                width: 100%;
            }

            .main {
                display: none;
            }

            body.chat-open .sidebar {
                display: none;
            }

            body.chat-open .main {
                display: flex;
            }

            .back-btn {
                display: grid;
            }

            .sidebar-toggle {
                display: none !important;
            }

            .messages {
                padding: 12px 10px;
            }

            .msg {
                max-width: 85%;
            }

            /* 16px stops iOS from zooming into the field */
            .composer textarea,
            .search input {
                font-size: 16px;
            }

            .main-head {
                padding-left: 4px;
                gap: 2px;
            }

            .peer {
                gap: 10px;
            }
        }

        /* ---------- Calls ---------- */
        .call-overlay {
            position: fixed;
            inset: 0;
            background: #0b141a;
            z-index: 50;
            display: flex;
            flex-direction: column;
        }

        .call-stage {
            position: relative;
            flex: 1;
            display: grid;
            place-items: center;
            overflow: hidden;
        }

        #remoteVideo {
            width: 100%;
            height: 100%;
            object-fit: contain;
            background: #000;
        }

        #localVideo {
            position: absolute;
            right: 20px;
            bottom: 20px;
            width: 220px;
            max-width: 35vw;
            aspect-ratio: 4 / 3;
            object-fit: cover;
            border-radius: 10px;
            background: #222;
            border: 2px solid var(--border);
            transform: scaleX(-1);
        }

        .call-info {
            position: absolute;
            top: calc(30px + var(--safe-top));
            left: 12px;
            right: 12px;
            text-align: center;
            text-shadow: 0 1px 4px #000;
        }

        .call-info .avatar {
            width: 96px;
            height: 96px;
            font-size: 40px;
            margin: 0 auto 14px;
        }

        .call-info .call-name {
            font-size: 22px;
            font-weight: 500;
        }

        .call-info .call-state {
            color: var(--muted);
            margin-top: 4px;
        }

        .call-info .call-note {
            display: inline-block;
            margin-top: 10px;
            padding: 6px 12px;
            border-radius: 8px;
            background: rgba(92, 59, 0, .85);
            color: #ffd27a;
            font-size: 13px;
            text-shadow: none;
        }

        .call-info .call-stats {
            margin-top: 8px;
            font-size: 12px;
            color: #a6b3ba;
            font-variant-numeric: tabular-nums;
        }

        .call-overlay.connected.video .call-info .avatar {
            display: none;
        }

        .call-overlay.audio #localVideo,
        .call-overlay.audio #remoteVideo {
            visibility: hidden;
        }

        .call-controls {
            display: flex;
            justify-content: center;
            gap: 18px;
            padding: 18px 18px calc(18px + var(--safe-bottom));
            background: var(--panel);
        }

        .call-btn {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            display: grid;
            place-items: center;
            font-size: 22px;
            background: var(--panel-2);
        }

        .call-btn:hover {
            background: var(--hover);
        }

        .call-btn.off {
            background: #e9edef;
            color: #111b21;
        }

        .call-btn.hangup {
            background: #ea0038;
            color: #fff;
        }

        .call-btn.accept {
            background: var(--accent);
            color: #0b141a;
        }

        .incoming {
            position: fixed;
            top: calc(20px + var(--safe-top));
            left: 50%;
            transform: translateX(-50%);
            z-index: 60;
            background: var(--panel-2);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 14px 16px;
            display: flex;
            align-items: center;
            gap: 14px;
            box-shadow: 0 8px 30px rgba(0, 0, 0, .5);
            width: min(400px, calc(100% - 24px));
        }

        .incoming .who {
            flex: 1;
            min-width: 0;
        }

        .incoming .who b {
            display: block;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .incoming .who small {
            color: var(--muted);
            display: block;
        }

        .incoming .call-btn {
            width: 46px;
            height: 46px;
            font-size: 18px;
            flex-shrink: 0;
        }

        @media (max-width: 768px) {
            #localVideo {
                width: 30vw;
                max-width: 140px;
                aspect-ratio: 3 / 4;
                right: 12px;
                bottom: 12px;
            }

            .call-info .avatar {
                width: 80px;
                height: 80px;
                font-size: 34px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .sidebar {
                transition: none;
            }
        }
    </style>
    <script>
        window.CHAT = @json($chatConfig);
    </script>
    <script src="{{ asset('assets/js/chatjs.js') }}" defer></script>
</head>

<body>
    <div class="app">

        {{-- Left icon rail (desktop only) --}}
        <nav class="rail" aria-label="Main">
            <button class="rail-btn active" id="railChatsBtn" title="Show / hide chats" aria-label="Show or hide chat list">
                <i class="bi bi-chat-left-text-fill"></i>
                <span class="count" id="railUnread" hidden></span>
            </button>
            <div class="spacer"></div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="rail-btn" title="Logout" aria-label="Logout"><i class="bi bi-box-arrow-right"></i></button>
            </form>
            <div class="avatar sm" id="meAvatar" title="{{ auth()->user()->name }}">
                {{ strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}
            </div>
        </nav>

        {{-- Chat list --}}
        <section class="sidebar" id="sidebar" aria-label="Chats">
          <div class="sidebar-inner">
            <div class="sidebar-head">
                <h1>Chats</h1>
                <div class="head-actions">
                    <button class="icon-btn primary" id="newChatBtn" title="New chat" aria-label="New chat"><i class="bi bi-plus-lg"></i></button>
                    <button class="icon-btn" id="menuBtn" title="Menu" aria-label="Menu" aria-haspopup="true" aria-expanded="false"><i class="bi bi-three-dots-vertical"></i></button>
                </div>
                <div class="menu" id="menu" hidden>
                    <div class="who">
                        {{ auth()->user()->name }}
                        <small>{{ auth()->user()->email }}</small>
                    </div>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit"><i class="bi bi-box-arrow-right"></i> Logout</button>
                    </form>
                </div>
            </div>

            <div class="search">
                <i class="bi bi-search"></i>
                <input type="search" id="chatSearch" placeholder="Search or start a new chat" autocomplete="off" aria-label="Search chats">
            </div>

            <div class="chips" role="tablist">
                <button class="chip active" data-filter="all">All</button>
                <button class="chip" data-filter="unread">Unread</button>
                <button class="chip" data-filter="online">Online</button>
            </div>

            <div class="chat-list" id="chatList">
                <div class="list-empty">Loading…</div>
            </div>
          </div>
        </section>

        {{-- Conversation --}}
        <main class="main" id="main">
            <div class="welcome" id="welcomePane">
                <i class="bi bi-chat-dots"></i>
                <h2>Welcome, {{ auth()->user()->name }}</h2>
                <p>Select a chat to start messaging or calling.</p>
            </div>

            <div class="conversation" id="conversation" hidden>
                <header class="main-head">
                    <button class="icon-btn back-btn" id="backBtn" title="Back" aria-label="Back to chats"><i class="bi bi-arrow-left"></i></button>
                    <button class="icon-btn sidebar-toggle" id="sidebarToggle" title="Show / hide chats" aria-label="Show or hide chat list"><i class="bi bi-layout-sidebar"></i></button>
                    <div class="peer">
                        <div class="avatar sm" id="peerAvatar"></div>
                        <div>
                            <div class="peer-name" id="peerName"></div>
                            <div class="peer-status" id="peerStatus"></div>
                        </div>
                    </div>
                    <div class="head-actions">
                        <button class="icon-btn" id="videoCallBtn" title="Video call" aria-label="Video call"><i class="bi bi-camera-video"></i></button>
                        <button class="icon-btn" id="voiceCallBtn" title="Voice call" aria-label="Voice call"><i class="bi bi-telephone"></i></button>
                    </div>
                </header>

                <div class="messages-wrap">
                    <div class="messages" id="messages" aria-live="polite"></div>
                    <button class="scroll-down" id="scrollDownBtn" title="Scroll to latest" aria-label="Scroll to latest message" hidden>
                        <i class="bi bi-chevron-down"></i>
                        <span class="badge" id="newCount" hidden></span>
                    </button>
                </div>

                <footer class="composer">
                    <div class="emoji-panel" id="emojiPanel" hidden></div>
                    <button class="icon-btn" id="emojiBtn" title="Emoji" aria-label="Emoji"><i class="bi bi-emoji-smile"></i></button>
                    <div class="field">
                        <textarea id="msgInput" rows="1" placeholder="Type a message" enterkeyhint="send" aria-label="Message"></textarea>
                    </div>
                    <button class="send-btn" id="sendBtn" title="Send" aria-label="Send" disabled><i class="bi bi-send-fill"></i></button>
                </footer>
            </div>
        </main>
    </div>

    <div class="conn-banner" id="connBanner" role="status" hidden>Connecting…</div>
    <div class="toast" id="toast" role="alert" hidden></div>

    {{-- Incoming call popup --}}
    <div class="incoming" id="incomingCall" hidden>
        <div class="avatar md" id="incomingAvatar">?</div>
        <div class="who">
            <b id="incomingName">Someone</b>
            <small id="incomingKind">Incoming video call</small>
        </div>
        <button class="call-btn hangup" id="rejectBtn" title="Decline" aria-label="Decline"><i class="bi bi-telephone-x-fill"></i></button>
        <button class="call-btn accept" id="acceptBtn" title="Accept" aria-label="Accept"><i class="bi bi-telephone-fill"></i></button>
    </div>

    {{-- Active call screen --}}
    <div class="call-overlay" id="callOverlay" hidden>
        <div class="call-stage">
            <video id="remoteVideo" autoplay playsinline></video>
            <video id="localVideo" autoplay playsinline muted></video>
            <div class="call-info">
                <div class="avatar" id="callAvatar">?</div>
                <div class="call-name" id="callName"></div>
                <div class="call-state" id="callState"></div>
                <div class="call-note" id="callNote" hidden></div>
                <div class="call-stats" id="callStats" hidden></div>
            </div>
        </div>
        <div class="call-controls">
            <button class="call-btn" id="muteBtn" title="Mute" aria-label="Mute"><i class="bi bi-mic-fill"></i></button>
            <button class="call-btn" id="cameraBtn" title="Camera off" aria-label="Camera on/off"><i class="bi bi-camera-video-fill"></i></button>
            <button class="call-btn hangup" id="hangupBtn" title="End call" aria-label="End call"><i class="bi bi-telephone-x-fill"></i></button>
        </div>
    </div>
</body>

</html>
