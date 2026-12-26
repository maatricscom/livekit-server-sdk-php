<?php

declare(strict_types=1);

namespace LiveKit\Tests\Services;

use LiveKit\Contracts\SipClientInterface;
use LiveKit\Exceptions\SipCallError;
use LiveKit\Exceptions\TwirpException;
use LiveKit\Http\RegionCache;
use LiveKit\Options\CreateSipDispatchRuleOptions;
use LiveKit\Options\CreateSipInboundTrunkOptions;
use LiveKit\Options\CreateSipOutboundTrunkOptions;
use LiveKit\Options\CreateSipParticipantOptions;
use LiveKit\Options\ListSipDispatchRuleOptions;
use LiveKit\Options\ListSipTrunkOptions;
use LiveKit\Options\SipDispatchRuleUpdateOptions;
use LiveKit\Options\SipInboundTrunkUpdateOptions;
use LiveKit\Options\SipOutboundTrunkUpdateOptions;
use LiveKit\Options\TransferSipParticipantOptions;
use LiveKit\Proto\CreateSIPDispatchRuleRequest;
use LiveKit\Proto\CreateSIPInboundTrunkRequest;
use LiveKit\Proto\CreateSIPOutboundTrunkRequest;
use LiveKit\Proto\CreateSIPParticipantRequest;
use LiveKit\Proto\DeleteSIPDispatchRuleRequest;
use LiveKit\Proto\DeleteSIPTrunkRequest;
use LiveKit\Proto\GetSIPInboundTrunkRequest;
use LiveKit\Proto\GetSIPInboundTrunkResponse;
use LiveKit\Proto\GetSIPOutboundTrunkRequest;
use LiveKit\Proto\GetSIPOutboundTrunkResponse;
use LiveKit\Proto\ListSensitiveInputsResponse;
use LiveKit\Proto\ListSIPDispatchRuleRequest;
use LiveKit\Proto\ListSIPDispatchRuleResponse;
use LiveKit\Proto\ListSIPInboundTrunkRequest;
use LiveKit\Proto\ListSIPInboundTrunkResponse;
use LiveKit\Proto\ListSIPOutboundTrunkRequest;
use LiveKit\Proto\ListSIPOutboundTrunkResponse;
use LiveKit\Proto\ListSIPSensitiveInputsRequest;
use LiveKit\Proto\ListSIPTrunkRequest;
use LiveKit\Proto\ListSIPTrunkResponse;
use LiveKit\Proto\ListUpdate;
use LiveKit\Proto\Pagination;
use LiveKit\Proto\RoomConfiguration;
use LiveKit\Proto\SensitiveInputErrorReason;
use LiveKit\Proto\SensitiveInputInfo;
use LiveKit\Proto\SIPDialtone;
use LiveKit\Proto\SIPDispatchRule;
use LiveKit\Proto\SIPDispatchRuleDirect;
use LiveKit\Proto\SIPDispatchRuleIndividual;
use LiveKit\Proto\SIPDispatchRuleInfo;
use LiveKit\Proto\SIPHeaderOptions;
use LiveKit\Proto\SIPInboundTrunkInfo;
use LiveKit\Proto\SIPOutboundConfig;
use LiveKit\Proto\SIPOutboundTrunkInfo;
use LiveKit\Proto\SIPParticipantInfo;
use LiveKit\Proto\SIPTransferStatus;
use LiveKit\Proto\SIPTransport;
use LiveKit\Proto\SIPTrunkInfo;
use LiveKit\Proto\StartSIPSensitiveInputRequest;
use LiveKit\Proto\StopSensitiveInputResponse;
use LiveKit\Proto\StopSIPSensitiveInputRequest;
use LiveKit\Proto\TransferSIPParticipantRequest;
use LiveKit\Proto\TransferSIPParticipantResponse;
use LiveKit\Proto\UpdateSIPDispatchRuleRequest;
use LiveKit\Proto\UpdateSIPInboundTrunkRequest;
use LiveKit\Proto\UpdateSIPOutboundTrunkRequest;
use LiveKit\Services\SipClient;
use LiveKit\Tests\Support\MockHttpClient;
use LiveKit\Tests\Support\TwirpTestCase;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\ClientExceptionInterface;

final class SipClientTest extends TwirpTestCase
{
    private SipClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $psr17 = $this->psr17();
        $this->client = new SipClient(
            self::HOST,
            self::API_KEY,
            self::API_SECRET,
            null,
            $this->http,
            $psr17,
            $psr17,
        );
    }

    public function testCreateSipInboundTrunk(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPInboundTrunkInfo()
                ->setSipTrunkId('ST_inbound')
                ->setName('main'),
        ));

        $trunk = $this->client->createSipInboundTrunk(
            'main',
            ['+15105550100'],
            new CreateSipInboundTrunkOptions(
                metadata: 'inbound-trunk',
                allowedAddresses: ['1.2.3.4/32'],
                allowedNumbers: ['+15105550199'],
                authUsername: 'sip-user',
                authPassword: 'sip-pass',
                authRealm: 'example.com',
                headers: ['X-Lk' => 'yes'],
                headersToAttributes: ['X-Lk' => 'attr.lk'],
                attributesToHeaders: ['attr.out' => 'X-Out'],
                includeHeaders: SIPHeaderOptions::SIP_X_HEADERS,
                krispEnabled: true,
                ringingTimeout: 25,
                maxCallDuration: 600,
            ),
        );

        // Transport envelope.
        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPInboundTrunk');

        // Grants in the minted JWT: sip.admin, plus a video grant that is present
        // but carries no permissions. assertVideoGrant([]) means present-and-empty,
        // which is the shape the SDK emits for a set-but-empty grant; the absent
        // case would be assertNoVideoGrant().
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);
        self::assertSame(self::API_KEY, $this->claims($request)['iss']);

        // The bytes that actually went on the wire.
        $sentRequest = $this->decodeRequest(CreateSIPInboundTrunkRequest::class);
        $sent = $sentRequest->getTrunk();
        self::assertInstanceOf(SIPInboundTrunkInfo::class, $sent);
        self::assertSame('main', $sent->getName());
        self::assertSame(['+15105550100'], iterator_to_array($sent->getNumbers(), false));
        self::assertSame('inbound-trunk', $sent->getMetadata());
        self::assertSame(['1.2.3.4/32'], iterator_to_array($sent->getAllowedAddresses(), false));
        self::assertSame(['+15105550199'], iterator_to_array($sent->getAllowedNumbers(), false));
        self::assertSame('sip-user', $sent->getAuthUsername());
        self::assertSame('sip-pass', $sent->getAuthPassword());
        self::assertSame('example.com', $sent->getAuthRealm());
        self::assertSame(['X-Lk' => 'yes'], iterator_to_array($sent->getHeaders()));
        self::assertSame(['X-Lk' => 'attr.lk'], iterator_to_array($sent->getHeadersToAttributes()));
        self::assertSame(['attr.out' => 'X-Out'], iterator_to_array($sent->getAttributesToHeaders()));
        self::assertSame(SIPHeaderOptions::SIP_X_HEADERS, $sent->getIncludeHeaders());
        self::assertTrue($sent->getKrispEnabled());
        self::assertSame(25, (int) $sent->getRingingTimeout()?->getSeconds());
        self::assertSame(600, (int) $sent->getMaxCallDuration()?->getSeconds());

        // Return value is the unwrapped response message.
        self::assertSame('ST_inbound', $trunk->getSipTrunkId());
        self::assertSame(1, $this->http->requestCount());
    }

    public function testCreateSipOutboundTrunk(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPOutboundTrunkInfo()->setSipTrunkId('ST_outbound'),
        ));

        $trunk = $this->client->createSipOutboundTrunk(
            'carrier',
            'sip.carrier.example:5060',
            ['+15105550100', '+15105550101'],
            new CreateSipOutboundTrunkOptions(
                transport: SIPTransport::SIP_TRANSPORT_TCP,
                metadata: 'outbound-trunk',
                destinationCountry: 'US',
                authUsername: 'out-user',
                authPassword: 'out-pass',
                headers: ['X-Out' => '1'],
                headersToAttributes: ['X-Out' => 'attr.out'],
                attributesToHeaders: ['attr.in' => 'X-In'],
                includeHeaders: SIPHeaderOptions::SIP_ALL_HEADERS,
                fromHost: 'calls.example.com',
            ),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPOutboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPOutboundTrunkRequest::class)->getTrunk();
        self::assertInstanceOf(SIPOutboundTrunkInfo::class, $sent);
        self::assertSame('carrier', $sent->getName());
        self::assertSame('sip.carrier.example:5060', $sent->getAddress());
        self::assertSame(
            ['+15105550100', '+15105550101'],
            iterator_to_array($sent->getNumbers(), false),
        );
        self::assertSame('outbound-trunk', $sent->getMetadata());
        self::assertSame(SIPTransport::SIP_TRANSPORT_TCP, $sent->getTransport());
        self::assertSame('US', $sent->getDestinationCountry());
        self::assertSame('out-user', $sent->getAuthUsername());
        self::assertSame('out-pass', $sent->getAuthPassword());
        self::assertSame(['X-Out' => '1'], iterator_to_array($sent->getHeaders()));
        self::assertSame(['X-Out' => 'attr.out'], iterator_to_array($sent->getHeadersToAttributes()));
        self::assertSame(['attr.in' => 'X-In'], iterator_to_array($sent->getAttributesToHeaders()));
        self::assertSame(SIPHeaderOptions::SIP_ALL_HEADERS, $sent->getIncludeHeaders());
        self::assertSame('calls.example.com', $sent->getFromHost());

        self::assertSame('ST_outbound', $trunk->getSipTrunkId());
    }

    public function testCreateSipOutboundTrunkDefaultsToAutoTransport(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPOutboundTrunkInfo()));

        $this->client->createSipOutboundTrunk('carrier', 'sip.carrier.example', ['+15105550100']);

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPOutboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPOutboundTrunkRequest::class)->getTrunk();
        self::assertInstanceOf(SIPOutboundTrunkInfo::class, $sent);
        self::assertSame('carrier', $sent->getName());
        self::assertSame('sip.carrier.example', $sent->getAddress());
        self::assertSame(['+15105550100'], iterator_to_array($sent->getNumbers(), false));
        self::assertSame(SIPTransport::SIP_TRANSPORT_AUTO, $sent->getTransport());
        self::assertSame('', $sent->getMetadata());
    }

    public function testUpdateSipInboundTrunkSendsTheReplaceArm(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPInboundTrunkInfo()->setSipTrunkId('ST_inbound')->setName('renamed'),
        ));

        $replacement = new SIPInboundTrunkInfo()
            ->setName('renamed')
            ->setNumbers(['+15105550100'])
            ->setKrispEnabled(true);

        $trunk = $this->client->updateSipInboundTrunk('ST_inbound', $replacement);

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPInboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPInboundTrunkRequest::class);
        self::assertSame('ST_inbound', $sent->getSipTrunkId());
        self::assertSame('replace', $sent->getAction());
        self::assertNull($sent->getUpdate());

        $sentTrunk = $sent->getReplace();
        self::assertInstanceOf(SIPInboundTrunkInfo::class, $sentTrunk);
        self::assertSame('renamed', $sentTrunk->getName());
        self::assertSame(['+15105550100'], iterator_to_array($sentTrunk->getNumbers(), false));
        self::assertTrue($sentTrunk->getKrispEnabled());

        self::assertSame('renamed', $trunk->getName());
    }

    public function testUpdateSipInboundTrunkFieldsSendsTheUpdateArm(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPInboundTrunkInfo()->setSipTrunkId('ST_inbound'),
        ));

        $this->client->updateSipInboundTrunkFields(
            'ST_inbound',
            new SipInboundTrunkUpdateOptions(
                numbers: new ListUpdate()->setAdd(['+15105550111']),
                allowedAddresses: new ListUpdate()->setSet(['10.0.0.0/8']),
                allowedNumbers: new ListUpdate()->setClear(true),
                authUsername: 'new-user',
                authPassword: 'new-pass',
                authRealm: 'realm.example.com',
                name: 'renamed',
                metadata: 'updated',
            ),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPInboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPInboundTrunkRequest::class);
        self::assertSame('ST_inbound', $sent->getSipTrunkId());
        self::assertSame('update', $sent->getAction());
        self::assertNull($sent->getReplace());

        $update = $sent->getUpdate();
        self::assertNotNull($update);
        self::assertNotNull($update->getNumbers());
        self::assertNotNull($update->getAllowedAddresses());
        self::assertNotNull($update->getAllowedNumbers());
        self::assertSame(['+15105550111'], iterator_to_array($update->getNumbers()->getAdd(), false));
        self::assertSame(['10.0.0.0/8'], iterator_to_array($update->getAllowedAddresses()->getSet(), false));
        self::assertTrue($update->getAllowedNumbers()->getClear());
        self::assertSame('new-user', $update->getAuthUsername());
        self::assertSame('new-pass', $update->getAuthPassword());
        self::assertSame('realm.example.com', $update->getAuthRealm());
        self::assertSame('renamed', $update->getName());
        self::assertSame('updated', $update->getMetadata());
    }

    public function testUpdateSipInboundTrunkFieldsOmitsUnsetOptionalScalars(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPInboundTrunkInfo()));

        $this->client->updateSipInboundTrunkFields(
            'ST_inbound',
            new SipInboundTrunkUpdateOptions(name: 'only-the-name'),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPInboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPInboundTrunkRequest::class);
        self::assertSame('ST_inbound', $sent->getSipTrunkId());
        self::assertSame('update', $sent->getAction());

        $update = $sent->getUpdate();
        self::assertNotNull($update);
        self::assertSame('only-the-name', $update->getName());

        // proto3 optional: an untouched field must stay absent, not be sent as ''.
        self::assertFalse($update->hasMetadata());
        self::assertFalse($update->hasAuthUsername());
        self::assertFalse($update->hasAuthPassword());
        self::assertFalse($update->hasAuthRealm());
        self::assertNull($update->getNumbers());
        self::assertNull($update->getAllowedAddresses());
        self::assertNull($update->getAllowedNumbers());
    }

    public function testUpdateSipOutboundTrunkSendsTheReplaceArm(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPOutboundTrunkInfo()->setSipTrunkId('ST_outbound')->setAddress('new.example'),
        ));

        $replacement = new SIPOutboundTrunkInfo()
            ->setName('carrier')
            ->setAddress('new.example')
            ->setTransport(SIPTransport::SIP_TRANSPORT_TLS);

        $trunk = $this->client->updateSipOutboundTrunk('ST_outbound', $replacement);

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPOutboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPOutboundTrunkRequest::class);
        self::assertSame('ST_outbound', $sent->getSipTrunkId());
        self::assertSame('replace', $sent->getAction());
        self::assertNull($sent->getUpdate());

        $sentTrunk = $sent->getReplace();
        self::assertInstanceOf(SIPOutboundTrunkInfo::class, $sentTrunk);
        self::assertSame('new.example', $sentTrunk->getAddress());
        self::assertSame(SIPTransport::SIP_TRANSPORT_TLS, $sentTrunk->getTransport());

        self::assertSame('new.example', $trunk->getAddress());
    }

    public function testUpdateSipOutboundTrunkFieldsSendsTheUpdateArm(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPOutboundTrunkInfo()->setSipTrunkId('ST_outbound'),
        ));

        $this->client->updateSipOutboundTrunkFields(
            'ST_outbound',
            new SipOutboundTrunkUpdateOptions(
                address: 'sip2.carrier.example',
                transport: SIPTransport::SIP_TRANSPORT_UDP,
                destinationCountry: 'DE',
                numbers: new ListUpdate()->setRemove(['+15105550101']),
                authUsername: 'out-user-2',
                authPassword: 'out-pass-2',
                name: 'carrier-2',
                metadata: 'updated',
                fromHost: 'calls2.example.com',
            ),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPOutboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPOutboundTrunkRequest::class);
        self::assertSame('ST_outbound', $sent->getSipTrunkId());
        self::assertSame('update', $sent->getAction());
        self::assertNull($sent->getReplace());

        $update = $sent->getUpdate();
        self::assertNotNull($update);
        self::assertSame('sip2.carrier.example', $update->getAddress());
        self::assertSame(SIPTransport::SIP_TRANSPORT_UDP, $update->getTransport());
        self::assertSame('DE', $update->getDestinationCountry());
        self::assertNotNull($update->getNumbers());
        self::assertSame(['+15105550101'], iterator_to_array($update->getNumbers()->getRemove(), false));
        self::assertSame('out-user-2', $update->getAuthUsername());
        self::assertSame('out-pass-2', $update->getAuthPassword());
        self::assertSame('carrier-2', $update->getName());
        self::assertSame('updated', $update->getMetadata());
        self::assertSame('calls2.example.com', $update->getFromHost());
    }

    public function testUpdateSipOutboundTrunkFieldsOmitsUnsetOptionalScalars(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPOutboundTrunkInfo()));

        $this->client->updateSipOutboundTrunkFields(
            'ST_outbound',
            new SipOutboundTrunkUpdateOptions(address: 'only.the.address'),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPOutboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPOutboundTrunkRequest::class);
        self::assertSame('ST_outbound', $sent->getSipTrunkId());
        self::assertSame('update', $sent->getAction());

        $update = $sent->getUpdate();
        self::assertNotNull($update);
        self::assertSame('only.the.address', $update->getAddress());
        self::assertFalse($update->hasTransport());
        self::assertFalse($update->hasName());
        self::assertFalse($update->hasMetadata());
        self::assertFalse($update->hasFromHost());
        self::assertNull($update->getNumbers());
    }

    public function testGetSipInboundTrunkUnwrapsTheResponse(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new GetSIPInboundTrunkResponse()->setTrunk(
                new SIPInboundTrunkInfo()->setSipTrunkId('ST_inbound')->setName('main'),
            ),
        ));

        $trunk = $this->client->getSipInboundTrunk('ST_inbound');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'GetSIPInboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(GetSIPInboundTrunkRequest::class);
        self::assertSame('ST_inbound', $sent->getSipTrunkId());

        self::assertInstanceOf(SIPInboundTrunkInfo::class, $trunk);
        self::assertSame('main', $trunk->getName());
    }

    public function testGetSipInboundTrunkReturnsNullWhenTheTrunkIsAbsent(): void
    {
        $this->http->pushResponse($this->protoResponse(new GetSIPInboundTrunkResponse()));

        self::assertNull($this->client->getSipInboundTrunk('ST_missing'));

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'GetSIPInboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);
        self::assertSame(
            'ST_missing',
            $this->decodeRequest(GetSIPInboundTrunkRequest::class)->getSipTrunkId(),
        );
    }

    public function testGetSipOutboundTrunkUnwrapsTheResponse(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new GetSIPOutboundTrunkResponse()->setTrunk(
                new SIPOutboundTrunkInfo()
                    ->setSipTrunkId('ST_outbound')
                    ->setAddress('sip.carrier.example'),
            ),
        ));

        $trunk = $this->client->getSipOutboundTrunk('ST_outbound');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'GetSIPOutboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(GetSIPOutboundTrunkRequest::class);
        self::assertSame('ST_outbound', $sent->getSipTrunkId());

        self::assertInstanceOf(SIPOutboundTrunkInfo::class, $trunk);
        self::assertSame('sip.carrier.example', $trunk->getAddress());
    }

    public function testGetSipOutboundTrunkReturnsNullWhenTheTrunkIsAbsent(): void
    {
        $this->http->pushResponse($this->protoResponse(new GetSIPOutboundTrunkResponse()));

        self::assertNull($this->client->getSipOutboundTrunk('ST_missing'));

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'GetSIPOutboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);
        self::assertSame(
            'ST_missing',
            $this->decodeRequest(GetSIPOutboundTrunkRequest::class)->getSipTrunkId(),
        );
    }

    public function testListSipInboundTrunkUnwrapsToAnArray(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new ListSIPInboundTrunkResponse()->setItems([
                new SIPInboundTrunkInfo()->setSipTrunkId('ST_a'),
                new SIPInboundTrunkInfo()->setSipTrunkId('ST_b'),
            ]),
        ));

        $trunks = $this->client->listSipInboundTrunk(
            new ListSipTrunkOptions(
                page: new Pagination()->setAfterId('ST_0')->setLimit(50),
                trunkIds: ['ST_a', 'ST_b'],
                numbers: ['+15105550100'],
            ),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'ListSIPInboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(ListSIPInboundTrunkRequest::class);
        self::assertSame(['ST_a', 'ST_b'], iterator_to_array($sent->getTrunkIds(), false));
        self::assertSame(['+15105550100'], iterator_to_array($sent->getNumbers(), false));
        self::assertSame('ST_0', $sent->getPage()?->getAfterId());
        self::assertSame(50, $sent->getPage()?->getLimit());

        // The list RPC unwraps: an array of messages, never the response wrapper.
        self::assertCount(2, $trunks);
        self::assertSame('ST_a', $trunks[0]->getSipTrunkId());
        self::assertSame('ST_b', $trunks[1]->getSipTrunkId());
    }

    public function testListSipInboundTrunkWithNoFiltersSendsAnEmptyRequest(): void
    {
        $this->http->pushResponse($this->protoResponse(new ListSIPInboundTrunkResponse()));

        self::assertSame([], $this->client->listSipInboundTrunk());

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'ListSIPInboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        // No filters set: an all-defaults proto message serialises to zero bytes.
        self::assertSame('', $this->http->lastBody());

        $sent = $this->decodeRequest(ListSIPInboundTrunkRequest::class);
        self::assertNull($sent->getPage());
        self::assertCount(0, $sent->getTrunkIds());
        self::assertCount(0, $sent->getNumbers());
    }

    public function testListSipOutboundTrunkUnwrapsToAnArray(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new ListSIPOutboundTrunkResponse()->setItems([
                new SIPOutboundTrunkInfo()->setSipTrunkId('ST_c'),
            ]),
        ));

        $trunks = $this->client->listSipOutboundTrunk(
            new ListSipTrunkOptions(trunkIds: ['ST_c'], numbers: ['+15105550101']),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'ListSIPOutboundTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(ListSIPOutboundTrunkRequest::class);
        self::assertSame(['ST_c'], iterator_to_array($sent->getTrunkIds(), false));
        self::assertSame(['+15105550101'], iterator_to_array($sent->getNumbers(), false));
        self::assertNull($sent->getPage());

        self::assertCount(1, $trunks);
        self::assertSame('ST_c', $trunks[0]->getSipTrunkId());
    }

    public function testListSipTrunkUnwrapsToAnArray(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new ListSIPTrunkResponse()->setItems([
                new SIPTrunkInfo()->setSipTrunkId('ST_legacy'),
            ]),
        ));

        $trunks = $this->client->listSipTrunk();

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'ListSIPTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        // Node sends an empty ListSIPTrunkRequest; an empty proto message is zero bytes.
        self::assertSame('', $this->http->lastBody());
        self::assertInstanceOf(
            ListSIPTrunkRequest::class,
            $this->decodeRequest(ListSIPTrunkRequest::class),
        );

        self::assertCount(1, $trunks);
        self::assertSame('ST_legacy', $trunks[0]->getSipTrunkId());
    }

    public function testDeleteSipTrunk(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPTrunkInfo()->setSipTrunkId('ST_inbound'),
        ));

        $deleted = $this->client->deleteSipTrunk('ST_inbound');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'DeleteSIPTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(DeleteSIPTrunkRequest::class);
        self::assertSame('ST_inbound', $sent->getSipTrunkId());

        // DeleteSIPTrunk returns the legacy SIPTrunkInfo shape for both trunk kinds.
        self::assertSame('ST_inbound', $deleted->getSipTrunkId());
    }

    public function testCreateSipDispatchRuleDirect(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPDispatchRuleInfo()->setSipDispatchRuleId('SDR_direct'),
        ));

        $rule = new SIPDispatchRule()->setDispatchRuleDirect(
            new SIPDispatchRuleDirect()->setRoomName('support')->setPin('1234'),
        );

        $info = $this->client->createSipDispatchRule(
            $rule,
            new CreateSipDispatchRuleOptions(
                name: 'support-line',
                metadata: 'rule-metadata',
                trunkIds: ['ST_inbound'],
                hidePhoneNumber: true,
                inboundNumbers: ['+15105550100'],
                attributes: ['tier' => 'gold'],
                roomPreset: 'preset-a',
                roomConfig: new RoomConfiguration()->setName('support'),
            ),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPDispatchRule');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPDispatchRuleRequest::class);
        self::assertSame('dispatch_rule_direct', $sent->getRule()?->getRule());
        $directRule = $sent->getRule()?->getDispatchRuleDirect();
        self::assertInstanceOf(SIPDispatchRuleDirect::class, $directRule);
        self::assertSame('support', $directRule->getRoomName());
        self::assertSame('1234', $directRule->getPin());
        self::assertSame(['ST_inbound'], iterator_to_array($sent->getTrunkIds(), false));
        self::assertTrue($sent->getHidePhoneNumber());
        self::assertSame(['+15105550100'], iterator_to_array($sent->getInboundNumbers(), false));
        self::assertSame('support-line', $sent->getName());
        self::assertSame('rule-metadata', $sent->getMetadata());
        self::assertSame(['tier' => 'gold'], iterator_to_array($sent->getAttributes()));
        self::assertSame('preset-a', $sent->getRoomPreset());
        self::assertSame('support', $sent->getRoomConfig()?->getName());

        self::assertSame('SDR_direct', $info->getSipDispatchRuleId());
    }

    public function testCreateSipDispatchRuleIndividualWithoutOptions(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPDispatchRuleInfo()));

        $rule = new SIPDispatchRule()->setDispatchRuleIndividual(
            new SIPDispatchRuleIndividual()->setRoomPrefix('call-'),
        );

        $this->client->createSipDispatchRule($rule);

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPDispatchRule');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPDispatchRuleRequest::class);
        self::assertSame('dispatch_rule_individual', $sent->getRule()?->getRule());
        self::assertSame('call-', $sent->getRule()?->getDispatchRuleIndividual()?->getRoomPrefix());
        self::assertSame('', $sent->getName());
        self::assertCount(0, $sent->getTrunkIds());
    }

    public function testUpdateSipDispatchRuleSendsTheReplaceArm(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPDispatchRuleInfo()->setSipDispatchRuleId('SDR_direct')->setName('renamed'),
        ));

        $replacement = new SIPDispatchRuleInfo()
            ->setName('renamed')
            ->setTrunkIds(['ST_inbound'])
            ->setRule(
                new SIPDispatchRule()->setDispatchRuleDirect(
                    new SIPDispatchRuleDirect()->setRoomName('support'),
                ),
            );

        $info = $this->client->updateSipDispatchRule('SDR_direct', $replacement);

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPDispatchRule');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPDispatchRuleRequest::class);
        self::assertSame('SDR_direct', $sent->getSipDispatchRuleId());
        self::assertSame('replace', $sent->getAction());
        self::assertNull($sent->getUpdate());

        $sentRule = $sent->getReplace();
        self::assertInstanceOf(SIPDispatchRuleInfo::class, $sentRule);
        self::assertSame('renamed', $sentRule->getName());
        self::assertSame(['ST_inbound'], iterator_to_array($sentRule->getTrunkIds(), false));

        self::assertSame('renamed', $info->getName());
    }

    public function testUpdateSipDispatchRuleFieldsSendsTheUpdateArm(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPDispatchRuleInfo()->setSipDispatchRuleId('SDR_direct'),
        ));

        $this->client->updateSipDispatchRuleFields(
            'SDR_direct',
            new SipDispatchRuleUpdateOptions(
                trunkIds: new ListUpdate()->setAdd(['ST_extra']),
                rule: new SIPDispatchRule()->setDispatchRuleIndividual(
                    new SIPDispatchRuleIndividual()->setRoomPrefix('call-'),
                ),
                name: 'renamed',
                metadata: 'updated',
                attributes: ['tier' => 'silver'],
            ),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPDispatchRule');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPDispatchRuleRequest::class);
        self::assertSame('SDR_direct', $sent->getSipDispatchRuleId());
        self::assertSame('update', $sent->getAction());
        self::assertNull($sent->getReplace());

        $update = $sent->getUpdate();
        self::assertNotNull($update);
        self::assertNotNull($update->getTrunkIds());
        self::assertSame(['ST_extra'], iterator_to_array($update->getTrunkIds()->getAdd(), false));
        self::assertSame('dispatch_rule_individual', $update->getRule()?->getRule());
        self::assertSame('renamed', $update->getName());
        self::assertSame('updated', $update->getMetadata());
        self::assertSame(['tier' => 'silver'], iterator_to_array($update->getAttributes()));
    }

    public function testUpdateSipDispatchRuleFieldsOmitsUnsetOptionalScalars(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPDispatchRuleInfo()));

        $this->client->updateSipDispatchRuleFields(
            'SDR_direct',
            new SipDispatchRuleUpdateOptions(name: 'only-the-name'),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'UpdateSIPDispatchRule');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(UpdateSIPDispatchRuleRequest::class);
        self::assertSame('SDR_direct', $sent->getSipDispatchRuleId());
        self::assertSame('update', $sent->getAction());

        $update = $sent->getUpdate();
        self::assertNotNull($update);
        self::assertSame('only-the-name', $update->getName());
        self::assertFalse($update->hasMetadata());
        self::assertNull($update->getTrunkIds());
        self::assertNull($update->getRule());
        self::assertCount(0, $update->getAttributes());
    }

    public function testListSipDispatchRuleUnwrapsToAnArray(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new ListSIPDispatchRuleResponse()->setItems([
                new SIPDispatchRuleInfo()->setSipDispatchRuleId('SDR_a'),
                new SIPDispatchRuleInfo()->setSipDispatchRuleId('SDR_b'),
            ]),
        ));

        $rules = $this->client->listSipDispatchRule(
            new ListSipDispatchRuleOptions(
                page: new Pagination()->setLimit(10),
                dispatchRuleIds: ['SDR_a', 'SDR_b'],
                trunkIds: ['ST_inbound'],
            ),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'ListSIPDispatchRule');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(ListSIPDispatchRuleRequest::class);
        self::assertSame(['SDR_a', 'SDR_b'], iterator_to_array($sent->getDispatchRuleIds(), false));
        self::assertSame(['ST_inbound'], iterator_to_array($sent->getTrunkIds(), false));
        self::assertSame(10, $sent->getPage()?->getLimit());

        self::assertCount(2, $rules);
        self::assertSame('SDR_a', $rules[0]->getSipDispatchRuleId());
        self::assertSame('SDR_b', $rules[1]->getSipDispatchRuleId());
    }

    public function testListSipDispatchRuleWithNoFiltersSendsAnEmptyRequest(): void
    {
        $this->http->pushResponse($this->protoResponse(new ListSIPDispatchRuleResponse()));

        self::assertSame([], $this->client->listSipDispatchRule());

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'ListSIPDispatchRule');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        self::assertSame('', $this->http->lastBody());

        $sent = $this->decodeRequest(ListSIPDispatchRuleRequest::class);
        self::assertNull($sent->getPage());
        self::assertCount(0, $sent->getDispatchRuleIds());
        self::assertCount(0, $sent->getTrunkIds());
    }

    public function testDeleteSipDispatchRule(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPDispatchRuleInfo()->setSipDispatchRuleId('SDR_direct'),
        ));

        $deleted = $this->client->deleteSipDispatchRule('SDR_direct');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'DeleteSIPDispatchRule');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(DeleteSIPDispatchRuleRequest::class);
        self::assertSame('SDR_direct', $sent->getSipDispatchRuleId());

        self::assertSame('SDR_direct', $deleted->getSipDispatchRuleId());
    }

    public function testDialRequestTimeoutDefaultsToThirtySecondsPlusMargin(): void
    {
        self::assertSame(30, SipClient::DEFAULT_RINGING_TIMEOUT_SECONDS);
        self::assertSame(2, SipClient::RINGING_TIMEOUT_MARGIN_SECONDS);

        // Neither value given: 30s ring window + 2s margin.
        self::assertSame(32, SipClient::dialRequestTimeout(null, null));
    }

    public function testDialRequestTimeoutTracksTheRingingTimeout(): void
    {
        self::assertSame(62, SipClient::dialRequestTimeout(null, 60));
        self::assertSame(7, SipClient::dialRequestTimeout(null, 5));
    }

    public function testDialRequestTimeoutHonoursALongerUserTimeout(): void
    {
        self::assertSame(120, SipClient::dialRequestTimeout(120, 60));
    }

    public function testDialRequestTimeoutRaisesATooShortUserTimeout(): void
    {
        // A 5s timeout against a 60s ring window would abort mid-ring: raise it to the floor.
        self::assertSame(62, SipClient::dialRequestTimeout(5, 60));
        self::assertSame(32, SipClient::dialRequestTimeout(10, null));
    }

    public function testCreateSipParticipantUsesTheSipCallGrantNotAdmin(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new SIPParticipantInfo()->setParticipantId('PA_1'),
        ));

        $this->client->createSipParticipant('ST_outbound', '+15105550123', 'my-room');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPParticipant');

        // VERIFIED against node-sdks SipClient.ts: createSipParticipant calls
        // this.authHeader({}, { call: true }). It is 'call', NOT 'admin' - the opposite of
        // every trunk and dispatch-rule method - and the video grant is empty.
        $claims = $this->claims($request);
        self::assertEquals(['call' => true], $claims['sip']);
        self::assertArrayNotHasKey('admin', (array) $claims['sip']);
        self::assertEquals([], $claims['video'] ?? []);
        self::assertSame(self::API_KEY, $claims['iss']);

        $sent = $this->decodeRequest(CreateSIPParticipantRequest::class);
        self::assertSame('ST_outbound', $sent->getSipTrunkId());
        self::assertSame('+15105550123', $sent->getSipCallTo());
        self::assertSame('my-room', $sent->getRoomName());
    }

    public function testCreateSipParticipantRemapsOptionNames(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));

        $this->client->createSipParticipant(
            'ST_outbound',
            '+15105550123',
            'my-room',
            new CreateSipParticipantOptions(
                fromNumber: '+15105550100',
                participantIdentity: 'caller-7',
                participantName: 'Caller Seven',
                displayName: 'LiveKit',
                participantMetadata: 'meta',
                participantAttributes: ['tier' => 'gold'],
                toUserOverride: '5550123',
                dtmf: '1w2',
                playDialtone: true,
                headers: ['X-Lk' => '1'],
                includeHeaders: SIPHeaderOptions::SIP_X_HEADERS,
                hidePhoneNumber: true,
                ringingTimeout: 45,
                maxCallDuration: 900,
                krispEnabled: true,
            ),
            new SIPOutboundConfig()->setHostname('sip.carrier.example'),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPParticipant');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPParticipantRequest::class);

        // The Node option `fromNumber` is the proto field sip_number,
        self::assertSame('+15105550100', $sent->getSipNumber());
        // and the positional $number argument is sip_call_to.
        self::assertSame('+15105550123', $sent->getSipCallTo());

        self::assertSame('ST_outbound', $sent->getSipTrunkId());
        self::assertSame('my-room', $sent->getRoomName());
        self::assertSame('caller-7', $sent->getParticipantIdentity());
        self::assertSame('Caller Seven', $sent->getParticipantName());
        self::assertSame('LiveKit', $sent->getDisplayName());
        self::assertSame('meta', $sent->getParticipantMetadata());
        self::assertSame(['tier' => 'gold'], iterator_to_array($sent->getParticipantAttributes()));
        self::assertSame('5550123', $sent->getToUserOverride());
        self::assertSame('1w2', $sent->getDtmf());
        self::assertTrue($sent->getPlayDialtone());
        self::assertSame(['X-Lk' => '1'], iterator_to_array($sent->getHeaders()));
        self::assertSame(SIPHeaderOptions::SIP_X_HEADERS, $sent->getIncludeHeaders());
        self::assertTrue($sent->getHidePhoneNumber());
        self::assertSame(45, (int) $sent->getRingingTimeout()?->getSeconds());
        self::assertSame(900, (int) $sent->getMaxCallDuration()?->getSeconds());
        self::assertTrue($sent->getKrispEnabled());
        self::assertSame('sip.carrier.example', $sent->getTrunk()?->getHostname());
    }

    public function testCreateSipParticipantDefaultsIdentityToSipParticipant(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));

        $this->client->createSipParticipant('ST_outbound', '+15105550123', 'my-room');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPParticipant');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPParticipantRequest::class);
        self::assertSame('sip-participant', $sent->getParticipantIdentity());
        self::assertSame('+15105550123', $sent->getSipCallTo());
    }

    public function testCreateSipParticipantFallsBackFromPlayDialtoneToPlayRingtone(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));

        // playDialtone unset, deprecated playRingtone set: the value lands on play_dialtone.
        $this->client->createSipParticipant(
            'ST_outbound',
            '+15105550123',
            'my-room',
            new CreateSipParticipantOptions(playRingtone: true),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPParticipant');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPParticipantRequest::class);
        self::assertTrue($sent->getPlayDialtone());
        // play_ringtone itself is never put on the wire: the deprecated option is folded in.
        self::assertFalse($sent->getPlayRingtone());

        // When both are given, playDialtone wins.
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));
        $this->client->createSipParticipant(
            'ST_outbound',
            '+15105550123',
            'my-room',
            new CreateSipParticipantOptions(playDialtone: false, playRingtone: true),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPParticipant');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPParticipantRequest::class);
        self::assertFalse($sent->getPlayDialtone());
        self::assertFalse($sent->getPlayRingtone());
        self::assertSame(2, $this->http->requestCount());
    }

    /** @return iterable<string, array{?int, ?bool, int, bool}> */
    public static function dialtones(): iterable
    {
        $none = SIPDialtone::SIP_DIALTONE_DISABLED;
        $etsi = SIPDialtone::SIP_DIALTONE_ETSI;
        $us = SIPDialtone::SIP_DIALTONE_US;

        // $dialtone, $playDialtone => what LiveKit plays, and whether one too old to know
        // the first plays its only tone.
        yield 'neither' => [null, null, $none, false];
        yield 'a tone' => [$us, null, $us, false];
        yield 'a tone, and one for an older LiveKit' => [$us, true, $us, true];
        yield 'a tone, against the older option' => [$us, false, $us, false];
        yield 'no tone, against the older option' => [$none, true, $none, false];
        yield 'the older option alone' => [null, true, $etsi, true];
        yield 'the older option off' => [null, false, $none, false];
    }

    #[DataProvider('dialtones')]
    public function testDialtoneWinsOverPlayDialtone(?int $dialtone, ?bool $playDialtone, int $played, bool $playedByAnOlderLiveKit): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));
        $this->client->createSipParticipant('ST_outbound', '+15105550123', 'my-room', new CreateSipParticipantOptions(
            playDialtone: $playDialtone,
            dialtone: $dialtone,
        ));
        $create = $this->decodeRequest(CreateSIPParticipantRequest::class);

        $this->http->pushResponse($this->protoResponse(new TransferSIPParticipantResponse()));
        $this->client->transferSipParticipant('my-room', 'caller-7', 'tel:+15105550199', new TransferSipParticipantOptions(
            playDialtone: $playDialtone,
            dialtone: $dialtone,
        ));
        $transfer = $this->decodeRequest(TransferSIPParticipantRequest::class);

        foreach ([$create, $transfer] as $sent) {
            // How LiveKit reads the pair: UpgradeSIPDialtone() in livekit/protocol. A 0 is
            // both "no tone" and "not set", and play_dialtone decides which.
            $read = $sent->getDialtone() === SIPDialtone::SIP_DIALTONE_DISABLED && $sent->getPlayDialtone()
                ? SIPDialtone::SIP_DIALTONE_ETSI
                : $sent->getDialtone();

            self::assertSame($played, $read, $sent::class);
            self::assertSame($playedByAnOlderLiveKit, $sent->getPlayDialtone(), $sent::class);
        }
    }

    public function testCreateSipParticipantPinsTheRingingWindowWhenWaitingForAnAnswer(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));

        $this->client->createSipParticipant(
            'ST_outbound',
            '+15105550123',
            'my-room',
            new CreateSipParticipantOptions(waitUntilAnswered: true),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPParticipant');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPParticipantRequest::class);
        self::assertTrue($sent->getWaitUntilAnswered());
        // The ring window is pinned to the SDK default rather than left to the server,
        // because the request timeout is derived from it.
        self::assertSame(30, (int) $sent->getRingingTimeout()?->getSeconds());

        // Step 5's per-request override, visible on the wire: 30s ring + 2s margin. Without
        // it the server would abort the call mid-ring at the ClientOptions deadline.
        self::assertSame(
            '32000',
            $this->http->lastRequest()->getHeaderLine('X-Twirp-Timeout-Ms'),
        );
    }

    /** A caller who lets it ring for a minute must not be cut off after the default half. */
    public function testCreateSipParticipantOutlastsTheRingingWindowTheCallerAskedFor(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));

        $this->client->createSipParticipant(
            'ST_outbound',
            '+15105550123',
            'my-room',
            new CreateSipParticipantOptions(ringingTimeout: 60, waitUntilAnswered: true),
        );

        self::assertSame(60, (int) $this->decodeRequest(CreateSIPParticipantRequest::class)->getRingingTimeout()?->getSeconds());
        self::assertSame('62000', $this->http->lastRequest()->getHeaderLine('X-Twirp-Timeout-Ms'));
    }

    /** LiveKit reads such a window as not set, so the request has to outlast the default one. */
    #[TestWith([0])]
    #[TestWith([-5])]
    public function testCreateSipParticipantTakesARingingWindowOfZeroOrLessAsNotSet(int $ringingTimeout): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));

        $this->client->createSipParticipant(
            'ST_outbound',
            '+15105550123',
            'my-room',
            new CreateSipParticipantOptions(ringingTimeout: $ringingTimeout, waitUntilAnswered: true),
        );

        self::assertSame(30, (int) $this->decodeRequest(CreateSIPParticipantRequest::class)->getRingingTimeout()?->getSeconds());
        self::assertSame('32000', $this->http->lastRequest()->getHeaderLine('X-Twirp-Timeout-Ms'));
    }

    public function testCreateSipParticipantLeavesTheRingingWindowUnsetWhenNotWaiting(): void
    {
        $this->http->pushResponse($this->protoResponse(new SIPParticipantInfo()));

        $this->client->createSipParticipant('ST_outbound', '+15105550123', 'my-room');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPParticipant');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(CreateSIPParticipantRequest::class);
        self::assertFalse($sent->getWaitUntilAnswered());
        self::assertNull($sent->getRingingTimeout());

        // No override is passed, so the deadline is whatever ClientOptions holds - not the
        // dialing floor. Only the absence of '32000' is this test's business.
        self::assertNotSame(
            '32000',
            $this->http->lastRequest()->getHeaderLine('X-Twirp-Timeout-Ms'),
        );
    }

    public function testTransferSipParticipantNeedsBothRoomAdminAndSipCall(): void
    {
        $this->http->pushResponse($this->protoResponse(new TransferSIPParticipantResponse()));

        $this->client->transferSipParticipant('my-room', 'caller-7', 'tel:+15105550199');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'TransferSIPParticipant');

        // VERIFIED against node-sdks SipClient.ts: transferSipParticipant calls
        // this.authHeader({ roomAdmin: true, room: roomName }, { call: true }). It is the
        // only SIP method that needs a video grant at all, and the room must be named in
        // the grant because roomAdmin is room-scoped server-side.
        $claims = $this->claims($request);
        self::assertEquals(['roomAdmin' => true, 'room' => 'my-room'], $claims['video']);
        self::assertEquals(['call' => true], $claims['sip']);
        self::assertArrayNotHasKey('admin', (array) $claims['sip']);
        self::assertSame(self::API_KEY, $claims['iss']);

        $sent = $this->decodeRequest(TransferSIPParticipantRequest::class);
        self::assertSame('my-room', $sent->getRoomName());
        self::assertSame('caller-7', $sent->getParticipantIdentity());
        self::assertSame('tel:+15105550199', $sent->getTransferTo());
    }

    public function testTransferSipParticipantMapsItsOptions(): void
    {
        $this->http->pushResponse($this->protoResponse(
            new TransferSIPParticipantResponse()
                ->setTransferId('TR_1')
                ->setStatus(SIPTransferStatus::STS_TRANSFER_SUCCESSFUL),
        ));

        $response = $this->client->transferSipParticipant(
            'my-room',
            'caller-7',
            'tel:+15105550199',
            new TransferSipParticipantOptions(
                playDialtone: true,
                headers: ['X-Ref' => 'abc'],
                ringingTimeout: 45,
            ),
        );

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'TransferSIPParticipant');
        $this->assertVideoGrant(['roomAdmin' => true, 'room' => 'my-room'], $request);
        $this->assertSipGrant(['call' => true], $request);

        $sent = $this->decodeRequest(TransferSIPParticipantRequest::class);
        self::assertSame('my-room', $sent->getRoomName());
        self::assertSame('caller-7', $sent->getParticipantIdentity());
        self::assertSame('tel:+15105550199', $sent->getTransferTo());
        self::assertTrue($sent->getPlayDialtone());
        self::assertSame(['X-Ref' => 'abc'], iterator_to_array($sent->getHeaders()));
        self::assertSame(45, (int) $sent->getRingingTimeout()?->getSeconds());

        // A caller-set ring window moves the derived deadline with it: 45s + 2s margin.
        self::assertSame(
            '47000',
            $this->http->lastRequest()->getHeaderLine('X-Twirp-Timeout-Ms'),
        );

        self::assertSame('TR_1', $response->getTransferId());
        self::assertSame(SIPTransferStatus::STS_TRANSFER_SUCCESSFUL, $response->getStatus());
    }

    public function testTransferSipParticipantAlwaysPinsTheRingingWindow(): void
    {
        $this->http->pushResponse($this->protoResponse(new TransferSIPParticipantResponse()));

        $this->client->transferSipParticipant('my-room', 'caller-7', 'tel:+15105550199');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'TransferSIPParticipant');
        $this->assertVideoGrant(['roomAdmin' => true, 'room' => 'my-room'], $request);
        $this->assertSipGrant(['call' => true], $request);

        $sent = $this->decodeRequest(TransferSIPParticipantRequest::class);
        // Unlike createSipParticipant, a transfer always waits for an answer, so the ring
        // window is pinned even when the caller passed no options at all.
        self::assertSame(30, (int) $sent->getRingingTimeout()?->getSeconds());
        self::assertFalse($sent->getPlayDialtone());
        self::assertCount(0, $sent->getHeaders());

        // And the derived deadline rides along on every transfer, options or not.
        self::assertSame(
            '32000',
            $this->http->lastRequest()->getHeaderLine('X-Twirp-Timeout-Ms'),
        );
    }

    /** A transfer goes on without the request, so one cut short reports a failure that may not be one. */
    #[TestWith([0])]
    #[TestWith([-5])]
    public function testTransferSipParticipantTakesARingingWindowOfZeroOrLessAsNotSet(int $ringingTimeout): void
    {
        $this->http->pushResponse($this->protoResponse(new TransferSIPParticipantResponse()));

        $this->client->transferSipParticipant(
            'my-room',
            'caller-7',
            'tel:+15105550199',
            new TransferSipParticipantOptions(ringingTimeout: $ringingTimeout),
        );

        self::assertSame(30, (int) $this->decodeRequest(TransferSIPParticipantRequest::class)->getRingingTimeout()?->getSeconds());
        self::assertSame('32000', $this->http->lastRequest()->getHeaderLine('X-Twirp-Timeout-Ms'));
    }

    public function testCreateSipParticipantRaisesSipCallErrorWhenTheMetaCarriesASipStatus(): void
    {
        // A real LiveKit failure body: the Twirp envelope is JSON even in binary mode, and
        // the SIP status rides along in meta.
        $this->http->pushResponse($this->errorResponse(
            500,
            'internal',
            'sip: call failed',
            [
                'sip_status_code' => '486',
                'sip_status' => 'Busy Here',
            ],
        ));

        try {
            $this->client->createSipParticipant('ST_outbound', '+15105550123', 'my-room');
            self::fail('expected SipCallError');
        } catch (SipCallError $e) {
            self::assertSame(486, $e->getSipStatusCode());
            self::assertSame('Busy Here', $e->getSipStatus());
            self::assertSame('internal', $e->getTwirpCode());
            self::assertSame(500, $e->getHttpStatus());
        }

        // The failure does not change the request: same envelope, same grant, same body.
        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'CreateSIPParticipant');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);
        self::assertSame(
            '+15105550123',
            $this->decodeRequest(CreateSIPParticipantRequest::class)->getSipCallTo(),
        );
    }

    public function testTransferSipParticipantRaisesSipCallErrorWhenTheMetaCarriesASipStatus(): void
    {
        $this->http->pushResponse($this->errorResponse(
            500,
            'internal',
            'sip: transfer failed',
            [
                'sip_status_code' => '603',
                'sip_status' => 'Decline',
            ],
        ));

        try {
            $this->client->transferSipParticipant('my-room', 'caller-7', 'tel:+15105550199');
            self::fail('expected SipCallError');
        } catch (SipCallError $e) {
            self::assertSame(603, $e->getSipStatusCode());
            self::assertSame('Decline', $e->getSipStatus());
            self::assertSame('internal', $e->getTwirpCode());
            self::assertSame(500, $e->getHttpStatus());
        }

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'TransferSIPParticipant');
        $this->assertVideoGrant(['roomAdmin' => true, 'room' => 'my-room'], $request);
        $this->assertSipGrant(['call' => true], $request);
        self::assertSame(
            'tel:+15105550199',
            $this->decodeRequest(TransferSIPParticipantRequest::class)->getTransferTo(),
        );
    }

    public function testStartSipSensitiveInput(): void
    {
        $this->http->pushResponse($this->protoResponse(new SensitiveInputInfo()->setSensitiveInputId('SI_1')));

        $input = $this->client->startSipSensitiveInput('SCL_1');

        self::assertSame('SI_1', $input->getSensitiveInputId());

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'StartSIPSensitiveInput');
        // sip.call, as livekit_sip.proto says of all three, and no sip.admin beside it.
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);
        self::assertSame('SCL_1', $this->decodeRequest(StartSIPSensitiveInputRequest::class)->getSipCallId());
    }

    public function testStopSipSensitiveInput(): void
    {
        $this->http->pushResponse($this->protoResponse(new StopSensitiveInputResponse()));

        $this->client->stopSipSensitiveInput('SCL_1', 'SI_1');

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'StopSIPSensitiveInput');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);

        $sent = $this->decodeRequest(StopSIPSensitiveInputRequest::class);
        self::assertSame('SCL_1', $sent->getSipCallId());
        self::assertSame('SI_1', $sent->getSensitiveInputId());
    }

    public function testListSipSensitiveInputsUnwrapsToAnArray(): void
    {
        $this->http->pushResponse($this->protoResponse(new ListSensitiveInputsResponse()->setSensitiveInputs([
            new SensitiveInputInfo()->setSensitiveInputId('SI_1'),
            new SensitiveInputInfo()->setSensitiveInputId('SI_2'),
        ])));

        $inputs = $this->client->listSipSensitiveInputs('SCL_1');

        self::assertSame(['SI_1', 'SI_2'], array_map(
            static fn (SensitiveInputInfo $input): string => $input->getSensitiveInputId(),
            $inputs
        ));

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'ListSIPSensitiveInputs');
        $this->assertSipGrant(['call' => true], $request);
        $this->assertVideoGrant([], $request);
        self::assertSame('SCL_1', $this->decodeRequest(ListSIPSensitiveInputsRequest::class)->getSipCallId());
    }

    /** The key and the spelling are SensitiveInputError.TwirpErrorMeta()'s in livekit/protocol. */
    public function testARefusedSensitiveInputSaysWhyInTheMetadata(): void
    {
        $this->http->pushResponse($this->errorResponse(
            412,
            'failed_precondition',
            'sensitive input failed: SIE_CALL_NOT_ANSWERED',
            ['sensitive_input_reason' => 'SIE_CALL_NOT_ANSWERED'],
        ));

        try {
            $this->client->startSipSensitiveInput('SCL_1');
            self::fail('expected TwirpException');
        } catch (TwirpException $e) {
            self::assertNotInstanceOf(SipCallError::class, $e);
            self::assertSame(
                SensitiveInputErrorReason::SIE_CALL_NOT_ANSWERED,
                SensitiveInputErrorReason::value($e->getMeta()['sensitive_input_reason'] ?? 'missing')
            );
        }
    }

    /** @return iterable<string, array{\Closure(SipClient): mixed, \Closure(MockHttpClient): mixed, int}> */
    public static function sensitiveInputCallsThatFail(): iterable
    {
        $start = static fn (SipClient $sip): mixed => $sip->startSipSensitiveInput('SCL_1');
        $stop = static fn (SipClient $sip): mixed => $sip->stopSipSensitiveInput('SCL_1', 'SI_1');
        $list = static fn (SipClient $sip): mixed => $sip->listSipSensitiveInputs('SCL_1');

        yield 'a start that timed out may have worked' => [$start, self::timeout(), 1];
        yield 'so may a start LiveKit reports as failed' => [$start, self::unavailable(), 1];

        // Stopping one twice is stopping it once, and a stop that got lost leaves the
        // caller silenced.
        yield 'a stop that timed out is sent again' => [$stop, self::timeout(), 2];
        yield 'so is a stop LiveKit reports as failed' => [$stop, self::unavailable(), 2];

        yield 'a list that timed out is sent again' => [$list, self::timeout(), 2];
    }

    /**
     * Each start opens an input of its own, and the caller is silenced until the last one
     * is stopped. A second start would open one that nobody has the id of.
     *
     * @param \Closure(SipClient): mixed      $call
     * @param \Closure(MockHttpClient): mixed $failure
     */
    #[DataProvider('sensitiveInputCallsThatFail')]
    public function testASensitiveInputIsNotStartedTwice(\Closure $call, \Closure $failure, int $expectedAttempts): void
    {
        self::assertSame($expectedAttempts, $this->timesSent($call, $failure));
    }

    /** @return iterable<string, array{\Closure(SipClient): mixed, \Closure(MockHttpClient): mixed, int}> */
    public static function callsThatRingATelephone(): iterable
    {
        $dial = static fn (SipClient $sip): mixed => $sip->createSipParticipant('ST_outbound', '+15105550123', 'my-room');
        $transfer = static fn (SipClient $sip): mixed => $sip->transferSipParticipant('my-room', 'caller-7', 'tel:+15105550199');

        yield 'a dial that timed out may be ringing' => [$dial, self::timeout(), 1];
        yield 'a transfer that timed out may be ringing' => [$transfer, self::timeout(), 1];

        // livekit/sip answers a dial with a 5xx only while it has sent no INVITE, so that
        // an SDK with failover can go elsewhere without placing the call twice.
        yield 'a dial LiveKit could not place goes to the next region' => [$dial, self::unavailable(), 2];

        // It makes no such promise for a transfer: this one was accepted by the provider,
        // which then stopped saying how it was going.
        yield 'a transfer LiveKit lost sight of may be ringing' => [
            $transfer,
            static fn (MockHttpClient $http): mixed => $http->pushResponse(new Response(500, [], json_encode([
                'code' => 'internal',
                'msg' => 'call transfer failed: REFER subscription terminated without a final status',
                'meta' => ['sip_transfer_reason' => 'STR_SUBSCRIPTION_TERMINATED'],
            ], JSON_THROW_ON_ERROR))),
            1,
        ];
    }

    /**
     * @param \Closure(SipClient): mixed      $call
     * @param \Closure(MockHttpClient): mixed $failure
     */
    #[DataProvider('callsThatRingATelephone')]
    public function testATelephoneIsNotRungTwice(\Closure $call, \Closure $failure, int $expectedAttempts): void
    {
        self::assertSame($expectedAttempts, $this->timesSent($call, $failure));
    }

    /**
     * How often $call goes out when the first attempt meets $failure and another region
     * is there to answer the next.
     *
     * @param \Closure(SipClient): mixed      $call
     * @param \Closure(MockHttpClient): mixed $failure
     */
    private function timesSent(\Closure $call, \Closure $failure): int
    {
        RegionCache::shared()->clear();
        $failure($this->http);
        $this->http->pushResponse(new Response(200, [], '{"regions":[{"url":"https://other.livekit.cloud"}]}'));
        $this->http->pushResponse(new Response(200));

        try {
            $call($this->client);
        } catch (TwirpException) {
        }

        return count(array_filter($this->http->requests(), static fn ($r): bool => $r->getMethod() === 'POST'));
    }

    /** @return \Closure(MockHttpClient): mixed */
    private static function timeout(): \Closure
    {
        return static fn (MockHttpClient $http): mixed => $http->pushException(
            new class ('Operation timed out') extends \RuntimeException implements ClientExceptionInterface {}
        );
    }

    /** @return \Closure(MockHttpClient): mixed */
    private static function unavailable(): \Closure
    {
        return static fn (MockHttpClient $http): mixed => $http->pushResponse(
            new Response(503, [], '{"code":"unavailable","msg":"cpu exhausted"}')
        );
    }

    public function testTrunkFailuresStayPlainTwirpExceptions(): void
    {
        $this->http->pushResponse($this->errorResponse(404, 'not_found', 'trunk does not exist'));

        try {
            $this->client->deleteSipTrunk('ST_missing');
            self::fail('expected TwirpException');
        } catch (TwirpException $e) {
            self::assertNotInstanceOf(SipCallError::class, $e);
            self::assertSame('not_found', $e->getTwirpCode());
            self::assertSame(404, $e->getHttpStatus());
            self::assertSame([], $e->getMeta());
        }

        $request = $this->http->lastRequest();
        $this->assertTwirpRequest($request, 'SIP', 'DeleteSIPTrunk');
        $this->assertSipGrant(['admin' => true], $request);
        $this->assertVideoGrant([], $request);
        self::assertSame(
            'ST_missing',
            $this->decodeRequest(DeleteSIPTrunkRequest::class)->getSipTrunkId(),
        );
    }

    public function testTheClientImplementsEveryLiveRpcAndNoDeletedOne(): void
    {
        $expected = [
            // 19 live rpcs of livekit.SIP
            'listSipTrunk',
            'createSipInboundTrunk',
            'createSipOutboundTrunk',
            'updateSipInboundTrunk',
            'updateSipOutboundTrunk',
            'getSipInboundTrunk',
            'getSipOutboundTrunk',
            'listSipInboundTrunk',
            'listSipOutboundTrunk',
            'deleteSipTrunk',
            'createSipDispatchRule',
            'updateSipDispatchRule',
            'listSipDispatchRule',
            'deleteSipDispatchRule',
            'createSipParticipant',
            'transferSipParticipant',
            'startSipSensitiveInput',
            'stopSipSensitiveInput',
            'listSipSensitiveInputs',
            // 3 convenience wrappers over the 'update' arm of the update rpcs
            'updateSipDispatchRuleFields',
            'updateSipInboundTrunkFields',
            'updateSipOutboundTrunkFields',
        ];

        $actual = get_class_methods(SipClientInterface::class);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);

        // CreateSIPTrunk is commented out and marked DELETED in livekit_sip.proto at
        // protocol v1.52.0: its Twirp route is gone, so the SDK must not offer it.
        //
        // Asserted via get_class_methods() + assertNotContains() rather than
        // method_exists(SipClient::class, 'createSipTrunk'): PHPStan can prove the latter
        // always evaluates to false against a final class with no such method, which is
        // exactly the invariant this test wants to pin — but that provability is also why
        // PHPStan flags it as an impossible check (function.impossibleType). The indirect
        // form here asserts the identical fact without being statically decidable.
        self::assertNotContains('createSipTrunk', get_class_methods(SipClient::class));
    }
}
