<?php

declare(strict_types=1);

namespace LiveKit\Tests\MockServer\Support;

use LiveKit\Http\TimeLimitedClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Adds the test server's X-Lk-Mock control header to every request the SDK makes,
 * and records what went out and what came back.
 *
 * The header has to reach every attempt -- the API call itself, the
 * /settings/regions fetch, and each failover retry -- because every listener
 * reads its own copy to decide whether to fail. Decorating the PSR-18 client is
 * how we get that: the SDK performs all of its HTTP through the client it is
 * handed, so there is nothing to thread through ClientOptions.
 *
 * It takes a time limit and passes it on, as the client underneath does, so the SDK
 * treats it as the one it found itself, and this suite sends its requests the way an
 * application that passes in no client does.
 */
final class DirectiveHttpClient implements TimeLimitedClient
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    /**
     * Index-aligned with $requests: an attempt that threw records null rather than
     * nothing, so requests()[n] and the response at n always describe the same
     * attempt. Dropping the entry instead would silently shift every index after a
     * transport failure -- exactly the case a failover test is about.
     *
     * @var list<ResponseInterface|null>
     */
    private array $responses = [];

    private int $unlimited = 0;

    /** @param array<string, mixed> $directives sent as X-Lk-Mock; omitted entirely when empty */
    public function __construct(
        private readonly TimeLimitedClient $inner,
        private readonly array $directives = [],
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        ++$this->unlimited;

        return $this->record($request, $this->inner->sendRequest(...));
    }

    public function sendWithin(RequestInterface $request, int $seconds): ResponseInterface
    {
        return $this->record(
            $request,
            fn (RequestInterface $request): ResponseInterface => $this->inner->sendWithin($request, $seconds),
        );
    }

    /** @param \Closure(RequestInterface): ResponseInterface $send */
    private function record(RequestInterface $request, \Closure $send): ResponseInterface
    {
        if ($this->directives !== []) {
            $request = $request->withHeader('X-Lk-Mock', json_encode($this->directives, JSON_THROW_ON_ERROR));
        }

        $this->requests[] = $request;

        try {
            $response = $send($request);
        } catch (\Throwable $e) {
            $this->responses[] = null;

            throw $e;
        }

        $this->responses[] = $response;

        return $response;
    }

    /**
     * Every URI the SDK actually requested, in order. A failover run shows the
     * primary, then /settings/regions, then the fallback region.
     *
     * @return list<string>
     */
    public function uris(): array
    {
        return array_map(static fn (RequestInterface $r): string => (string) $r->getUri(), $this->requests);
    }

    /**
     * The host:port of each attempt, in order.
     *
     * @return list<string>
     */
    public function hosts(): array
    {
        return array_map(static fn (RequestInterface $r): string => $r->getUri()->getAuthority(), $this->requests);
    }

    /**
     * The X-Lk-Mock-Region value of each attempt, in order and index-aligned with
     * requests(). The mock sets it to the index of the listener that served the
     * request and leaves it blank on a region it made fail, so this is how a test
     * proves which region answered. An attempt that never got a response -- a
     * dropped connection -- reads as an empty string.
     *
     * @return list<string>
     */
    public function servingRegions(): array
    {
        return array_map(
            static fn (?ResponseInterface $r): string => $r?->getHeaderLine('X-Lk-Mock-Region') ?? '',
            $this->responses
        );
    }

    /** @return list<RequestInterface> */
    public function requests(): array
    {
        return $this->requests;
    }

    public function attempts(): int
    {
        return count($this->requests);
    }

    /** How many of them were sent with no limit on how long to wait for the answer. */
    public function unlimitedAttempts(): int
    {
        return $this->unlimited;
    }
}
