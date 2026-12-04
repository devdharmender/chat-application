<?php

namespace App\Console\Commands;

use App\Chat\ChatServer;
use App\Chat\ChatWsServer;
use Illuminate\Console\Command;
use Ratchet\Http\HttpServer;
use Ratchet\Server\IoServer;
use React\EventLoop\Loop;
use React\Socket\SocketServer;
use ReflectionProperty;

class ChatServe extends Command
{
    protected $signature = 'chat:serve {--host=0.0.0.0} {--port=}';

    protected $description = 'Start the WebSocket server for chat messages and call signaling';

    public function handle(): void
    {
        $host = (string) $this->option('host');
        $port = (int) ($this->option('port') ?: config('services.chat.ws_port', 8080));

        $loop = Loop::get();
        // tcp_nodelay: send small packets (chat messages, call signaling) immediately
        // instead of letting the OS batch them (Nagle's algorithm)
        $socket = new SocketServer("{$host}:{$port}", ['tcp' => ['tcp_nodelay' => true]], $loop);

        $wsServer = new ChatWsServer(new ChatServer);
        $wsServer->enableKeepAlive($loop, 30);

        $httpServer = new HttpServer($wsServer);
        $parser = (new ReflectionProperty(HttpServer::class, '_reqParser'))->getValue($httpServer);
        $parser->maxSize = 32 * 1024;

        new IoServer($httpServer, $socket, $loop);

        $this->info("Chat WebSocket server running on ws://{$host}:{$port}");

        $loop->run();
    }
}
