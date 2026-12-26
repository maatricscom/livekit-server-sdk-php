<?php

declare(strict_types=1);

namespace LiveKit\Tests\Http;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use LiveKit\Exceptions\TwirpErrorCode;
use LiveKit\Exceptions\TwirpException;
use LiveKit\Http\DiscoveredClient;
use LiveKit\Http\RegionCache;
use LiveKit\Http\TimeLimitedClient;
use LiveKit\LiveKitAPI;
use LiveKit\Options\ClientOptions;
use LiveKit\Options\CreateRoomOptions;
use LiveKit\Proto\Room;
use LiveKit\Tests\Support\FixedClientStrategy;
use LiveKit\Tests\Support\MockHttpClient;
use LiveKit\Tests\Support\TestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient as SymfonyMockHttpClient;
use Symfony\Component\HttpClient\Psr18Client as SymfonyClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The time limit on a client this package found by itself, on the two it can set one on.
 *
 * Each runs on its own library's mock transport, so the options are the ones the library
 * reads and the failures the ones it raises. Nothing here waits: MockServer/TimeLimitTest
 * is where a clock runs out. CI runs this suite with each library alone, which skips the
 * tests of the other.
 */
final class DiscoveredClientTest extends TestCase
{
    /**
     * The redirect is the part that matters. Following one takes the caller's token
     * wherever it points, which is why sendRequest() does not, and send() does unless told.
     */
    #[RequiresMethod(GuzzleClient::class, 'sendRequest')]
    public function test_guzzle_is_used_as_its_sendRequest_uses_it_and_given_the_limit(): void
    {
        $seen = [];
        $answer = static function (RequestInterface $request, array $options) use (&$seen): Response {
            $seen[] = $options;

            return new Response();
        };
        $client = $this->limited(new GuzzleClient(['handler' => new MockHandler([$answer, $answer])]));

        $client->sendRequest($this->request());
        $client->sendWithin($this->request(), 12);

        self::assertCount(2, $seen);
        [$plain, $limited] = $seen;
        self::assertFalse($limited['allow_redirects'] ?? null);

        // read_timeout as well: without ext-curl, Guzzle 8 ends a silence of 60 seconds.
        $expected = $plain + ['timeout' => 12, 'read_timeout' => 12];
        ksort($expected);
        ksort($limited);

        self::assertSame($expected, $limited);
    }

    #[RequiresMethod(GuzzleClient::class, 'sendRequest')]
    #[TestWith([302])]
    #[TestWith([503])]
    public function test_guzzle_hands_back_a_redirect_or_an_error_as_it_came(int $status): void
    {
        // Behind the middleware Guzzle adds by default, which would follow the first, to
        // an answer that is not queued, and throw for the second.
        $answers = new MockHandler([new Response($status, ['Location' => 'https://elsewhere.example.com/'])]);
        $client = $this->limited(new GuzzleClient(['handler' => HandlerStack::create($answers)]));

        self::assertSame($status, $client->sendWithin($this->request(), 12)->getStatusCode());
    }

    /**
     * Two options, because Symfony counts two things. "timeout" is how long the connection
     * may be silent, 60 seconds unless php.ini differs, and a phone can ring for longer.
     */
    #[RequiresMethod(SymfonyClient::class, 'withOptions')]
    public function test_symfony_is_given_the_limit_and_may_be_silent_for_all_of_it(): void
    {
        $seen = [];
        $client = $this->limited(self::symfony(
            static function (string $method, string $url, array $options) use (&$seen): MockResponse {
                $seen[] = $options;

                return new MockResponse();
            },
        ));

        $client->sendRequest($this->request());
        $client->sendWithin($this->request(), 90);

        self::assertCount(2, $seen);
        [$plain, $limited] = $seen;

        $expected = array_replace($plain, ['timeout' => 90.0, 'max_duration' => 90.0]);
        ksort($expected);
        ksort($limited);

        self::assertSame($expected, $limited);
    }

    /**
     * Symfony's client follows a redirect unless told not to, and leaves the token behind
     * but not the body: a 307 took a SIP password or a storage secret wherever it pointed.
     */
    #[RequiresMethod(SymfonyClient::class, 'withOptions')]
    public function test_symfony_does_not_follow_a_redirect_with_or_without_a_limit(): void
    {
        $redirects = [];
        $client = $this->limited(self::symfony(
            static function (string $method, string $url, array $options) use (&$redirects): MockResponse {
                $redirects[] = $options['max_redirects'];

                return new MockResponse('', ['http_code' => 307]);
            },
        ));

        self::assertSame(307, $client->sendRequest($this->request())->getStatusCode());
        self::assertSame(307, $client->sendWithin($this->request(), 12)->getStatusCode());
        self::assertSame([0, 0], $redirects);
    }

    public function test_a_client_it_does_not_know_is_left_alone(): void
    {
        $client = new MockHttpClient();

        self::assertSame($client, DiscoveredClient::wrap($client));
    }

    /**
     * A client whose first request runs out of time, with a region list and a room behind
     * it. It logs the host of each.
     *
     * @return iterable<string, array{class-string, \Closure(\ArrayObject<int, string>): ClientInterface}>
     */
    public static function clientsThatRunOutOfTime(): iterable
    {
        $regions = '{"regions":[{"url":"https://other.livekit.cloud"}]}';
        $room = new Room()->setName('my-room')->serializeToString();

        yield 'Guzzle' => [
            GuzzleClient::class,
            static function (\ArrayObject $hosts) use ($regions, $room): ClientInterface {
                $answer = static function (RequestInterface $request) use ($hosts, $regions, $room): Response|\Throwable {
                    $hosts[] = $request->getUri()->getHost();

                    return match (count($hosts)) {
                        1 => new ConnectException('cURL error 28: Operation timed out', $request),
                        2 => new Response(200, [], $regions),
                        default => new Response(200, [], $room),
                    };
                };

                return new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([$answer, $answer, $answer]))]);
            },
        ];

        yield 'Symfony' => [
            SymfonyClient::class,
            self::symfonyAnswering(static fn (): MockResponse => new MockResponse('', ['error' => 'Operation timed out']), $regions, $room),
        ];

        // This client returns once it has the headers, so its time can also run out later,
        // with part of the body here.
        yield 'Symfony, half way through the answer' => [
            SymfonyClient::class,
            self::symfonyAnswering(static fn (): MockResponse => new MockResponse((static function () use ($room): iterable {
                yield $room;

                throw new TransportException('Operation timed out');
            })()), $regions, $room),
        ];
    }

    /**
     * @param \Closure(): MockResponse $first
     *
     * @return \Closure(\ArrayObject<int, string>): ClientInterface
     */
    private static function symfonyAnswering(\Closure $first, string $regions, string $room): \Closure
    {
        return static fn (\ArrayObject $hosts): ClientInterface => self::symfony(
            static function (string $method, string $url) use ($hosts, $first, $regions, $room): MockResponse {
                $hosts[] = (string) parse_url($url, PHP_URL_HOST);

                return match (count($hosts)) {
                    1 => $first(),
                    2 => new MockResponse($regions),
                    default => new MockResponse($room),
                };
            },
        );
    }

    /**
     * @param class-string                                           $library
     * @param \Closure(\ArrayObject<int, string>): ClientInterface $client
     */
    #[DataProvider('clientsThatRunOutOfTime')]
    public function test_a_call_that_ran_out_of_time_goes_to_the_next_region(string $library, \Closure $client): void
    {
        $hosts = new \ArrayObject();
        $room = $this->livekitFinding($library, $client, $hosts)->room->createRoom(new CreateRoomOptions(name: 'my-room'));

        self::assertSame('my-room', $room->getName());
        self::assertSame(
            ['example.livekit.cloud', 'example.livekit.cloud', 'other.livekit.cloud'],
            $hosts->getArrayCopy(),
        );
    }

    /**
     * Running out of time does not say whether the phone is ringing.
     *
     * @param class-string                                           $library
     * @param \Closure(\ArrayObject<int, string>): ClientInterface $client
     */
    #[DataProvider('clientsThatRunOutOfTime')]
    public function test_a_call_that_may_have_rung_a_phone_does_not(string $library, \Closure $client): void
    {
        $hosts = new \ArrayObject();

        try {
            $this->livekitFinding($library, $client, $hosts)->sip->createSipParticipant('ST', '+15105550123', 'my-room');
            self::fail('Expected a TwirpException');
        } catch (TwirpException $e) {
            self::assertSame(TwirpErrorCode::UNAVAILABLE, $e->getTwirpCode());
        }

        self::assertSame(['example.livekit.cloud'], $hosts->getArrayCopy());
    }

    /**
     * An API that was passed no HTTP client and finds this one.
     *
     * @param class-string                                           $library
     * @param \Closure(\ArrayObject<int, string>): ClientInterface $client
     * @param \ArrayObject<int, string>                             $hosts
     */
    private function livekitFinding(string $library, \Closure $client, \ArrayObject $hosts): LiveKitAPI
    {
        if (!class_exists($library)) {
            self::markTestSkipped(sprintf('%s is not installed.', $library));
        }

        RegionCache::shared()->clear();

        return FixedClientStrategy::finding($client($hosts), static fn (): LiveKitAPI => new LiveKitAPI(
            'https://example.livekit.cloud',
            self::API_KEY,
            self::API_SECRET,
            new ClientOptions(failoverBackoffMs: 0),
        ));
    }

    private function limited(ClientInterface $client): TimeLimitedClient
    {
        $wrapped = DiscoveredClient::wrap($client);
        self::assertInstanceOf(TimeLimitedClient::class, $wrapped);

        return $wrapped;
    }

    private static function symfony(callable $answer): SymfonyClient
    {
        $psr17 = new Psr17Factory();

        return new SymfonyClient(new SymfonyMockHttpClient($answer), $psr17, $psr17);
    }

    private function request(): RequestInterface
    {
        return new Request('POST', 'https://example.livekit.cloud/twirp/livekit.RoomService/ListRooms');
    }
}
