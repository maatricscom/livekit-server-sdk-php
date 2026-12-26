<?php

declare(strict_types=1);

namespace LiveKit\Tests\Services;

use Google\Protobuf\Internal\Message;
use LiveKit\Exceptions\ConfigurationException;
use LiveKit\LiveKitAPI;
use LiveKit\Options\AcceptWhatsAppCallOptions;
use LiveKit\Options\ConnectTwilioCallOptions;
use LiveKit\Options\ConnectWhatsAppCallOptions;
use LiveKit\Options\CreateDispatchOptions;
use LiveKit\Options\CreateIngressOptions;
use LiveKit\Options\CreateRoomOptions;
use LiveKit\Options\CreateSipDispatchRuleOptions;
use LiveKit\Options\CreateSipInboundTrunkOptions;
use LiveKit\Options\CreateSipOutboundTrunkOptions;
use LiveKit\Options\CreateSipParticipantOptions;
use LiveKit\Options\DialWhatsAppCallOptions;
use LiveKit\Options\EncodedOutputs;
use LiveKit\Options\ListEgressOptions;
use LiveKit\Options\ListIngressOptions;
use LiveKit\Options\ListRoomsOptions;
use LiveKit\Options\ListSipDispatchRuleOptions;
use LiveKit\Options\ListSipTrunkOptions;
use LiveKit\Options\ParticipantEgressOptions;
use LiveKit\Options\RoomCompositeOptions;
use LiveKit\Options\SendDataOptions;
use LiveKit\Options\SipDispatchRuleUpdateOptions;
use LiveKit\Options\SipInboundTrunkUpdateOptions;
use LiveKit\Options\SipOutboundTrunkUpdateOptions;
use LiveKit\Options\TrackCompositeOptions;
use LiveKit\Options\TransferSipParticipantOptions;
use LiveKit\Options\UpdateIngressOptions;
use LiveKit\Options\UpdateParticipantOptions;
use LiveKit\Options\WebOptions;
use LiveKit\Proto\AcceptWhatsAppCallRequest;
use LiveKit\Proto\AudioMixing;
use LiveKit\Proto\AutoTrackEgress;
use LiveKit\Proto\ConnectTwilioCallRequest;
use LiveKit\Proto\ConnectTwilioCallRequest\TwilioCallDirection;
use LiveKit\Proto\ConnectWhatsAppCallRequest;
use LiveKit\Proto\CreateAgentDispatchRequest;
use LiveKit\Proto\CreateIngressRequest;
use LiveKit\Proto\CreateRoomRequest;
use LiveKit\Proto\CreateSIPDispatchRuleRequest;
use LiveKit\Proto\CreateSIPInboundTrunkRequest;
use LiveKit\Proto\CreateSIPOutboundTrunkRequest;
use LiveKit\Proto\CreateSIPParticipantRequest;
use LiveKit\Proto\DataPacket\Kind;
use LiveKit\Proto\DialWhatsAppCallRequest;
use LiveKit\Proto\EncodedFileOutput;
use LiveKit\Proto\EncodingOptions;
use LiveKit\Proto\EncodingOptionsPreset;
use LiveKit\Proto\ImageOutput;
use LiveKit\Proto\IngressAudioOptions;
use LiveKit\Proto\IngressInput;
use LiveKit\Proto\IngressVideoOptions;
use LiveKit\Proto\JobRestartPolicy;
use LiveKit\Proto\ListEgressRequest;
use LiveKit\Proto\ListIngressRequest;
use LiveKit\Proto\ListRoomsRequest;
use LiveKit\Proto\ListSIPDispatchRuleRequest;
use LiveKit\Proto\ListSIPInboundTrunkRequest;
use LiveKit\Proto\ListSIPOutboundTrunkRequest;
use LiveKit\Proto\ListUpdate;
use LiveKit\Proto\Pagination;
use LiveKit\Proto\ParticipantEgressRequest;
use LiveKit\Proto\ParticipantPermission;
use LiveKit\Proto\RoomAgentDispatch;
use LiveKit\Proto\RoomCompositeEgressRequest;
use LiveKit\Proto\RoomConfiguration;
use LiveKit\Proto\RoomEgress;
use LiveKit\Proto\SegmentedFileOutput;
use LiveKit\Proto\SendDataRequest;
use LiveKit\Proto\SessionDescription;
use LiveKit\Proto\SIPDialtone;
use LiveKit\Proto\SIPDispatchRule;
use LiveKit\Proto\SIPDispatchRuleDirect;
use LiveKit\Proto\SIPHeaderOptions;
use LiveKit\Proto\SIPMediaConfig;
use LiveKit\Proto\SIPMediaEncryption;
use LiveKit\Proto\SIPTransport;
use LiveKit\Proto\StreamOutput;
use LiveKit\Proto\TrackCompositeEgressRequest;
use LiveKit\Proto\TransferSIPParticipantRequest;
use LiveKit\Proto\UpdateIngressRequest;
use LiveKit\Proto\UpdateParticipantRequest;
use LiveKit\Proto\UpdateSIPDispatchRuleRequest;
use LiveKit\Proto\UpdateSIPInboundTrunkRequest;
use LiveKit\Proto\UpdateSIPOutboundTrunkRequest;
use LiveKit\Proto\WebEgressRequest;
use LiveKit\Proto\WebhookConfig;
use LiveKit\Services\ServiceBase;
use LiveKit\Tests\Support\TwirpTestCase;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every option of every client method, one at a time: what it puts in the request.
 *
 * An option is copied onto its field by a line of its own, and a line that is
 * missing, or that writes to the field next to it, raises nothing anywhere. The call
 * succeeds and LiveKit does something other than what it was asked to.
 *
 * So each option is set alone, and the whole request has to be the one written here, in
 * the JSON spelling of the proto: what the method sends by itself plus what the option
 * adds. The table cannot fall behind either:
 * test_the_table_covers_every_option_of_every_method() reads the options off the
 * clients.
 *
 * @phpstan-type Wire array<string, mixed>
 * @phpstan-type Call array{
 *     method: string,
 *     options: class-string,
 *     request: class-string<Message>,
 *     call: \Closure,
 *     sends: Wire,
 *     maps: array<string, array{mixed, Wire}>,
 *     always?: array<string, mixed>,
 * }
 */
final class OptionMappingTest extends TwirpTestCase
{
    /** No LiveKit enum comes near it. */
    private const int UNDEFINED = 99;

    /**
     * An HTTP request timeout rather than anything LiveKit is told. DialTimeoutTest and
     * the tests of the calls that wait on a ringing phone cover what it does.
     */
    private const string NOT_IN_THE_REQUEST = 'timeout';

    /** @return list<Call> */
    private static function calls(): array
    {
        $sdp = new SessionDescription()->setType('offer')->setSdp('v=0');
        $sdpOnWire = ['type' => 'offer', 'sdp' => 'v=0'];
        $rule = new SIPDispatchRule()->setDispatchRuleDirect(new SIPDispatchRuleDirect()->setRoomName('r'));
        $media = new SIPMediaConfig()->setEncryption(SIPMediaEncryption::SIP_MEDIA_ENCRYPT_REQUIRE);
        $mediaOnWire = ['encryption' => 'SIP_MEDIA_ENCRYPT_REQUIRE'];
        $agents = [new RoomAgentDispatch()->setAgentName('bot')];
        $webhooks = [[new WebhookConfig()->setUrl('https://hooks.example')], ['webhooks' => [['url' => 'https://hooks.example']]]];
        $preset = [EncodingOptionsPreset::PORTRAIT_H264_1080P_60, ['preset' => 'PORTRAIT_H264_1080P_60']];
        $advanced = [new EncodingOptions()->setWidth(1280), ['advanced' => ['width' => 1280]]];

        $outputs = [
            'file' => [new EncodedFileOutput()->setFilepath('f.mp4'), ['fileOutputs' => [['filepath' => 'f.mp4']]]],
            'stream' => [new StreamOutput()->setUrls(['rtmp://a']), ['streamOutputs' => [['urls' => ['rtmp://a']]]]],
            'segments' => [new SegmentedFileOutput()->setFilenamePrefix('s'), ['segmentOutputs' => [['filenamePrefix' => 's']]]],
            'images' => [new ImageOutput()->setFilenamePrefix('i'), ['imageOutputs' => [['filenamePrefix' => 'i']]]],
        ];

        $listEgress = [
            'roomName' => ['r', ['roomName' => 'r']],
            'egressId' => ['EG_1', ['egressId' => 'EG_1']],
            'active' => [true, ['active' => true]],
            'pageToken' => ['next', ['pageToken' => ['token' => 'next']]],
        ];

        $listIngress = [
            'roomName' => ['r', ['roomName' => 'r']],
            'ingressId' => ['IN_1', ['ingressId' => 'IN_1']],
            'pageToken' => ['next', ['pageToken' => ['token' => 'next']]],
        ];

        $listTrunks = [
            'page' => [new Pagination()->setLimit(10), ['page' => ['limit' => 10]]],
            'trunkIds' => [['ST_1'], ['trunkIds' => ['ST_1']]],
            'numbers' => [['+15550100'], ['numbers' => ['+15550100']]],
        ];

        return [
            // -- RoomService ---------------------------------------------------
            [
                'method' => 'room.createRoom',
                'options' => CreateRoomOptions::class,
                'request' => CreateRoomRequest::class,
                'call' => static fn (LiveKitAPI $a, CreateRoomOptions $o): mixed => $a->room->createRoom($o),
                'always' => ['name' => 'r'],
                'sends' => ['name' => 'r'],
                'maps' => [
                    'name' => ['other', ['name' => 'other']],
                    'roomPreset' => ['p', ['roomPreset' => 'p']],
                    'emptyTimeout' => [300, ['emptyTimeout' => 300]],
                    'departureTimeout' => [20, ['departureTimeout' => 20]],
                    'maxParticipants' => [5, ['maxParticipants' => 5]],
                    'nodeId' => ['n', ['nodeId' => 'n']],
                    'metadata' => ['m', ['metadata' => 'm']],
                    'tags' => [['k' => 'v'], ['tags' => ['k' => 'v']]],
                    'egress' => [
                        new RoomEgress()->setTracks(new AutoTrackEgress()->setFilepath('f')),
                        ['egress' => ['tracks' => ['filepath' => 'f']]],
                    ],
                    'minPlayoutDelay' => [100, ['minPlayoutDelay' => 100]],
                    'maxPlayoutDelay' => [200, ['maxPlayoutDelay' => 200]],
                    'syncStreams' => [true, ['syncStreams' => true]],
                    'replayEnabled' => [true, ['replayEnabled' => true]],
                    'agents' => [$agents, ['agents' => [['agentName' => 'bot']]]],
                ],
            ],
            [
                'method' => 'room.listRooms',
                'options' => ListRoomsOptions::class,
                'request' => ListRoomsRequest::class,
                'call' => static fn (LiveKitAPI $a, ListRoomsOptions $o): mixed => $a->room->listRooms($o),
                'sends' => [],
                'maps' => ['names' => [['r'], ['names' => ['r']]]],
            ],
            [
                'method' => 'room.updateParticipant',
                'options' => UpdateParticipantOptions::class,
                'request' => UpdateParticipantRequest::class,
                'call' => static fn (LiveKitAPI $a, UpdateParticipantOptions $o): mixed => $a->room->updateParticipant('r', 'i', $o),
                'sends' => ['room' => 'r', 'identity' => 'i'],
                'maps' => [
                    'metadata' => ['m', ['metadata' => 'm']],
                    'permission' => [new ParticipantPermission()->setCanPublish(true), ['permission' => ['canPublish' => true]]],
                    'name' => ['n', ['name' => 'n']],
                    'attributes' => [['k' => 'v'], ['attributes' => ['k' => 'v']]],
                ],
            ],
            [
                'method' => 'room.sendData',
                'options' => SendDataOptions::class,
                'request' => SendDataRequest::class,
                'call' => static fn (LiveKitAPI $a, SendDataOptions $o): mixed => $a->room->sendData('r', 'payload', Kind::LOSSY, $o),
                // Left out, every packet gets a random one and no two requests are alike.
                'always' => ['nonce' => 'the-first-nonce!'],
                'sends' => ['room' => 'r', 'data' => base64_encode('payload'), 'kind' => 'LOSSY', 'nonce' => base64_encode('the-first-nonce!')],
                'maps' => [
                    'destinationIdentities' => [['i'], ['destinationIdentities' => ['i']]],
                    'topic' => ['t', ['topic' => 't']],
                    'nonce' => ['the-other-nonce!', ['nonce' => base64_encode('the-other-nonce!')]],
                ],
            ],

            // -- Egress --------------------------------------------------------
            [
                'method' => 'egress.startRoomCompositeEgress',
                'options' => RoomCompositeOptions::class,
                'request' => RoomCompositeEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, RoomCompositeOptions $o): mixed => $a->egress->startRoomCompositeEgress('r', new EncodedOutputs(), $o),
                'sends' => ['roomName' => 'r'],
                'maps' => [
                    'layout' => ['grid', ['layout' => 'grid']],
                    'encodingOptions' => $preset,
                    'encodingOptions, as a message' => $advanced,
                    'audioOnly' => [true, ['audioOnly' => true]],
                    'videoOnly' => [true, ['videoOnly' => true]],
                    'customBaseUrl' => ['https://t.example', ['customBaseUrl' => 'https://t.example']],
                    'audioMixing' => [AudioMixing::DUAL_CHANNEL_AGENT, ['audioMixing' => 'DUAL_CHANNEL_AGENT']],
                    'webhooks' => $webhooks,
                ],
            ],
            [
                'method' => 'egress.startRoomCompositeEgress',
                'options' => EncodedOutputs::class,
                'request' => RoomCompositeEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, EncodedOutputs $o): mixed => $a->egress->startRoomCompositeEgress('r', $o),
                'sends' => ['roomName' => 'r'],
                'maps' => $outputs,
            ],
            [
                'method' => 'egress.startWebEgress',
                'options' => WebOptions::class,
                'request' => WebEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, WebOptions $o): mixed => $a->egress->startWebEgress('https://w.example', new EncodedOutputs(), $o),
                'sends' => ['url' => 'https://w.example'],
                'maps' => [
                    'encodingOptions' => $preset,
                    'encodingOptions, as a message' => $advanced,
                    'audioOnly' => [true, ['audioOnly' => true]],
                    'videoOnly' => [true, ['videoOnly' => true]],
                    'awaitStartSignal' => [true, ['awaitStartSignal' => true]],
                    'webhooks' => $webhooks,
                ],
            ],
            [
                'method' => 'egress.startWebEgress',
                'options' => EncodedOutputs::class,
                'request' => WebEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, EncodedOutputs $o): mixed => $a->egress->startWebEgress('https://w.example', $o),
                'sends' => ['url' => 'https://w.example'],
                'maps' => $outputs,
            ],
            [
                'method' => 'egress.startParticipantEgress',
                'options' => ParticipantEgressOptions::class,
                'request' => ParticipantEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, ParticipantEgressOptions $o): mixed => $a->egress->startParticipantEgress('r', 'i', new EncodedOutputs(), $o),
                'sends' => ['roomName' => 'r', 'identity' => 'i'],
                'maps' => [
                    'screenShare' => [true, ['screenShare' => true]],
                    'encodingOptions' => $preset,
                    'encodingOptions, as a message' => $advanced,
                    'webhooks' => $webhooks,
                ],
            ],
            [
                'method' => 'egress.startParticipantEgress',
                'options' => EncodedOutputs::class,
                'request' => ParticipantEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, EncodedOutputs $o): mixed => $a->egress->startParticipantEgress('r', 'i', $o),
                'sends' => ['roomName' => 'r', 'identity' => 'i'],
                'maps' => $outputs,
            ],
            [
                'method' => 'egress.startTrackCompositeEgress',
                'options' => TrackCompositeOptions::class,
                'request' => TrackCompositeEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, TrackCompositeOptions $o): mixed => $a->egress->startTrackCompositeEgress('r', new EncodedOutputs(), $o),
                'sends' => ['roomName' => 'r'],
                'maps' => [
                    'audioTrackId' => ['TR_a', ['audioTrackId' => 'TR_a']],
                    'videoTrackId' => ['TR_v', ['videoTrackId' => 'TR_v']],
                    'encodingOptions' => $preset,
                    'encodingOptions, as a message' => $advanced,
                    'webhooks' => $webhooks,
                ],
            ],
            [
                'method' => 'egress.startTrackCompositeEgress',
                'options' => EncodedOutputs::class,
                'request' => TrackCompositeEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, EncodedOutputs $o): mixed => $a->egress->startTrackCompositeEgress('r', $o),
                'sends' => ['roomName' => 'r'],
                'maps' => $outputs,
            ],
            [
                'method' => 'egress.listEgress',
                'options' => ListEgressOptions::class,
                'request' => ListEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, ListEgressOptions $o): mixed => $a->egress->listEgress($o),
                'sends' => [],
                'maps' => $listEgress,
            ],
            [
                'method' => 'egress.iterateEgress',
                'options' => ListEgressOptions::class,
                'request' => ListEgressRequest::class,
                // A generator sends nothing until something reads it.
                'call' => static fn (LiveKitAPI $a, ListEgressOptions $o): mixed => iterator_to_array($a->egress->iterateEgress($o), false),
                'sends' => [],
                'maps' => $listEgress,
            ],
            [
                'method' => 'egress.listAllEgress',
                'options' => ListEgressOptions::class,
                'request' => ListEgressRequest::class,
                'call' => static fn (LiveKitAPI $a, ListEgressOptions $o): mixed => $a->egress->listAllEgress($o),
                'sends' => [],
                'maps' => $listEgress,
            ],

            // -- Ingress -------------------------------------------------------
            [
                'method' => 'ingress.createIngress',
                'options' => CreateIngressOptions::class,
                'request' => CreateIngressRequest::class,
                'call' => static fn (LiveKitAPI $a, CreateIngressOptions $o): mixed => $a->ingress->createIngress($o),
                'sends' => [],
                'maps' => [
                    'inputType' => [IngressInput::URL_INPUT, ['inputType' => 'URL_INPUT']],
                    'name' => ['n', ['name' => 'n']],
                    'roomName' => ['r', ['roomName' => 'r']],
                    'participantIdentity' => ['i', ['participantIdentity' => 'i']],
                    'participantName' => ['pn', ['participantName' => 'pn']],
                    'participantMetadata' => ['pm', ['participantMetadata' => 'pm']],
                    'url' => ['https://v.example/a.mp4', ['url' => 'https://v.example/a.mp4']],
                    'enableTranscoding' => [false, ['enableTranscoding' => false]],
                    'enabled' => [false, ['enabled' => false]],
                    'audio' => [new IngressAudioOptions()->setName('a'), ['audio' => ['name' => 'a']]],
                    'video' => [new IngressVideoOptions()->setName('v'), ['video' => ['name' => 'v']]],
                ],
            ],
            [
                'method' => 'ingress.updateIngress',
                'options' => UpdateIngressOptions::class,
                'request' => UpdateIngressRequest::class,
                'call' => static fn (LiveKitAPI $a, UpdateIngressOptions $o): mixed => $a->ingress->updateIngress('IN_1', $o),
                'sends' => ['ingressId' => 'IN_1'],
                'maps' => [
                    'name' => ['n', ['name' => 'n']],
                    'roomName' => ['r', ['roomName' => 'r']],
                    'participantIdentity' => ['i', ['participantIdentity' => 'i']],
                    'participantName' => ['pn', ['participantName' => 'pn']],
                    'participantMetadata' => ['pm', ['participantMetadata' => 'pm']],
                    'enableTranscoding' => [false, ['enableTranscoding' => false]],
                    'enabled' => [false, ['enabled' => false]],
                    'audio' => [new IngressAudioOptions()->setName('a'), ['audio' => ['name' => 'a']]],
                    'video' => [new IngressVideoOptions()->setName('v'), ['video' => ['name' => 'v']]],
                ],
            ],
            [
                'method' => 'ingress.listIngress',
                'options' => ListIngressOptions::class,
                'request' => ListIngressRequest::class,
                'call' => static fn (LiveKitAPI $a, ListIngressOptions $o): mixed => $a->ingress->listIngress($o),
                'sends' => [],
                'maps' => $listIngress,
            ],
            [
                'method' => 'ingress.iterateIngress',
                'options' => ListIngressOptions::class,
                'request' => ListIngressRequest::class,
                'call' => static fn (LiveKitAPI $a, ListIngressOptions $o): mixed => iterator_to_array($a->ingress->iterateIngress($o), false),
                'sends' => [],
                'maps' => $listIngress,
            ],
            [
                'method' => 'ingress.listAllIngress',
                'options' => ListIngressOptions::class,
                'request' => ListIngressRequest::class,
                'call' => static fn (LiveKitAPI $a, ListIngressOptions $o): mixed => $a->ingress->listAllIngress($o),
                'sends' => [],
                'maps' => $listIngress,
            ],

            // -- SIP -----------------------------------------------------------
            [
                'method' => 'sip.createSipInboundTrunk',
                'options' => CreateSipInboundTrunkOptions::class,
                'request' => CreateSIPInboundTrunkRequest::class,
                'call' => static fn (LiveKitAPI $a, CreateSipInboundTrunkOptions $o): mixed => $a->sip->createSipInboundTrunk('t', ['+15550100'], $o),
                'sends' => ['trunk' => ['name' => 't', 'numbers' => ['+15550100']]],
                'maps' => [
                    'metadata' => ['m', ['trunk' => ['metadata' => 'm']]],
                    'allowedAddresses' => [['10.0.0.0/8'], ['trunk' => ['allowedAddresses' => ['10.0.0.0/8']]]],
                    'allowedNumbers' => [['+15550101'], ['trunk' => ['allowedNumbers' => ['+15550101']]]],
                    'authUsername' => ['u', ['trunk' => ['authUsername' => 'u']]],
                    'authPassword' => ['p', ['trunk' => ['authPassword' => 'p']]],
                    'authRealm' => ['realm', ['trunk' => ['authRealm' => 'realm']]],
                    'headers' => [['X-A' => '1'], ['trunk' => ['headers' => ['X-A' => '1']]]],
                    'headersToAttributes' => [['X-A' => 'a'], ['trunk' => ['headersToAttributes' => ['X-A' => 'a']]]],
                    'attributesToHeaders' => [['a' => 'X-A'], ['trunk' => ['attributesToHeaders' => ['a' => 'X-A']]]],
                    'includeHeaders' => [SIPHeaderOptions::SIP_ALL_HEADERS, ['trunk' => ['includeHeaders' => 'SIP_ALL_HEADERS']]],
                    'krispEnabled' => [true, ['trunk' => ['krispEnabled' => true]]],
                    'mediaEncryption' => [SIPMediaEncryption::SIP_MEDIA_ENCRYPT_ALLOW, ['trunk' => ['mediaEncryption' => 'SIP_MEDIA_ENCRYPT_ALLOW']]],
                    'media' => [$media, ['trunk' => ['media' => $mediaOnWire]]],
                    'ringingTimeout' => [45, ['trunk' => ['ringingTimeout' => '45s']]],
                    'maxCallDuration' => [3600, ['trunk' => ['maxCallDuration' => '3600s']]],
                ],
            ],
            [
                'method' => 'sip.createSipOutboundTrunk',
                'options' => CreateSipOutboundTrunkOptions::class,
                'request' => CreateSIPOutboundTrunkRequest::class,
                'call' => static fn (LiveKitAPI $a, CreateSipOutboundTrunkOptions $o): mixed => $a->sip->createSipOutboundTrunk('t', 'sip.example', ['+15550100'], $o),
                'sends' => ['trunk' => ['name' => 't', 'address' => 'sip.example', 'numbers' => ['+15550100']]],
                'maps' => [
                    'transport' => [SIPTransport::SIP_TRANSPORT_TLS, ['trunk' => ['transport' => 'SIP_TRANSPORT_TLS']]],
                    'metadata' => ['m', ['trunk' => ['metadata' => 'm']]],
                    'destinationCountry' => ['TR', ['trunk' => ['destinationCountry' => 'TR']]],
                    'authUsername' => ['u', ['trunk' => ['authUsername' => 'u']]],
                    'authPassword' => ['p', ['trunk' => ['authPassword' => 'p']]],
                    'headers' => [['X-A' => '1'], ['trunk' => ['headers' => ['X-A' => '1']]]],
                    'headersToAttributes' => [['X-A' => 'a'], ['trunk' => ['headersToAttributes' => ['X-A' => 'a']]]],
                    'attributesToHeaders' => [['a' => 'X-A'], ['trunk' => ['attributesToHeaders' => ['a' => 'X-A']]]],
                    'includeHeaders' => [SIPHeaderOptions::SIP_X_HEADERS, ['trunk' => ['includeHeaders' => 'SIP_X_HEADERS']]],
                    'mediaEncryption' => [SIPMediaEncryption::SIP_MEDIA_ENCRYPT_ALLOW, ['trunk' => ['mediaEncryption' => 'SIP_MEDIA_ENCRYPT_ALLOW']]],
                    'media' => [$media, ['trunk' => ['media' => $mediaOnWire]]],
                    'fromHost' => ['h.example', ['trunk' => ['fromHost' => 'h.example']]],
                ],
            ],
            [
                'method' => 'sip.updateSipInboundTrunkFields',
                'options' => SipInboundTrunkUpdateOptions::class,
                'request' => UpdateSIPInboundTrunkRequest::class,
                'call' => static fn (LiveKitAPI $a, SipInboundTrunkUpdateOptions $o): mixed => $a->sip->updateSipInboundTrunkFields('ST_1', $o),
                'sends' => ['sipTrunkId' => 'ST_1', 'update' => []],
                'maps' => [
                    'numbers' => [new ListUpdate()->setSet(['+15550100']), ['update' => ['numbers' => ['set' => ['+15550100']]]]],
                    'allowedAddresses' => [new ListUpdate()->setAdd(['10.0.0.1']), ['update' => ['allowedAddresses' => ['add' => ['10.0.0.1']]]]],
                    'allowedNumbers' => [new ListUpdate()->setRemove(['+15550101']), ['update' => ['allowedNumbers' => ['remove' => ['+15550101']]]]],
                    'authUsername' => ['u', ['update' => ['authUsername' => 'u']]],
                    'authPassword' => ['p', ['update' => ['authPassword' => 'p']]],
                    'authRealm' => ['realm', ['update' => ['authRealm' => 'realm']]],
                    'name' => ['n', ['update' => ['name' => 'n']]],
                    'metadata' => ['m', ['update' => ['metadata' => 'm']]],
                    'mediaEncryption' => [SIPMediaEncryption::SIP_MEDIA_ENCRYPT_ALLOW, ['update' => ['mediaEncryption' => 'SIP_MEDIA_ENCRYPT_ALLOW']]],
                    'media' => [$media, ['update' => ['media' => $mediaOnWire]]],
                ],
            ],
            [
                'method' => 'sip.updateSipOutboundTrunkFields',
                'options' => SipOutboundTrunkUpdateOptions::class,
                'request' => UpdateSIPOutboundTrunkRequest::class,
                'call' => static fn (LiveKitAPI $a, SipOutboundTrunkUpdateOptions $o): mixed => $a->sip->updateSipOutboundTrunkFields('ST_1', $o),
                'sends' => ['sipTrunkId' => 'ST_1', 'update' => []],
                'maps' => [
                    'address' => ['sip.example', ['update' => ['address' => 'sip.example']]],
                    'transport' => [SIPTransport::SIP_TRANSPORT_TCP, ['update' => ['transport' => 'SIP_TRANSPORT_TCP']]],
                    'destinationCountry' => ['TR', ['update' => ['destinationCountry' => 'TR']]],
                    'numbers' => [new ListUpdate()->setSet(['+15550100']), ['update' => ['numbers' => ['set' => ['+15550100']]]]],
                    'authUsername' => ['u', ['update' => ['authUsername' => 'u']]],
                    'authPassword' => ['p', ['update' => ['authPassword' => 'p']]],
                    'name' => ['n', ['update' => ['name' => 'n']]],
                    'metadata' => ['m', ['update' => ['metadata' => 'm']]],
                    'mediaEncryption' => [SIPMediaEncryption::SIP_MEDIA_ENCRYPT_ALLOW, ['update' => ['mediaEncryption' => 'SIP_MEDIA_ENCRYPT_ALLOW']]],
                    'media' => [$media, ['update' => ['media' => $mediaOnWire]]],
                    'fromHost' => ['h.example', ['update' => ['fromHost' => 'h.example']]],
                ],
            ],
            [
                'method' => 'sip.listSipInboundTrunk',
                'options' => ListSipTrunkOptions::class,
                'request' => ListSIPInboundTrunkRequest::class,
                'call' => static fn (LiveKitAPI $a, ListSipTrunkOptions $o): mixed => $a->sip->listSipInboundTrunk($o),
                'sends' => [],
                'maps' => $listTrunks,
            ],
            [
                'method' => 'sip.listSipOutboundTrunk',
                'options' => ListSipTrunkOptions::class,
                'request' => ListSIPOutboundTrunkRequest::class,
                'call' => static fn (LiveKitAPI $a, ListSipTrunkOptions $o): mixed => $a->sip->listSipOutboundTrunk($o),
                'sends' => [],
                'maps' => $listTrunks,
            ],
            [
                'method' => 'sip.createSipDispatchRule',
                'options' => CreateSipDispatchRuleOptions::class,
                'request' => CreateSIPDispatchRuleRequest::class,
                'call' => static fn (LiveKitAPI $a, CreateSipDispatchRuleOptions $o): mixed => $a->sip->createSipDispatchRule($rule, $o),
                'sends' => ['rule' => ['dispatchRuleDirect' => ['roomName' => 'r']]],
                'maps' => [
                    'name' => ['n', ['name' => 'n']],
                    'metadata' => ['m', ['metadata' => 'm']],
                    'trunkIds' => [['ST_1'], ['trunkIds' => ['ST_1']]],
                    'hidePhoneNumber' => [true, ['hidePhoneNumber' => true]],
                    'inboundNumbers' => [['+15550100'], ['inboundNumbers' => ['+15550100']]],
                    'attributes' => [['k' => 'v'], ['attributes' => ['k' => 'v']]],
                    'roomPreset' => ['p', ['roomPreset' => 'p']],
                    'roomConfig' => [new RoomConfiguration()->setName('c'), ['roomConfig' => ['name' => 'c']]],
                ],
            ],
            [
                'method' => 'sip.updateSipDispatchRuleFields',
                'options' => SipDispatchRuleUpdateOptions::class,
                'request' => UpdateSIPDispatchRuleRequest::class,
                'call' => static fn (LiveKitAPI $a, SipDispatchRuleUpdateOptions $o): mixed => $a->sip->updateSipDispatchRuleFields('SDR_1', $o),
                'sends' => ['sipDispatchRuleId' => 'SDR_1', 'update' => []],
                'maps' => [
                    'trunkIds' => [new ListUpdate()->setSet(['ST_1']), ['update' => ['trunkIds' => ['set' => ['ST_1']]]]],
                    'rule' => [$rule, ['update' => ['rule' => ['dispatchRuleDirect' => ['roomName' => 'r']]]]],
                    'name' => ['n', ['update' => ['name' => 'n']]],
                    'metadata' => ['m', ['update' => ['metadata' => 'm']]],
                    'attributes' => [['k' => 'v'], ['update' => ['attributes' => ['k' => 'v']]]],
                    'mediaEncryption' => [SIPMediaEncryption::SIP_MEDIA_ENCRYPT_ALLOW, ['update' => ['mediaEncryption' => 'SIP_MEDIA_ENCRYPT_ALLOW']]],
                    'media' => [$media, ['update' => ['media' => $mediaOnWire]]],
                ],
            ],
            [
                'method' => 'sip.listSipDispatchRule',
                'options' => ListSipDispatchRuleOptions::class,
                'request' => ListSIPDispatchRuleRequest::class,
                'call' => static fn (LiveKitAPI $a, ListSipDispatchRuleOptions $o): mixed => $a->sip->listSipDispatchRule($o),
                'sends' => [],
                'maps' => [
                    'page' => [new Pagination()->setLimit(10), ['page' => ['limit' => 10]]],
                    'dispatchRuleIds' => [['SDR_1'], ['dispatchRuleIds' => ['SDR_1']]],
                    'trunkIds' => [['ST_1'], ['trunkIds' => ['ST_1']]],
                ],
            ],
            [
                'method' => 'sip.createSipParticipant',
                'options' => CreateSipParticipantOptions::class,
                'request' => CreateSIPParticipantRequest::class,
                'call' => static fn (LiveKitAPI $a, CreateSipParticipantOptions $o): mixed => $a->sip->createSipParticipant('ST_1', '+15550100', 'r', $o),
                'sends' => ['sipTrunkId' => 'ST_1', 'sipCallTo' => '+15550100', 'roomName' => 'r', 'participantIdentity' => 'sip-participant'],
                'maps' => [
                    'fromNumber' => ['+15550101', ['sipNumber' => '+15550101']],
                    'participantIdentity' => ['i', ['participantIdentity' => 'i']],
                    'participantName' => ['pn', ['participantName' => 'pn']],
                    'displayName' => ['dn', ['displayName' => 'dn']],
                    'participantMetadata' => ['pm', ['participantMetadata' => 'pm']],
                    'participantAttributes' => [['k' => 'v'], ['participantAttributes' => ['k' => 'v']]],
                    'toUserOverride' => ['u', ['toUserOverride' => 'u']],
                    'dtmf' => ['1w2', ['dtmf' => '1w2']],
                    'playDialtone' => [true, ['playDialtone' => true]],
                    // Folded into the field that replaced it.
                    'playRingtone' => [true, ['playDialtone' => true]],
                    'headers' => [['X-A' => '1'], ['headers' => ['X-A' => '1']]],
                    'includeHeaders' => [SIPHeaderOptions::SIP_ALL_HEADERS, ['includeHeaders' => 'SIP_ALL_HEADERS']],
                    'hidePhoneNumber' => [true, ['hidePhoneNumber' => true]],
                    'ringingTimeout' => [45, ['ringingTimeout' => '45s']],
                    'maxCallDuration' => [3600, ['maxCallDuration' => '3600s']],
                    'krispEnabled' => [true, ['krispEnabled' => true]],
                    // Waiting pins the ring window, so that the request can outlast it.
                    'waitUntilAnswered' => [true, ['waitUntilAnswered' => true, 'ringingTimeout' => '30s']],
                    'mediaEncryption' => [SIPMediaEncryption::SIP_MEDIA_ENCRYPT_ALLOW, ['mediaEncryption' => 'SIP_MEDIA_ENCRYPT_ALLOW']],
                    'media' => [$media, ['media' => $mediaOnWire]],
                    'dialtone' => [SIPDialtone::SIP_DIALTONE_US, ['dialtone' => 'SIP_DIALTONE_US']],
                ],
            ],
            [
                'method' => 'sip.transferSipParticipant',
                'options' => TransferSipParticipantOptions::class,
                'request' => TransferSIPParticipantRequest::class,
                'call' => static fn (LiveKitAPI $a, TransferSipParticipantOptions $o): mixed => $a->sip->transferSipParticipant('r', 'i', 'tel:+15550101', $o),
                'sends' => ['roomName' => 'r', 'participantIdentity' => 'i', 'transferTo' => 'tel:+15550101', 'ringingTimeout' => '30s'],
                'maps' => [
                    'playDialtone' => [true, ['playDialtone' => true]],
                    'headers' => [['X-A' => '1'], ['headers' => ['X-A' => '1']]],
                    'ringingTimeout' => [45, ['ringingTimeout' => '45s']],
                    'dialtone' => [SIPDialtone::SIP_DIALTONE_JP, ['dialtone' => 'SIP_DIALTONE_JP']],
                ],
            ],

            // -- AgentDispatch -------------------------------------------------
            [
                'method' => 'agentDispatch.createDispatch',
                'options' => CreateDispatchOptions::class,
                'request' => CreateAgentDispatchRequest::class,
                'call' => static fn (LiveKitAPI $a, CreateDispatchOptions $o): mixed => $a->agentDispatch->createDispatch('r', 'bot', $o),
                'sends' => ['room' => 'r', 'agentName' => 'bot'],
                'maps' => [
                    'metadata' => ['m', ['metadata' => 'm']],
                    'deployment' => ['d', ['deployment' => 'd']],
                    'attributes' => [['k' => 'v'], ['attributes' => ['k' => 'v']]],
                    'restartPolicy' => [JobRestartPolicy::JRP_NEVER, ['restartPolicy' => 'JRP_NEVER']],
                ],
            ],

            // -- Connector -----------------------------------------------------
            [
                'method' => 'connector.dialWhatsAppCall',
                'options' => DialWhatsAppCallOptions::class,
                'request' => DialWhatsAppCallRequest::class,
                'call' => static fn (LiveKitAPI $a, DialWhatsAppCallOptions $o): mixed => $a->connector->dialWhatsAppCall('PN', '+15550100', 'key', '23.0', $o),
                'sends' => ['whatsappPhoneNumberId' => 'PN', 'whatsappToPhoneNumber' => '+15550100', 'whatsappApiKey' => 'key', 'whatsappCloudApiVersion' => '23.0'],
                'maps' => [
                    'bizOpaqueCallbackData' => ['b', ['whatsappBizOpaqueCallbackData' => 'b']],
                    'roomName' => ['r', ['roomName' => 'r']],
                    'agents' => [$agents, ['agents' => [['agentName' => 'bot']]]],
                    'participantIdentity' => ['i', ['participantIdentity' => 'i']],
                    'participantName' => ['pn', ['participantName' => 'pn']],
                    'participantMetadata' => ['pm', ['participantMetadata' => 'pm']],
                    'participantAttributes' => [['k' => 'v'], ['participantAttributes' => ['k' => 'v']]],
                    'destinationCountry' => ['TR', ['destinationCountry' => 'TR']],
                    'ringingTimeout' => [45, ['ringingTimeout' => '45s']],
                ],
            ],
            [
                'method' => 'connector.acceptWhatsAppCall',
                'options' => AcceptWhatsAppCallOptions::class,
                'request' => AcceptWhatsAppCallRequest::class,
                'call' => static fn (LiveKitAPI $a, AcceptWhatsAppCallOptions $o): mixed => $a->connector->acceptWhatsAppCall('PN', 'key', '23.0', 'WACID', $sdp, $o),
                'sends' => ['whatsappPhoneNumberId' => 'PN', 'whatsappApiKey' => 'key', 'whatsappCloudApiVersion' => '23.0', 'whatsappCallId' => 'WACID', 'sdp' => $sdpOnWire],
                'maps' => [
                    'bizOpaqueCallbackData' => ['b', ['whatsappBizOpaqueCallbackData' => 'b']],
                    'roomName' => ['r', ['roomName' => 'r']],
                    'agents' => [$agents, ['agents' => [['agentName' => 'bot']]]],
                    'participantIdentity' => ['i', ['participantIdentity' => 'i']],
                    'participantName' => ['pn', ['participantName' => 'pn']],
                    'participantMetadata' => ['pm', ['participantMetadata' => 'pm']],
                    'participantAttributes' => [['k' => 'v'], ['participantAttributes' => ['k' => 'v']]],
                    'destinationCountry' => ['TR', ['destinationCountry' => 'TR']],
                    'ringingTimeout' => [45, ['ringingTimeout' => '45s']],
                    'waitUntilAnswered' => [true, ['waitUntilAnswered' => true, 'ringingTimeout' => '30s']],
                ],
            ],
            [
                'method' => 'connector.connectWhatsAppCall',
                'options' => ConnectWhatsAppCallOptions::class,
                'request' => ConnectWhatsAppCallRequest::class,
                'call' => static fn (LiveKitAPI $a, ConnectWhatsAppCallOptions $o): mixed => $a->connector->connectWhatsAppCall('WACID', $sdp, $o),
                'sends' => ['whatsappCallId' => 'WACID', 'sdp' => $sdpOnWire],
                'maps' => ['waitUntilAnswered' => [true, ['waitUntilAnswered' => true]]],
            ],
            [
                'method' => 'connector.connectTwilioCall',
                'options' => ConnectTwilioCallOptions::class,
                'request' => ConnectTwilioCallRequest::class,
                'call' => static fn (LiveKitAPI $a, ConnectTwilioCallOptions $o): mixed => $a->connector->connectTwilioCall(TwilioCallDirection::TWILIO_CALL_DIRECTION_OUTBOUND, 'r', $o),
                'sends' => ['twilioCallDirection' => 'TWILIO_CALL_DIRECTION_OUTBOUND', 'roomName' => 'r'],
                'maps' => [
                    'agents' => [$agents, ['agents' => [['agentName' => 'bot']]]],
                    'participantIdentity' => ['i', ['participantIdentity' => 'i']],
                    'participantName' => ['pn', ['participantName' => 'pn']],
                    'participantMetadata' => ['pm', ['participantMetadata' => 'pm']],
                    'participantAttributes' => [['k' => 'v'], ['participantAttributes' => ['k' => 'v']]],
                    'destinationCountry' => ['TR', ['destinationCountry' => 'TR']],
                ],
            ],
        ];
    }

    /** @return iterable<string, array{Call, string, mixed, Wire}> */
    public static function options(): iterable
    {
        foreach (self::calls() as $call) {
            foreach ($call['maps'] as $name => [$value, $wire]) {
                yield self::nameOf($call['method'], $call['options'], $name) => [$call, self::optionIn($name), $value, $wire];
            }
        }
    }

    /**
     * @param Call $call
     * @param Wire $wire
     */
    #[DataProvider('options')]
    public function test_an_option_changes_its_own_field_and_no_other(array $call, string $option, mixed $value, array $wire): void
    {
        $sent = $this->requestSentBy($call, [...$call['always'] ?? [], $option => $value]);

        self::assertSame(self::sorted(array_replace_recursive($call['sends'], $wire)), self::sorted($sent));
    }

    /** @return iterable<string, array{Call}> */
    public static function methods(): iterable
    {
        foreach (self::calls() as $call) {
            yield $call['method'] . ', ' . $call['options'] => [$call];
        }
    }

    /**
     * An option nobody set is LiveKit's to decide, and sending a value for it would take
     * that away.
     *
     * @param Call $call
     */
    #[DataProvider('methods')]
    public function test_an_option_left_out_is_not_mentioned(array $call): void
    {
        self::assertSame(self::sorted($call['sends']), self::sorted($this->requestSentBy($call, $call['always'] ?? [])));
    }

    /** @return iterable<string, array{Call, string}> */
    public static function enumOptions(): iterable
    {
        foreach (self::options() as $name => [$call, $option, $value, $wire]) {
            // An enum is the one kind of option that is given as an integer and written
            // as a name, so nobody has to remember to list it here.
            array_walk_recursive($wire, static function (mixed $written) use (&$isEnum): void {
                $isEnum = is_string($written) && preg_match('/^[A-Z][A-Z0-9_]+$/', $written) === 1;
            });

            if (is_int($value) && $isEnum === true) {
                yield $name => [$call, $option];
            }
        }
    }

    /**
     * protoc's setters take any integer, so without a check a wrong constant is encoded,
     * sent, and seen by nobody but the server.
     *
     * @param Call $call
     */
    #[DataProvider('enumOptions')]
    public function test_a_value_the_enum_does_not_define_is_refused_before_it_is_sent(array $call, string $option): void
    {
        $this->assertRefused($option, fn (): mixed => $this->send($call, [...$call['always'] ?? [], $option => self::UNDEFINED]));
    }

    /** @return iterable<string, array{\Closure(LiveKitAPI): mixed}> */
    public static function enumArguments(): iterable
    {
        yield 'kind' => [static fn (LiveKitAPI $a): mixed => $a->room->sendData('r', 'payload', self::UNDEFINED)];
        yield 'twilioCallDirection' => [static fn (LiveKitAPI $a): mixed => $a->connector->connectTwilioCall(self::UNDEFINED, 'r')];
        yield 'disconnectReason' => [static fn (LiveKitAPI $a): mixed => $a->connector->disconnectWhatsAppCall('WACID', 'key', self::UNDEFINED)];
    }

    /**
     * The same for the three enums that are arguments of a method rather than options.
     *
     * @param \Closure(LiveKitAPI): mixed $call
     */
    #[DataProvider('enumArguments')]
    public function test_so_is_one_given_as_an_argument(\Closure $call): void
    {
        $this->assertRefused((string) $this->dataName(), fn (): mixed => $call($this->api()));
    }

    /**
     * Read from the clients rather than listed, so an option added later has to say here
     * where it goes.
     */
    public function test_the_table_covers_every_option_of_every_method(): void
    {
        $expected = [];

        foreach (new \ReflectionClass(LiveKitAPI::class)->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $client = $property->getType();

            if (! $client instanceof \ReflectionNamedType || ! is_subclass_of($client->getName(), ServiceBase::class)) {
                continue;
            }

            foreach (new \ReflectionClass($client->getName())->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->isConstructor() ? [] : $method->getParameters() as $parameter) {
                    foreach (self::optionClassesOf($parameter) as $class) {
                        foreach (new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $option) {
                            if ($option->name !== self::NOT_IN_THE_REQUEST) {
                                $expected[] = self::nameOf($property->name . '.' . $method->name, $class, $option->name);
                            }
                        }
                    }
                }
            }
        }

        $covered = [];

        foreach (self::options() as [$call, $option]) {
            $covered[] = self::nameOf($call['method'], $call['options'], $option);
        }

        self::assertNotSame([], $expected, 'Found no options at all — the scan is broken, not the table.');
        self::assertSame([], array_values(array_diff($expected, $covered)), 'These options have no entry in calls(), so nothing checks that they reach LiveKit.');
        self::assertSame([], array_values(array_diff($covered, $expected)), 'These entries name an option that no longer exists.');
    }

    /** @param \Closure(): mixed $call */
    private function assertRefused(string $name, \Closure $call): void
    {
        try {
            $call();
            self::fail('Expected a ConfigurationException.');
        } catch (ConfigurationException $e) {
            self::assertStringContainsString(sprintf('$%s expects', $name), $e->getMessage(), 'The message has to say which value to fix.');
        }

        self::assertSame(0, $this->http->requestCount());
    }

    private function api(): LiveKitAPI
    {
        return new LiveKitAPI(self::HOST, self::API_KEY, self::API_SECRET, null, $this->http, $this->psr17(), $this->psr17());
    }

    /**
     * @param Call                 $call
     * @param array<string, mixed> $options
     */
    private function send(array $call, array $options): mixed
    {
        // An empty body decodes into any response message, all of it default.
        $this->http->pushResponse(new Response(200));

        return $call['call']($this->api(), new \ReflectionClass($call['options'])->newInstanceArgs($options));
    }

    /**
     * What the call put on the wire, as protojson. A field that was never set is absent.
     *
     * @param Call                 $call
     * @param array<string, mixed> $options
     *
     * @return array<array-key, mixed>
     */
    private function requestSentBy(array $call, array $options): array
    {
        $this->send($call, $options);

        $sent = json_decode($this->decodeRequest($call['request'])->serializeToJsonString(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($sent);

        return $sent;
    }

    /** `encodingOptions, as a message` is the same option in its other form. */
    private static function optionIn(string $name): string
    {
        return explode(',', $name)[0];
    }

    private static function nameOf(string $method, string $class, string $option): string
    {
        return sprintf('%s: %s::$%s', $method, substr($class, strlen('LiveKit\Options\\')), $option);
    }

    /** @return list<class-string> */
    private static function optionClassesOf(\ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();
        $classes = [];

        // An egress output is a union that EncodedOutputs is one member of.
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
            if ($member instanceof \ReflectionNamedType && str_starts_with($member->getName(), 'LiveKit\Options\\') && class_exists($member->getName())) {
                $classes[] = $member->getName();
            }
        }

        return $classes;
    }

    /**
     * Key order is the encoder's business and differs between protobuf runtimes.
     *
     * @param array<array-key, mixed> $json
     *
     * @return array<array-key, mixed>
     */
    private static function sorted(array $json): array
    {
        ksort($json);

        return array_map(static fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value, $json);
    }
}
