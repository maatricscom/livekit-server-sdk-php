<?php

declare(strict_types=1);

namespace LiveKit\Tests\Services;

use LiveKit\Options\CreateIngressOptions;
use LiveKit\Options\ListIngressOptions;
use LiveKit\Options\UpdateIngressOptions;
use LiveKit\Proto\CreateIngressRequest;
use LiveKit\Proto\DeleteIngressRequest;
use LiveKit\Proto\IngressAudioEncodingPreset;
use LiveKit\Proto\IngressAudioOptions;
use LiveKit\Proto\IngressInfo;
use LiveKit\Proto\IngressInput;
use LiveKit\Proto\ListIngressRequest;
use LiveKit\Proto\ListIngressResponse;
use LiveKit\Proto\TokenPagination;
use LiveKit\Proto\UpdateIngressRequest;
use LiveKit\Services\IngressClient;
use LiveKit\Tests\Support\TwirpTestCase;
use Psr\Http\Message\ResponseInterface;

final class IngressClientTest extends TwirpTestCase
{
    public function testCreateIngressPostsRequestAndReturnsInfo(): void
    {
        $expected = new IngressInfo();
        $expected->setIngressId('IN_abc123');
        $expected->setRoomName('my-room');
        $expected->setUrl('rtmp://test.livekit.cloud/x');

        $this->http->pushResponse($this->protoResponse($expected));

        $client = new IngressClient(
            self::HOST,
            self::API_KEY,
            self::API_SECRET,
            httpClient: $this->http,
        );

        $audio = new IngressAudioOptions();
        $audio->setName('audio');
        $audio->setPreset(IngressAudioEncodingPreset::OPUS_MONO_64KBS);

        $info = $client->createIngress(new CreateIngressOptions(
            inputType: IngressInput::RTMP_INPUT,
            name: 'my-ingress',
            roomName: 'my-room',
            participantIdentity: 'ingress-bot',
            participantName: 'Ingress Bot',
            participantMetadata: '{"src":"obs"}',
            enableTranscoding: true,
            enabled: false,
            audio: $audio,
        ));

        self::assertSame('IN_abc123', $info->getIngressId());
        self::assertSame('my-room', $info->getRoomName());

        self::assertSame(1, $this->http->requestCount());
        $request = $this->http->lastRequest();

        $this->assertTwirpRequest($request, 'Ingress', 'CreateIngress');

        $sent = $this->decodeRequest(CreateIngressRequest::class);
        self::assertSame(IngressInput::RTMP_INPUT, $sent->getInputType());
        self::assertSame('my-ingress', $sent->getName());
        self::assertSame('my-room', $sent->getRoomName());
        self::assertSame('ingress-bot', $sent->getParticipantIdentity());
        self::assertSame('Ingress Bot', $sent->getParticipantName());
        self::assertSame('{"src":"obs"}', $sent->getParticipantMetadata());
        self::assertSame('', $sent->getUrl());
        self::assertTrue($sent->hasEnableTranscoding());
        self::assertTrue($sent->getEnableTranscoding());
        self::assertTrue($sent->hasEnabled());
        self::assertFalse($sent->getEnabled());
        self::assertNotNull($sent->getAudio());
        self::assertSame('audio', $sent->getAudio()->getName());
        self::assertSame(IngressAudioEncodingPreset::OPUS_MONO_64KBS, $sent->getAudio()->getPreset());
        self::assertNull($sent->getVideo());

        $this->assertVideoGrant(['ingressAdmin' => true], $request);

        $claims = $this->claims($request);
        self::assertSame(self::API_KEY, $claims['iss']);
    }

    public function testUpdateIngressSendsIngressIdAndChangedFields(): void
    {
        $expected = new IngressInfo();
        $expected->setIngressId('IN_abc123');
        $expected->setName('renamed');

        $this->http->pushResponse($this->protoResponse($expected));

        $client = new IngressClient(
            self::HOST,
            self::API_KEY,
            self::API_SECRET,
            httpClient: $this->http,
        );

        $info = $client->updateIngress('IN_abc123', new UpdateIngressOptions(
            name: 'renamed',
            roomName: 'other-room',
            participantIdentity: 'ingress-bot-2',
            participantName: 'Ingress Bot 2',
            participantMetadata: '{"src":"ffmpeg"}',
            enableTranscoding: false,
            enabled: true,
        ));

        self::assertSame('renamed', $info->getName());

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'Ingress', 'UpdateIngress');

        $sent = $this->decodeRequest(UpdateIngressRequest::class);
        self::assertSame('IN_abc123', $sent->getIngressId());
        self::assertSame('renamed', $sent->getName());
        self::assertSame('other-room', $sent->getRoomName());
        self::assertSame('ingress-bot-2', $sent->getParticipantIdentity());
        self::assertSame('Ingress Bot 2', $sent->getParticipantName());
        self::assertSame('{"src":"ffmpeg"}', $sent->getParticipantMetadata());
        self::assertTrue($sent->hasEnableTranscoding());
        self::assertFalse($sent->getEnableTranscoding());
        self::assertTrue($sent->hasEnabled());
        self::assertTrue($sent->getEnabled());
        self::assertNull($sent->getAudio());
        self::assertNull($sent->getVideo());

        $this->assertVideoGrant(['ingressAdmin' => true], $request);
    }

    public function testUpdateIngressOmitsUnsetOptionalBooleans(): void
    {
        $this->http->pushResponse($this->protoResponse(new IngressInfo()));

        $client = new IngressClient(
            self::HOST,
            self::API_KEY,
            self::API_SECRET,
            httpClient: $this->http,
        );

        $client->updateIngress('IN_abc123', new UpdateIngressOptions(name: 'renamed'));

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'Ingress', 'UpdateIngress');

        $sent = $this->decodeRequest(UpdateIngressRequest::class);
        self::assertSame('IN_abc123', $sent->getIngressId());
        self::assertSame('renamed', $sent->getName());
        self::assertFalse($sent->hasEnableTranscoding());
        self::assertFalse($sent->hasEnabled());
        self::assertSame('', $sent->getRoomName());

        $this->assertVideoGrant(['ingressAdmin' => true], $request);
    }

    public function testListAllIngressUnwrapsItems(): void
    {
        $first = new IngressInfo();
        $first->setIngressId('IN_1');
        $second = new IngressInfo();
        $second->setIngressId('IN_2');

        $listResponse = new ListIngressResponse();
        $listResponse->setItems([$first, $second]);

        $this->http->pushResponse($this->protoResponse($listResponse));

        $client = new IngressClient(
            self::HOST,
            self::API_KEY,
            self::API_SECRET,
            httpClient: $this->http,
        );

        $items = $client->listAllIngress(new ListIngressOptions(
            roomName: 'my-room',
            ingressId: 'IN_1',
            pageToken: 'page-2',
        ));

        self::assertCount(2, $items);
        self::assertContainsOnlyInstancesOf(IngressInfo::class, $items);
        self::assertSame('IN_1', $items[0]->getIngressId());
        self::assertSame('IN_2', $items[1]->getIngressId());

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'Ingress', 'ListIngress');

        $sent = $this->decodeRequest(ListIngressRequest::class);
        self::assertSame('my-room', $sent->getRoomName());
        self::assertSame('IN_1', $sent->getIngressId());
        self::assertNotNull($sent->getPageToken());
        self::assertSame('page-2', $sent->getPageToken()->getToken());

        $this->assertVideoGrant(['ingressAdmin' => true], $request);
    }

    public function testListAllIngressWithoutOptionsSendsEmptyRequest(): void
    {
        $this->http->pushResponse($this->protoResponse(new ListIngressResponse()));

        $client = new IngressClient(
            self::HOST,
            self::API_KEY,
            self::API_SECRET,
            httpClient: $this->http,
        );

        $items = $client->listAllIngress();

        self::assertSame([], $items);

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'Ingress', 'ListIngress');
        self::assertSame('', $this->http->lastBody());

        $sent = $this->decodeRequest(ListIngressRequest::class);
        self::assertSame('', $sent->getRoomName());
        self::assertSame('', $sent->getIngressId());
        self::assertNull($sent->getPageToken());

        $this->assertVideoGrant(['ingressAdmin' => true], $request);
    }

    public function testDeleteIngressSendsIngressIdOnly(): void
    {
        $expected = new IngressInfo();
        $expected->setIngressId('IN_abc123');

        $this->http->pushResponse($this->protoResponse($expected));

        $client = new IngressClient(
            self::HOST,
            self::API_KEY,
            self::API_SECRET,
            httpClient: $this->http,
        );

        $info = $client->deleteIngress('IN_abc123');

        self::assertSame('IN_abc123', $info->getIngressId());

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'Ingress', 'DeleteIngress');

        $sent = $this->decodeRequest(DeleteIngressRequest::class);
        self::assertSame('IN_abc123', $sent->getIngressId());

        $this->assertVideoGrant(['ingressAdmin' => true], $request);
    }

    public function testListAllIngressFollowsTheCursorUntilTheServerStopsSendingOne(): void
    {
        $cursor = new TokenPagination();
        $cursor->setToken('page-2');

        $one = new IngressInfo();
        $one->setIngressId('IN_one');
        $first = new ListIngressResponse();
        $first->setItems([$one]);
        $first->setNextPageToken($cursor);

        $two = new IngressInfo();
        $two->setIngressId('IN_two');
        $second = new ListIngressResponse();
        $second->setItems([$two]);

        $this->http->pushResponse($this->protoResponse($first));
        $this->http->pushResponse($this->protoResponse($second));

        $client = new IngressClient(
            self::HOST,
            self::API_KEY,
            self::API_SECRET,
            httpClient: $this->http,
        );

        $items = $client->listAllIngress();

        self::assertSame(['IN_one', 'IN_two'], array_map(
            static fn (IngressInfo $info): string => $info->getIngressId(),
            $items,
        ));

        self::assertSame(2, $this->http->requestCount());
        self::assertSame('page-2', $this->decodeRequest(ListIngressRequest::class)->getPageToken()?->getToken());
    }

    public function testListIngressMakesOneRequestAndHandsTheCursorBack(): void
    {
        $this->http->pushResponse($this->page('page-2', 'IN_one'));

        $page = $this->ingressClient()->listIngress(new ListIngressOptions(roomName: 'my-room'));

        self::assertSame(1, $this->http->requestCount(), 'One page means one request.');
        self::assertCount(1, $page->getItems());
        self::assertSame('page-2', $page->getNextPageToken()?->getToken(), 'The cursor is the point of this call.');
    }

    public function testIterateIngressAsksForTheNextPageOnlyWhenTheCallerReachesForIt(): void
    {
        // Only one page is queued. MockHttpClient throws when it is asked for a
        // response it does not have, so an eager second request fails this test
        // rather than passing it quietly.
        $this->http->pushResponse($this->page('page-2', 'IN_one', 'IN_two'));

        foreach ($this->ingressClient()->iterateIngress() as $info) {
            self::assertSame('IN_one', $info->getIngressId());

            break;
        }

        self::assertSame(1, $this->http->requestCount(), 'Stopping early has to stop the requests too.');
    }

    public function testListAllIngressStopsWhenTheServerGoesRoundInACircle(): void
    {
        // Two cursors that point at each other. Remembering only the last one would not
        // notice, and the walk would go on until the process died.
        $this->http->pushResponse($this->page('a', 'IN_1'));
        $this->http->pushResponse($this->page('b', 'IN_2'));
        $this->http->pushResponse($this->page('a', 'IN_3'));
        $this->http->pushResponse($this->page('b', 'IN_4'));

        $items = $this->ingressClient()->listAllIngress();

        self::assertSame(3, $this->http->requestCount(), 'The repeat has to end the walk.');
        self::assertCount(3, $items, 'What was fetched before the repeat is still returned.');
    }

    private function ingressClient(): IngressClient
    {
        return new IngressClient(self::HOST, self::API_KEY, self::API_SECRET, httpClient: $this->http);
    }

    private function page(string $nextPageToken, string ...$ingressIds): ResponseInterface
    {
        $page = new ListIngressResponse()->setNextPageToken(new TokenPagination()->setToken($nextPageToken));
        $page->setItems(array_map(static fn (string $id): IngressInfo => new IngressInfo()->setIngressId($id), array_values($ingressIds)));

        return $this->protoResponse($page);
    }
}
