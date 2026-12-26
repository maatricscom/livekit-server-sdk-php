<?php

declare(strict_types=1);

namespace LiveKit\Tests\MockServer;

use LiveKit\Exceptions\TwirpErrorCode;
use LiveKit\Exceptions\TwirpException;
use LiveKit\Http\Failover;
use LiveKit\Http\RegionCache;
use LiveKit\LiveKitAPI;
use LiveKit\Options\ClientOptions;
use LiveKit\Options\CreateRoomOptions;
use LiveKit\Options\CreateSipParticipantOptions;
use LiveKit\Tests\MockServer\Support\MockServerTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A server that does not answer in time, with the clock running.
 *
 * Which limit a request has and what each HTTP library is told are unit tests. What they
 * cannot show is that the wait ends, which takes a wait, so these are the slow ones here:
 * three seconds at least, being the shortest timeout and the margin on top of it.
 */
final class TimeLimitTest extends MockServerTestCase
{
    public function test_a_server_that_does_not_answer_is_not_waited_for(): void
    {
        $started = hrtime(true);

        try {
            $this->api(['delayMs' => 30_000], new ClientOptions(requestTimeout: 1))->room->listRooms();
            self::fail('Expected the call to throw.');
        } catch (TwirpException $e) {
            self::assertSame(TwirpErrorCode::UNAVAILABLE, $e->getTwirpCode());
        }

        $seconds = (hrtime(true) - $started) / 1e9;

        // The margin is part of the wait. Past it there is only what a busy machine adds.
        self::assertGreaterThan(2.9, $seconds);
        self::assertLessThan(15.0, $seconds);
    }

    public function test_the_call_goes_to_the_next_region_instead(): void
    {
        // Connecting to it works, because the kernel does that without being asked. Nothing
        // accepts the connection after that, so nothing ever answers.
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($silent);
        $primary = 'http://' . stream_socket_get_name($silent, false);

        // Known from an earlier call: this host would not answer for its region list either.
        RegionCache::shared()->put(Failover::hostKey($primary), [self::baseUrl()], 60);

        $room = $this->api(
            // The shortest timeout that still has a second attempt.
            options: new ClientOptions(requestTimeout: Failover::MIN_TIMEOUT_SECONDS, failoverForce: true, failoverBackoffMs: 0),
            host: $primary,
        )->room->createRoom(new CreateRoomOptions(name: 'answered-elsewhere'));

        self::assertSame('answered-elsewhere', $room->getName());
        self::assertSame(['', '0'], $this->http->servingRegions(), 'No answer from the first, and the mock was the second.');
    }

    /** @return iterable<string, array{\Closure(LiveKitAPI): mixed}> */
    public static function callsThatWaitForSomebody(): iterable
    {
        yield 'a telephone that rings' => [static fn (LiveKitAPI $livekit): mixed => $livekit->sip->createSipParticipant(
            'ST_outbound',
            '+15105550123',
            'ringing-room',
            new CreateSipParticipantOptions(waitUntilAnswered: true),
        )];
        yield 'a participant that takes its time' => [
            static fn (LiveKitAPI $livekit): mixed => $livekit->room->performRpc('rpc-room', 'alice', 'greet', '{}'),
        ];
    }

    /**
     * One limit for the whole client would end these: with this timeout every other call
     * is over after three seconds.
     *
     * @param \Closure(LiveKitAPI): mixed $call
     */
    #[DataProvider('callsThatWaitForSomebody')]
    public function test_a_call_that_waits_for_somebody_has_a_longer_limit(\Closure $call): void
    {
        $call($this->api(['delayMs' => 3_500], new ClientOptions(requestTimeout: 1)));

        self::assertSame(['0'], $this->http->servingRegions());
    }
}
