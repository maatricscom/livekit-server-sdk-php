<?php

declare(strict_types=1);

namespace LiveKit\Tests\Http;

use Http\Discovery\ClassDiscovery;
use LiveKit\Exceptions\ConfigurationException;
use LiveKit\Http\HttpClientResolver;
use LiveKit\LiveKitAPI;
use LiveKit\Tests\Support\MockHttpClient;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class HttpClientResolverTest extends TestCase
{
    public function test_returns_the_injected_client_unchanged(): void
    {
        $client = new MockHttpClient();

        self::assertSame($client, HttpClientResolver::client($client));
    }

    public function test_discovers_a_client_when_none_is_injected(): void
    {
        $client = HttpClientResolver::client(null);

        self::assertInstanceOf(\Psr\Http\Client\ClientInterface::class, $client);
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
