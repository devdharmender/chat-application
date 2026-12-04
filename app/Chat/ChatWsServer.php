<?php

namespace App\Chat;

use App\Chat\Handshake\LenientResponseFactory;
use Ratchet\ComponentInterface;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use Ratchet\WebSocket\WsServer;
use ReflectionProperty;

/**
 * Ratchet's WsServer with a handshake negotiator that works with guzzlehttp/psr7 v3.
 *
 * WsServer builds its negotiator privately with no way to configure it, so the
 * negotiator is swapped through reflection.
 */
class ChatWsServer extends WsServer
{
    public function __construct(ComponentInterface $component)
    {
        parent::__construct($component);

        $negotiator = new ServerNegotiator(new RequestVerifier, new LenientResponseFactory);
        $negotiator->setStrictSubProtocolCheck(true);

        (new ReflectionProperty(WsServer::class, 'handshakeNegotiator'))->setValue($this, $negotiator);
    }
}
