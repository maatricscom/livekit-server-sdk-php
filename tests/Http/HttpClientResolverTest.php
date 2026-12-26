<?php

declare(strict_types=1);

namespace LiveKit\Tests\Http;

use Http\Discovery\ClassDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use LiveKit\Exceptions\ConfigurationException;
use LiveKit\Http\DiscoveredClient;
use LiveKit\Http\HttpClientResolver;
use LiveKit\Http\TimeLimitedClient;
use LiveKit\LiveKitAPI;
use LiveKit\Tests\Support\FixedClientStrategy;
use LiveKit\Tests\Support\MockHttpClient;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class HttpClientResolverTest extends TestCase
{
    public function test_returns_the_injected_client_unchanged(): void
    {
        $client = new MockHttpClient();

        self::assertSame($client, HttpClientResolver::client($client));
    }

    /** One it would hold to a time limit had it found it: the timeout is the application's. */
    public function test_returns_an_injected_client_unchanged_even_when_it_knows_it(): void
    {
        $client = Psr18ClientDiscovery::find();

        self::assertInstanceOf(TimeLimitedClient::class, DiscoveredClient::wrap($client));
        self::assertSame($client, HttpClientResolver::client($client));
    }

    /** Guzzle's or Symfony's, whichever is installed; CI runs this with each alone. */
    public function test_discovers_a_client_when_none_is_injected_and_can_limit_it(): void
    {
        self::assertInstanceOf(TimeLimitedClient::class, HttpClientResolver::client(null));
    }

    public function test_a_discovered_client_it_does_not_know_is_used_as_it_is(): void
    {
        $client = new MockHttpClient();

        self::assertSame($client, FixedClientStrategy::finding(
            $client,
            static fn (): ClientInterface => HttpClientResolver::client(null),
        ));
    }

    public function test_discovers_the_psr17_factories(): void
    {
        self::assertInstanceOf(RequestFactoryInterface::class, HttpClientResolver::requestFactory(null));
        self::assertInstanceOf(StreamFactoryInterface::class, HttpClientResolver::streamFactory(null));
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> */
    public static function thingsToDiscover(): iterable
    {
        yield 'a client' => [static fn (): mixed => HttpClientResolver::client(null), 'PSR-18'];
        yield 'a request factory' => [static fn (): mixed => HttpClientResolver::requestFactory(null), 'PSR-17'];
        yield 'a stream factory' => [static fn (): mixed => HttpClientResolver::streamFactory(null), 'PSR-17'];
        yield 'all three, through the facade' => [
            static fn (): mixed => new LiveKitAPI('https://x.livekit.cloud', self::API_KEY, self::API_SECRET),
            'PSR-18',
        ];
    }

    /**
     * An application that installed this package and no HTTP client. The discovery
     * library's own exception is not a LiveKitException and does not say what to do.
     *
     * @param \Closure(): mixed $discover
     */
    #[DataProvider('thingsToDiscover')]
    public function test_says_what_to_install_when_there_is_nothing_to_discover(\Closure $discover, string $missing): void
    {
        $strategies = ClassDiscovery::getStrategies();
        ClassDiscovery::setStrategies([]);

        try {
            $discover();
            self::fail('Expected a ConfigurationException');
        } catch (ConfigurationException $e) {
            self::assertStringContainsString(sprintf('No %s HTTP', $missing), $e->getMessage());
            self::assertStringContainsString('guzzlehttp/', $e->getMessage());
            self::assertNotNull($e->getPrevious());
        } finally {
            ClassDiscovery::setStrategies([...$strategies]);
        }
    }

    public function test_returns_injected_factories_unchanged(): void
    {
        $requestFactory = HttpClientResolver::requestFactory(null);
        $streamFactory = HttpClientResolver::streamFactory(null);

        self::assertSame($requestFactory, HttpClientResolver::requestFactory($requestFactory));
        self::assertSame($streamFactory, HttpClientResolver::streamFactory($streamFactory));
    }
}
