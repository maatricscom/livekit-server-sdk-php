<?php

declare(strict_types=1);

namespace LiveKit\Tests\Support;

use LiveKit\Http\TimeLimitedClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Stands in for the HTTP client this package finds by itself, which is the only kind it
 * holds to a time limit. Answers from a MockHttpClient and records each request's limit.
 */
final class LimitRecordingClient implements TimeLimitedClient
{
    /** @var list<int|null> */
    private array $limits = [];

    public function __construct(private readonly MockHttpClient $inner)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->limits[] = null;

        return $this->inner->sendRequest($request);
    }

    public function sendWithin(RequestInterface $request, int $seconds): ResponseInterface
    {
        $this->limits[] = $seconds;

        return $this->inner->sendRequest($request);
    }

    /**
     * The limit of each request, in seconds and in order; null for one sent without.
     *
     * @return list<int|null>
     */
    public function limits(): array
    {
        return $this->limits;
    }
}
