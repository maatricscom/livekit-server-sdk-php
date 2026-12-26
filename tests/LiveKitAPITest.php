<?php

declare(strict_types=1);

namespace LiveKit\Tests;

use LiveKit\Enums\WireFormat;
use LiveKit\Exceptions\ConfigurationException;
use LiveKit\LiveKitAPI;
use LiveKit\Options\ClientOptions;
use LiveKit\Services\AgentDispatchClient;
use LiveKit\Services\ConnectorClient;
use LiveKit\Services\EgressClient;
use LiveKit\Services\IngressClient;
use LiveKit\Services\RoomServiceClient;
use LiveKit\Services\SipClient;
use LiveKit\Tests\Support\MockHttpClient;
use LiveKit\Tests\Support\TestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;

final class LiveKitAPITest extends TestCase
{
    private function client(?MockHttpClient $http = null): LiveKitAPI
    {
        $factory = new Psr17Factory();

        return new LiveKitAPI(
            'https://example.livekit.cloud',
            self::API_KEY,
            self::API_SECRET,
            null,
            $http ?? new MockHttpClient(),
            $factory,
            $factory,
        );
    }

    public function test_exposes_every_service_client(): void
    {
        $client = $this->client();

        self::assertInstanceOf(RoomServiceClient::class, $client->room);
        self::assertInstanceOf(EgressClient::class, $client->egress);
        self::assertInstanceOf(IngressClient::class, $client->ingress);
        self::assertInstanceOf(SipClient::class, $client->sip);
        self::assertInstanceOf(AgentDispatchClient::class, $client->agentDispatch);
        self::assertInstanceOf(ConnectorClient::class, $client->connector);
    }

    public function test_service_clients_are_stable_across_accesses(): void
    {
        $client = $this->client();

        self::assertSame($client->room, $client->room);
    }

    /**
     * What the facade is for: one set of credentials, one set of options and one HTTP
     * client behind all of them.
     */
    public function test_every_service_client_sends_through_the_injected_http_client_with_the_given_options(): void
    {
        $http = new MockHttpClient();
        $factory = new Psr17Factory();

        $api = new LiveKitAPI(
            // Resolves nowhere, so a client that went and found an HTTP client of its own
            // fails to connect instead of reaching somebody.
            'https://livekit.invalid',
            self::API_KEY,
            self::API_SECRET,
            new ClientOptions(token: 'pre-signed', wireFormat: WireFormat::Json),
            $http,
            $factory,
            $factory,
        );

        $calls = [
            'RoomService' => static fn (): mixed => $api->room->listRooms(),
            'Egress' => static fn (): mixed => $api->egress->listEgress(),
            'Ingress' => static fn (): mixed => $api->ingress->listIngress(),
            'SIP' => static fn (): mixed => $api->sip->listSipInboundTrunk(),
            'AgentDispatchService' => static fn (): mixed => $api->agentDispatch->listDispatch('my-room'),
            'Connector' => static fn (): mixed => $api->connector->disconnectWhatsAppCall('WACID', 'meta-api-key'),
        ];

        self::assertCount(count(get_object_vars($api)), $calls, 'A client was added to the facade; call it here.');

        foreach ($calls as $service => $call) {
            $http->pushResponse(new Response(200));
            $call();

            $sent = $http->lastRequest();
            self::assertStringContainsString('/livekit.' . $service . '/', $sent->getUri()->getPath());
            self::assertSame('Bearer pre-signed', $sent->getHeaderLine('Authorization'));
            self::assertSame('application/json', $sent->getHeaderLine('Content-Type'));
        }

        self::assertSame(count($calls), $http->requestCount());
    }

    public function test_falls_back_to_environment_configuration(): void
    {
        $this->withEnv([
            'LIVEKIT_URL' => 'https://env.livekit.cloud',
            'LIVEKIT_API_KEY' => 'env-key',
            'LIVEKIT_API_SECRET' => 'env-secret-that-is-long-enough-yes',
        ], function (): void {
            $factory = new Psr17Factory();
            $client = new LiveKitAPI(null, null, null, null, new MockHttpClient(), $factory, $factory);

            self::assertInstanceOf(RoomServiceClient::class, $client->room);
        });
    }

    public function test_requires_a_host(): void
    {
        $this->withEnv(['LIVEKIT_URL' => null], function (): void {
            $this->expectException(ConfigurationException::class);

            new LiveKitAPI(null, self::API_KEY, self::API_SECRET);
        });
    }
}
