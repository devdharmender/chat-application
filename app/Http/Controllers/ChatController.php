<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ChatController extends Controller
{
    public function index()
    {
        return view('welcome', [
            'meId' => $this->meId(),
            'chatConfig' => [
                'me' => $this->meId(),
                'wsUrl' => config('services.chat.ws_url'),
                'wsPort' => config('services.chat.ws_port'),
                'iceServers' => config('services.chat.ice_servers'),
            ],
        ]);
    }

    // one-time token the browser uses to log in to the WebSocket
    public function token()
    {
        $token = Str::random(40);
        Cache::put("ws_token:{$token}", $this->meId(), now()->addSeconds(60));

        return response()->json(['token' => $token]);
    }

    // search box / "+" button: find people to start a chat with
    public function users(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        return User::where('id', '!=', $this->meId())
            ->when($q !== '', fn ($query) => $query->where('name', 'like', "%{$q}%"))
            ->limit(20)
            ->get(['id', 'name']);
    }

    // left sidebar: people I have chatted with + last message
    public function conversations()
    {
        $me = $this->meId();

        $latest = Message::where('sender_id', $me)
            ->orWhere('receiver_id', $me)
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->groupBy(fn ($m) => $m->sender_id == $me ? $m->receiver_id : $m->sender_id)
            ->map->first();

        // unread messages per sender
        $unread = Message::where('receiver_id', $me)
            ->whereNull('read_at')
            ->selectRaw('sender_id, count(*) as total')
            ->groupBy('sender_id')
            ->pluck('total', 'sender_id');

        // every other user, people you chatted with come first
        return User::where('id', '!=', $me)
            ->get(['id', 'name'])
            ->map(function ($u) use ($latest, $unread, $me) {
                $m = $latest->get($u->id);

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'last' => $m?->body,
                    'last_at' => $m?->created_at?->toJSON(), // browser formats it in the user's timezone
                    'last_mine' => $m ? $m->sender_id == $me : false,
                    'last_delivered' => (bool) $m?->delivered_at,
                    'last_read' => (bool) $m?->read_at,
                    'last_id' => $m?->id ?? 0,
                    'unread' => (int) ($unread[$u->id] ?? 0),
                ];
            })
            ->sortByDesc('last_id')
            ->values();
    }

    // open a chat: last 100 messages with this user
    public function history(User $user)
    {
        $me = $this->meId();

        return Message::where(fn ($q) => $q->where('sender_id', $me)->where('receiver_id', $user->id))
            ->orWhere(fn ($q) => $q->where('sender_id', $user->id)->where('receiver_id', $me))
            ->latest('id')
            ->limit(100)
            ->get(['id', 'sender_id', 'receiver_id', 'body', 'delivered_at', 'read_at', 'created_at'])
            ->reverse()
            ->values();
    }

    // I opened the chat with $user: their messages to me are read (and therefore delivered).
    // Saved over HTTP so the unread count stays cleared even if the socket server is down;
    // the socket "read" event only tells the sender live (blue ticks).
    public function markRead(User $user)
    {
        $me = $this->meId();
        $now = now();
        $fromThem = fn () => Message::where('sender_id', $user->id)->where('receiver_id', $me);

        $fromThem()->whereNull('delivered_at')->update(['delivered_at' => $now]);
        $updated = $fromThem()->whereNull('read_at')->update(['read_at' => $now]);

        return response()->json(['updated' => $updated]);
    }

    // routes are behind the `auth` middleware, so the guard always has the user.
    // (The old session('auth_user.id') lookup returned 401 for "remember me" logins,
    // because that session key is only written by the login form.)
    private function meId(): int
    {
        return (int) Auth::id();
    }
}
