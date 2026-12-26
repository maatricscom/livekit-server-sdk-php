<?php

declare(strict_types=1);

namespace LiveKit\Http;

use GuzzleHttp\ClientInterface as GuzzleClient;
use GuzzleHttp\RequestOptions;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\Psr18Client as SymfonyClient;

/**
 * The HTTP client discovery found, held to a time limit and to the host it was given.
 *
 * Nobody configured this one, and left alone Guzzle waits forever for a server that does
 * not answer, and Symfony's client goes where a redirect sends it. A client the application
 * passed in is never wrapped: how it is set up is the application's to choose.
 *
 * Neither library is a dependency. Naming a class that is not installed does no harm here,
 * because nothing asks for it to be loaded.
 *
 * @internal
 */
final readonly class DiscoveredClient implements TimeLimitedClient
{
    private function __construct(private (GuzzleClient&ClientInterface)|SymfonyClient $client)
    {
    }

    /**
     * Gives $client itself back when there is no known way to limit it: any but Guzzle's and
     * Symfony's, and Symfony's from before 6.2, which takes no options once it is built.
     */
    public static function wrap(ClientInterface $client): ClientInterface
    {
        if ($client instanceof GuzzleClient) {
            return new self($client);
        }

        // Symfony's client follows redirects. It leaves the token behind, but a 307 takes the
        // body along, with a SIP password or a storage secret in it.
        return method_exists($client, 'withOptions') && $client instanceof SymfonyClient
            ? new self($client->withOptions(['max_redirects' => 0]))
            : $client;
    }

    #[\Override]
    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        return $this->client->sendRequest($request);
    }

    #[\Override]
    public function sendWithin(#[\SensitiveParameter] RequestInterface $request, int $seconds): ResponseInterface
    {
        if ($this->client instanceof SymfonyClient) {
            return $this->client->withOptions([
                'max_duration' => $seconds,
                // How long the connection may be silent, which is all of it while a phone
                // rings. It is 60 seconds unless php.ini says otherwise.
                'timeout' => $seconds,
            ])->sendRequest($request);
        }

        return $this->client->send($request, [
            // sendRequest() takes no options, so this is send() with the two it sets itself.
            // Following a redirect would take the token in the request wherever it points.
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::TIMEOUT => $seconds,
            // Guzzle 8 without ext-curl gives up on a silent connection after 60 seconds too.
            RequestOptions::READ_TIMEOUT => $seconds,
        ]);
    }
}
