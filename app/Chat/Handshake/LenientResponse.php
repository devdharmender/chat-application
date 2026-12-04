<?php

namespace App\Chat\Handshake;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\MessageInterface;

/**
 * guzzlehttp/psr7 v3 only accepts string header values, but ratchet/rfc6455
 * sets "Sec-WebSocket-Version" as the integer 13. That throws during every
 * handshake and the browser sees the socket close with code 1006.
 *
 * This response casts scalar header values to strings so the handshake works.
 */
class LenientResponse extends Response
{
    public function withHeader(string $name, $value): MessageInterface
    {
        return parent::withHeader($name, self::stringify($value));
    }

    public function withAddedHeader(string $name, $value): MessageInterface
    {
        return parent::withAddedHeader($name, self::stringify($value));
    }

    private static function stringify(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => is_scalar($v) ? (string) $v : $v, $value);
        }

        return is_scalar($value) ? (string) $value : $value;
    }
}
