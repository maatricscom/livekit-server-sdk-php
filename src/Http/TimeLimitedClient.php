<?php

declare(strict_types=1);

namespace LiveKit\Http;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * An HTTP client that can be told how long one request may take, which PSR-18 has no way
 * to say.
 *
 * Per request, because no single limit suits them all. Most calls are answered in
 * milliseconds, while one that waits for a telephone to be picked up stays open for as
 * long as it rings.
 *
 * @internal
 */
interface TimeLimitedClient extends ClientInterface
{
    /**
     * Does what sendRequest() does, for $seconds at the most.
     *
     * A client that returns before the whole body is here can run out of time while the
     * body is read instead, which is then the stream's RuntimeException.
     *
     * @throws ClientExceptionInterface when the time is up, as for any request left without an answer
     */
    public function sendWithin(RequestInterface $request, int $seconds): ResponseInterface;
}
