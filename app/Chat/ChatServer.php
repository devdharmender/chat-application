<?php

namespace App\Chat;

use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;
use Throwable;

/**
 * WebSocket server for chat messages, online presence and WebRTC call signaling.
 *
 * Client -> server:
 *   auth          {token}
 *   message       {to, body}
 *   typing        {to}            relayed as typing {from}
 *   read          {with}          marks messages from "with" as read; sender gets read {by}
 *   call:offer    {to, sdp, media: "video"|"audio"}
 *   call:answer   {to, sdp}
 *   call:ice      {to, candidate}
 *   call:reject   {to, reason?}
 *   call:end      {to}
 *
 * Server -> client:
 *   auth_ok {online: [ids]}, auth_failed, message {..., delivered}, presence {user, online},
 *   delivered {to} – the receiver came online, your messages to them reached their device,
 *   read {by} – they opened the chat,
 *   the call:* events above relayed with "from" (and "fromName" on offers),
 *   call:unavailable {from} when the callee is offline,
 *   call:handled {with} to the callee's other tabs once one tab answered or rejected.
 *
 * Media never passes through this server: browsers send audio/video peer-to-peer.
 */
class ChatServer implements MessageComponentInterface
{
    /** @var array<int, int> resourceId => userId */
    protected array $userOf = [];

    /** @var array<int, array<int, ConnectionInterface>> userId => [resourceId => conn] */
    protected array $byUser = [];

    protected const SIGNAL_TYPES = ['call:offer', 'call:answer', 'call:ice', 'call:reject', 'call:end'];

    public function onOpen(ConnectionInterface $conn)
    {
        $this->log("Connected: {$conn->resourceId}");
    }

    public function onMessage(ConnectionInterface $from, $msg)
    {
        $data = json_decode($msg, true);
        if (! is_array($data) || ! isset($data['type']) || ! is_string($data['type'])) {
            return;
        }

        // keep one bad message from killing the connection (or the server)
        try {
            match (true) {
                $data['type'] === 'auth' => $this->handleAuth($from, $data),
                $data['type'] === 'message' => $this->handleMessage($from, $data),
                $data['type'] === 'typing' => $this->handleTyping($from, $data),
                $data['type'] === 'read' => $this->handleRead($from, $data),
                in_array($data['type'], self::SIGNAL_TYPES, true) => $this->handleSignal($from, $data),
                default => null,
            };
        } catch (Throwable $e) {
            Log::error('Chat server error', ['type' => $data['type'], 'exception' => $e]);
            $this->log("Error handling {$data['type']}: {$e->getMessage()}");
            $from->send(json_encode(['type' => 'error', 'message' => 'Server error']));
        }
    }

    protected function handleAuth(ConnectionInterface $from, array $data): void
    {
        $token = (string) ($data['token'] ?? '');
        $userId = (int) Cache::pull("ws_token:{$token}"); // one-time use

        if (! $userId) {
            $from->send(json_encode(['type' => 'auth_failed']));
            $from->close();

            return;
        }

        $firstConnection = empty($this->byUser[$userId]);

        $this->userOf[$from->resourceId] = $userId;
        $this->byUser[$userId][$from->resourceId] = $from;

        $from->send(json_encode(['type' => 'auth_ok', 'online' => $this->onlineUserIds()]));

        if ($firstConnection) {
            $this->broadcastPresence($userId, true);
            $this->markDeliveredFor($userId);
        }

        $this->log("User {$userId} authenticated");
    }

    protected function handleMessage(ConnectionInterface $from, array $data): void
    {
        $senderId = $this->userOf[$from->resourceId] ?? null;
        if (! $senderId) {
            return; // not logged in
        }

        $to = (int) ($data['to'] ?? 0);
        $body = trim((string) ($data['body'] ?? ''));

        if ($body === '' || mb_strlen($body) > 2000 || $to === $senderId || ! User::whereKey($to)->exists()) {
            return;
        }

        // receiver has the app open right now → it reaches their device immediately (✓✓)
        $delivered = ! empty($this->byUser[$to]);

        $message = Message::create([
            'sender_id' => $senderId,
            'receiver_id' => $to,
            'body' => $body,
            'delivered_at' => $delivered ? now() : null,
        ]);

        $payload = [
            'type' => 'message',
            'id' => $message->id,
            'from' => $senderId,
            'to' => $to,
            'body' => $message->body,
            'created_at' => $message->created_at->toJSON(), // browser formats it in the user's timezone
            'delivered' => $delivered,
        ];

        // sender (all their tabs) and receiver (all their tabs)
        $this->sendToUser($senderId, $payload);
        $this->sendToUser($to, $payload);
    }

    /** "X is typing…" – relayed only, nothing is stored. */
    protected function handleTyping(ConnectionInterface $from, array $data): void
    {
        $senderId = $this->userOf[$from->resourceId] ?? null;
        $to = (int) ($data['to'] ?? 0);

        if ($senderId && $to && $to !== $senderId) {
            $this->sendToUser($to, ['type' => 'typing', 'from' => $senderId]);
        }
    }

    /** The user opened the chat with "with": mark that person's messages as read. */
    protected function handleRead(ConnectionInterface $from, array $data): void
    {
        $me = $this->userOf[$from->resourceId] ?? null;
        $with = (int) ($data['with'] ?? 0);

        if (! $me || ! $with || $with === $me) {
            return;
        }

        $now = now();
        $fromThem = fn () => Message::where('sender_id', $with)->where('receiver_id', $me);

        // read implies delivered
        $fromThem()->whereNull('delivered_at')->update(['delivered_at' => $now]);
        $fromThem()->whereNull('read_at')->update(['read_at' => $now]);

        // blue ticks for the sender. Sent even when nothing changed above: the page also
        // saves the read over HTTP (POST /chat/read), which may have landed first.
        $this->sendToUser($with, ['type' => 'read', 'by' => $me]);

        // clear the unread badge in my other open tabs
        $this->sendToUser($me, ['type' => 'read_sync', 'with' => $with], except: $from);
    }

    /**
     * Relay WebRTC signaling (offer / answer / ICE / reject / end) to the other user.
     */
    protected function handleSignal(ConnectionInterface $from, array $data): void
    {
        $senderId = $this->userOf[$from->resourceId] ?? null;
        $to = (int) ($data['to'] ?? 0);

        if (! $senderId || ! $to || $to === $senderId) {
            return;
        }

        $type = $data['type'];

        if ($type === 'call:offer' && empty($this->byUser[$to])) {
            $from->send(json_encode(['type' => 'call:unavailable', 'from' => $to]));

            return;
        }

        $payload = ['type' => $type, 'from' => $senderId];

        switch ($type) {
            case 'call:offer':
                $payload['sdp'] = $data['sdp'] ?? null;
                $payload['media'] = ($data['media'] ?? 'video') === 'audio' ? 'audio' : 'video';
                $payload['fromName'] = User::whereKey($senderId)->value('name');
                break;
            case 'call:answer':
                $payload['sdp'] = $data['sdp'] ?? null;
                break;
            case 'call:ice':
                $payload['candidate'] = $data['candidate'] ?? null;
                break;
            case 'call:reject':
                $payload['reason'] = in_array($data['reason'] ?? null, ['busy', 'declined'], true) ? $data['reason'] : 'declined';
                break;
        }

        $this->sendToUser($to, $payload);

        // the callee may have several tabs ringing: once one answers or rejects, stop the others
        if (in_array($type, ['call:answer', 'call:reject'], true)) {
            $this->sendToUser($senderId, ['type' => 'call:handled', 'with' => $to], except: $from);
        }
    }

    /**
     * The user just came online: everything sent to them while they were offline is now
     * delivered. Tell each sender so their ✓ becomes ✓✓.
     */
    protected function markDeliveredFor(int $userId): void
    {
        $senders = Message::where('receiver_id', $userId)
            ->whereNull('delivered_at')
            ->distinct()
            ->pluck('sender_id');

        if ($senders->isEmpty()) {
            return;
        }

        Message::where('receiver_id', $userId)
            ->whereNull('delivered_at')
            ->update(['delivered_at' => now()]);

        foreach ($senders as $senderId) {
            $this->sendToUser((int) $senderId, ['type' => 'delivered', 'to' => $userId]);
        }
    }

    public function onClose(ConnectionInterface $conn)
    {
        $uid = $this->userOf[$conn->resourceId] ?? null;
        unset($this->userOf[$conn->resourceId]);

        if ($uid) {
            unset($this->byUser[$uid][$conn->resourceId]);

            if (empty($this->byUser[$uid])) {
                unset($this->byUser[$uid]);
                $this->broadcastPresence($uid, false);
            }
        }

        $this->log("Disconnected: {$conn->resourceId}");
    }

    public function onError(ConnectionInterface $conn, \Exception $e)
    {
        $this->log("Error: {$e->getMessage()}");
        $conn->close();
    }

    protected function sendToUser(int $userId, array $payload, ?ConnectionInterface $except = null): void
    {
        $json = json_encode($payload);

        foreach ($this->byUser[$userId] ?? [] as $conn) {
            if ($conn !== $except) {
                $conn->send($json);
            }
        }
    }

    protected function broadcastPresence(int $userId, bool $online): void
    {
        $json = json_encode(['type' => 'presence', 'user' => $userId, 'online' => $online]);

        foreach ($this->byUser as $uid => $conns) {
            if ($uid === $userId) {
                continue;
            }
            foreach ($conns as $conn) {
                $conn->send($json);
            }
        }
    }

    /** @return list<int> */
    protected function onlineUserIds(): array
    {
        return array_keys($this->byUser);
    }

    protected function log(string $line): void
    {
        echo '['.date('H:i:s')."] {$line}\n";
    }
}
