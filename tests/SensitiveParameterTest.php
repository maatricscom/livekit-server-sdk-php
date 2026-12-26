<?php

declare(strict_types=1);

namespace LiveKit\Tests;

use LiveKit\AccessToken;
use LiveKit\LiveKitAPI;
use LiveKit\Tests\Support\MockHttpClient;
use LiveKit\Tests\Support\TestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Keeps credentials out of stack traces.
 *
 * An exception carries the arguments of every call on the stack unless
 * zend.exception_ignore_args is on, and without a php.ini it is off. Error trackers
 * read them. So a rejected request would otherwise report the token that made it, and
 * a mistyped host the API secret passed beside it. #[\SensitiveParameter] is what PHP
 * offers against that, and it works only on the parameters that carry it.
 */
final class SensitiveParameterTest extends TestCase
{
    /** What this package calls a parameter that holds a credential. */
    private const string CREDENTIAL = '/secret|password|jwt|token|authHeader|whatsappApiKey|OutputUrls|addDestinations/i';

    /** Matched by the pattern, but a cursor or a timestamp rather than a credential. */
    private const array NOT_A_CREDENTIAL = [
        'LiveKit\Options\ListEgressOptions::__construct($pageToken)',
        'LiveKit\Options\ListIngressOptions::__construct($pageToken)',
        'LiveKit\Services\EgressClient::egressPage($token)',
        'LiveKit\Services\IngressClient::ingressPage($token)',
        'LiveKit\Services\RoomServiceClient::removeParticipant($revokeTokenTs)',
    ];

    /**
     * Read from the code rather than listed, so a parameter added later is held to it.
     */
    public function test_every_parameter_that_carries_a_credential_is_marked(): void
    {
        $marked = 0;
        $unmarked = [];

        foreach (self::handWrittenMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                $name = sprintf('%s::%s($%s)', $method->class, $method->name, $parameter->name);

                if (preg_match(self::CREDENTIAL, $parameter->name) !== 1 || in_array($name, self::NOT_A_CREDENTIAL, true)) {
                    continue;
                }

                if ($parameter->getAttributes(\SensitiveParameter::class) === []) {
                    $unmarked[] = $name;
                } else {
                    ++$marked;
                }
            }
        }

        self::assertSame([], $unmarked, sprintf(
            "These carry a credential that a stack trace would show. Add #[\\SensitiveParameter]:\n  %s",
            implode("\n  ", $unmarked)
        ));
        self::assertGreaterThan(0, $marked, 'Found no credential at all — the scan is broken, not the code.');
    }

    /** @return iterable<string, array{\Closure(MockHttpClient): mixed, string}> */
    public static function failuresHoldingACredential(): iterable
    {
        $api = static function (MockHttpClient $http, string $host = 'https://livekit.example.com'): LiveKitAPI {
            $http->pushResponse(new Response(400, [], '{"code":"invalid_argument","msg":"no"}'));

            return new LiveKitAPI($host, self::API_KEY, self::API_SECRET, null, $http, new Psr17Factory(), new Psr17Factory());
        };

        yield 'the token of a rejected request' => [
            static fn (MockHttpClient $http): mixed => $api($http)->room->listRooms(),
            // How every JWT starts: base64 of `{"`.
            'eyJ',
        ];
        yield 'the API secret beside a mistyped host' => [
            static fn (MockHttpClient $http): mixed => $api($http, 'livekit.example.com'),
            self::API_SECRET,
        ];
        yield 'the API secret beside a missing key' => [
            static fn (): mixed => new AccessToken('', self::API_SECRET),
            self::API_SECRET,
        ];
        yield 'the Meta API key of a refused WhatsApp call' => [
            static fn (MockHttpClient $http): mixed => $api($http)->connector->dialWhatsAppCall('PN', '+15551234567', 'META-KEY', '23.0'),
            'META-KEY',
        ];
        yield 'the stream key of a refused stream update' => [
            static fn (MockHttpClient $http): mixed => $api($http)->egress->updateStream('EG', ['rtmp://example.com/live/STREAM-KEY']),
            'STREAM-KEY',
        ];
    }

    /** @param \Closure(MockHttpClient): mixed $fail */
    #[DataProvider('failuresHoldingACredential')]
    public function test_a_stack_trace_does_not_show_the_credential(\Closure $fail, string $credential): void
    {
        // On in php.ini-production, which would leave this with no arguments to look at.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

        try {
            $fail(new MockHttpClient());
            self::fail('Expected the call to throw.');
        } catch (\LiveKit\Exceptions\LiveKitException $e) {
            $shown = self::argumentsIn($e);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }

        self::assertNotSame([], $shown, 'The trace carried no arguments, so this proves nothing.');

        foreach ($shown as $argument) {
            self::assertStringNotContainsString($credential, $argument);
        }
    }

    /**
     * Every string passed to one of this package's own calls on the stack when $e was
     * thrown, arrays included. The test's frame is left out: the data provider hands it
     * the credential to look for.
     *
     * @return list<string>
     */
    private static function argumentsIn(\Throwable $e): array
    {
        $strings = [];

        foreach ($e->getTrace() as $frame) {
            $class = $frame['class'] ?? '';

            if (! str_starts_with($class, 'LiveKit\\') || str_starts_with($class, 'LiveKit\\Tests\\')) {
                continue;
            }

            $arguments = $frame['args'] ?? [];
            array_walk_recursive($arguments, static function (mixed $argument) use (&$strings): void {
                if (is_string($argument)) {
                    $strings[] = $argument;
                }
            });
        }

        return $strings;
    }

    /** @return iterable<\ReflectionMethod> */
    private static function handWrittenMethods(): iterable
    {
        $root = dirname(__DIR__) . '/src';

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);

            if ($file->getExtension() !== 'php' || str_starts_with($relative, 'Proto/')) {
                continue;
            }

            $class = 'LiveKit\\' . str_replace('/', '\\', substr($relative, 0, -4));

            // An interface runs no code, so it never appears in a trace.
            if (! class_exists($class)) {
                continue;
            }

            foreach (new \ReflectionClass($class)->getMethods() as $method) {
                if ($method->class === $class) {
                    yield $method;
                }
            }
        }
    }
}
