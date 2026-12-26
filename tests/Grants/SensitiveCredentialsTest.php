<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use Google\Protobuf\Descriptor;
use Google\Protobuf\DescriptorPool;
use Google\Protobuf\Internal\GPBType;
use LiveKit\AccessToken;
use LiveKit\Exceptions\ConfigurationException;
use LiveKit\Grants\SensitiveCredentials;
use LiveKit\Grants\VideoGrant;
use LiveKit\Options\AccessTokenOptions;
use LiveKit\Proto\AliOSSUpload;
use LiveKit\Proto\AutoParticipantEgress;
use LiveKit\Proto\AutoTrackEgress;
use LiveKit\Proto\AzureBlobUpload;
use LiveKit\Proto\EncodedFileOutput;
use LiveKit\Proto\FileOutput;
use LiveKit\Proto\GCPUpload;
use LiveKit\Proto\ImageOutput;
use LiveKit\Proto\Output;
use LiveKit\Proto\ParticipantEgressConfig;
use LiveKit\Proto\ProxyConfig;
use LiveKit\Proto\RoomCompositeEgressRequest;
use LiveKit\Proto\RoomConfiguration;
use LiveKit\Proto\RoomEgress;
use LiveKit\Proto\S3Upload;
use LiveKit\Proto\SegmentedFileOutput;
use LiveKit\Proto\StartEgressRequest;
use LiveKit\Proto\StorageConfig;
use LiveKit\Proto\StreamDestination;
use LiveKit\Proto\StreamOutput;
use LiveKit\Proto\TemplateSource;
use LiveKit\Proto\TrackEgressConfig;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A room configuration rides inside the access token, and a JWT is signed rather
 * than encrypted: whoever holds the token can read every byte of it. So an egress
 * configuration carrying an S3 secret, a GCP service account, an Azure account key
 * or a stream key is not kept on the server — it is handed to the participant.
 *
 * These tests are the reason the check exists, one per way a credential can get in.
 */
final class SensitiveCredentialsTest extends TestCase
{
    /**
     * The strings a token must not carry. livekit_egress.proto marks them
     * SENSITIVITY_SECRET, all but the last three: a stream output is refused whole,
     * because the stream key is part of its URL.
     */
    private const array SECRET = [
        'livekit.AliOSSUpload.secret',
        'livekit.AzureBlobUpload.account_key',
        'livekit.GCPUpload.credentials',
        'livekit.ProxyConfig.password',
        'livekit.S3Upload.assume_role_external_id',
        'livekit.S3Upload.secret',
        'livekit.S3Upload.session_token',
        'livekit.StreamDestination.id',
        'livekit.StreamDestination.url',
        'livekit.StreamOutput.urls',
    ];

    /**
     * Every other string a room configuration can carry. Two look like credentials and
     * are only the names of one: an upload's access_key, which opens nothing without its
     * secret, and a webhook's signing_key, the API key whose secret LiveKit looks up.
     */
    private const array HARMLESS = [
        'livekit.AliOSSUpload.access_key',
        'livekit.AliOSSUpload.bucket',
        'livekit.AliOSSUpload.endpoint',
        'livekit.AliOSSUpload.region',
        'livekit.AudioRoute.participant_identity',
        'livekit.AudioRoute.track_id',
        'livekit.AudioRoute.track_name',
        'livekit.AutoTrackEgress.filepath',
        'livekit.AzureBlobUpload.account_name',
        'livekit.AzureBlobUpload.container_name',
        'livekit.DataSelector.participant_identity',
        'livekit.DataSelector.track_id',
        'livekit.DataSelector.track_name',
        'livekit.EncodedFileOutput.filepath',
        'livekit.FileOutput.filepath',
        'livekit.FilterParams.exclude_events',
        'livekit.FilterParams.include_events',
        'livekit.GCPUpload.bucket',
        'livekit.ImageOutput.filename_prefix',
        'livekit.MediaSource.video_track_id',
        'livekit.ParticipantVideo.identity',
        'livekit.ProxyConfig.url',
        'livekit.ProxyConfig.username',
        'livekit.RoomAgentDispatch.agent_name',
        'livekit.RoomAgentDispatch.attributes',
        'livekit.RoomAgentDispatch.deployment',
        'livekit.RoomAgentDispatch.metadata',
        'livekit.RoomAgentDispatch.thread_id',
        'livekit.RoomCompositeEgressRequest.custom_base_url',
        'livekit.RoomCompositeEgressRequest.layout',
        'livekit.RoomCompositeEgressRequest.room_name',
        'livekit.RoomConfiguration.metadata',
        'livekit.RoomConfiguration.name',
        'livekit.RoomConfiguration.tags',
        'livekit.S3Upload.access_key',
        'livekit.S3Upload.assume_role_arn',
        'livekit.S3Upload.bucket',
        'livekit.S3Upload.content_disposition',
        'livekit.S3Upload.endpoint',
        'livekit.S3Upload.metadata',
        'livekit.S3Upload.region',
        'livekit.S3Upload.tagging',
        'livekit.SegmentedFileOutput.filename_prefix',
        'livekit.SegmentedFileOutput.live_playlist_name',
        'livekit.SegmentedFileOutput.playlist_name',
        'livekit.StartEgressRequest.room_name',
        'livekit.TemplateSource.custom_base_url',
        'livekit.TemplateSource.layout',
        'livekit.VideoSelector.participant_identity',
        'livekit.VideoSelector.track_id',
        'livekit.VideoSelector.track_name',
        'livekit.WebSource.url',
        'livekit.WebhookConfig.signing_key',
        'livekit.WebhookConfig.url',
    ];

    /** @return iterable<string, array{RoomConfiguration}> */
    public static function configsThatLeak(): iterable
    {
        $withEgress = static fn (RoomEgress $e): RoomConfiguration => new RoomConfiguration()->setEgress($e);

        $s3 = static fn (): S3Upload => new S3Upload()->setBucket('b')->setAccessKey('k')->setSecret('SECRET');

        yield 'room file output with an S3 secret' => [$withEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setFileOutputs([
                new EncodedFileOutput()->setFilepath('f')->setS3($s3()),
            ]))
        )];

        yield 'room segment output with GCP credentials' => [$withEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setSegmentOutputs([
                new SegmentedFileOutput()->setGcp(new GCPUpload()->setCredentials('{"private_key":"..."}')),
            ]))
        )];

        yield 'room image output with an Azure account key' => [$withEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setImageOutputs([
                new ImageOutput()->setAzure(new AzureBlobUpload()->setAccountKey('KEY')),
            ]))
        )];

        yield 'any stream output at all' => [$withEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setStreamOutputs([
                new StreamOutput()->setUrls(['rtmp://example.com/live/STREAMKEY']),
            ]))
        )];

        yield 'participant file output with an AliOSS secret' => [$withEgress(
            new RoomEgress()->setParticipant(new AutoParticipantEgress()->setFileOutputs([
                new EncodedFileOutput()->setAliOSS(new AliOSSUpload()->setSecret('SECRET')),
            ]))
        )];

        yield 'participant segment output with an S3 secret' => [$withEgress(
            new RoomEgress()->setParticipant(new AutoParticipantEgress()->setSegmentOutputs([
                new SegmentedFileOutput()->setS3($s3()),
            ]))
        )];

        yield 'track egress with an S3 secret' => [$withEgress(
            new RoomEgress()->setTracks(new AutoTrackEgress()->setFilepath('f')->setS3($s3()))
        )];

        // The deprecated singular `output` oneof of the same request. It takes the same
        // objects as the plural arrays above, so it leaks the same credentials.
        yield 'room file in the deprecated oneof' => [$withEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setFile(
                new EncodedFileOutput()->setFilepath('f')->setS3($s3())
            ))
        )];

        yield 'room stream in the deprecated oneof' => [$withEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setStream(
                new StreamOutput()->setUrls(['rtmp://example.com/live/STREAMKEY'])
            ))
        )];

        yield 'room segments in the deprecated oneof' => [$withEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setSegments(
                new SegmentedFileOutput()->setS3($s3())
            ))
        )];

        // The v2 configurations, which livekit/protocol v1.56.0 put beside those three.
        // Each has one storage for the whole request, and any output can bring its own.
        yield 'v2 room egress with an S3 secret for every output' => [$withEgress(
            new RoomEgress()->setRoomEgress(new StartEgressRequest()->setStorage(
                new StorageConfig()->setS3($s3())
            ))
        )];

        yield 'v2 participant egress with GCP credentials on its second output' => [$withEgress(
            new RoomEgress()->setParticipantEgress(new ParticipantEgressConfig()->setOutputs([
                new Output()->setFile(new FileOutput()->setFilepath('f')),
                new Output()->setFile(new FileOutput()->setFilepath('g'))->setStorage(
                    new StorageConfig()->setGcp(new GCPUpload()->setCredentials('{"private_key":"..."}'))
                ),
            ]))
        )];

        yield 'v2 track egress to a stream' => [$withEgress(
            new RoomEgress()->setTrackEgress(new TrackEgressConfig()->setOutputs([
                new Output()->setStream(new StreamOutput()->setDestinations([
                    new StreamDestination()->setId('main')->setUrl('rtmp://example.com/live/STREAMKEY'),
                ])),
            ]))
        )];

        // Credentials other than the main secret. livekit_egress.proto marks every one
        // of these fields SENSITIVITY_SECRET.
        $fileTo = static fn (EncodedFileOutput $file): RoomConfiguration => $withEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setFileOutputs([$file]))
        );

        yield 'an S3 session token' => [$fileTo(
            new EncodedFileOutput()->setS3(new S3Upload()->setBucket('b')->setSessionToken('TOKEN'))
        )];

        yield 'the external id of an S3 role' => [$fileTo(
            new EncodedFileOutput()->setS3(new S3Upload()->setAssumeRoleArn('arn')->setAssumeRoleExternalId('ID'))
        )];

        yield 'an S3 proxy password' => [$fileTo(
            new EncodedFileOutput()->setS3(new S3Upload()->setProxy(
                new ProxyConfig()->setUrl('http://proxy.example')->setUsername('u')->setPassword('PASSWORD')
            ))
        )];

        yield 'a GCP proxy password' => [$fileTo(
            new EncodedFileOutput()->setGcp(new GCPUpload()->setProxy(
                new ProxyConfig()->setUrl('http://proxy.example')->setPassword('PASSWORD')
            ))
        )];

        yield 'a proxy password written into its URL' => [$fileTo(
            new EncodedFileOutput()->setS3(new S3Upload()->setProxy(
                new ProxyConfig()->setUrl('http://u:PASSWORD@proxy.example:3128')
            ))
        )];
    }

    #[DataProvider('configsThatLeak')]
    public function test_a_configuration_carrying_a_credential_is_detected(RoomConfiguration $config): void
    {
        self::assertTrue(SensitiveCredentials::presentIn($config));
    }

    #[DataProvider('configsThatLeak')]
    public function test_such_a_token_is_refused_rather_than_signed(RoomConfiguration $config): void
    {
        $token = new AccessToken(self::API_KEY, self::API_SECRET, new AccessTokenOptions(
            identity: 'alice',
            roomConfig: $config,
        ));
        $token->addGrant(new VideoGrant(roomJoin: true, room: 'r'));

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessageMatches('/signed, not encrypted/');

        $token->toJwt();
    }

    #[DataProvider('configsThatLeak')]
    public function test_the_opt_out_is_there_for_a_token_that_really_does_stay_private(RoomConfiguration $config): void
    {
        $token = new AccessToken(self::API_KEY, self::API_SECRET, new AccessTokenOptions(
            identity: 'alice',
            roomConfig: $config,
        ));
        $token->addGrant(new VideoGrant(roomJoin: true, room: 'r'));

        self::assertNotSame('', $token->allowSensitiveCredentials()->toJwt());
    }

    /** @return iterable<string, array{RoomConfiguration}> */
    public static function configsThatAreSafe(): iterable
    {
        yield 'no egress at all' => [new RoomConfiguration()->setName('r')];

        // A bucket reached by an instance role carries no secret to leak.
        yield 'S3 without a secret' => [new RoomConfiguration()->setEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setFileOutputs([
                new EncodedFileOutput()->setS3(new S3Upload()->setBucket('b')->setRegion('eu-central-1')),
            ]))
        )];

        yield 'a participant egress without a secret' => [new RoomConfiguration()->setEgress(
            new RoomEgress()->setParticipant(new AutoParticipantEgress()->setFileOutputs([
                new EncodedFileOutput()->setFilepath('f')->setS3(new S3Upload()->setBucket('b')),
            ]))
        )];

        yield 'a file in the deprecated oneof, without a secret' => [new RoomConfiguration()->setEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setFile(
                new EncodedFileOutput()->setFilepath('f')->setS3(new S3Upload()->setBucket('b'))
            ))
        )];

        yield 'a v2 egress without a secret' => [new RoomConfiguration()->setEgress(
            new RoomEgress()->setRoomEgress(
                new StartEgressRequest()
                    ->setTemplate(new TemplateSource()->setLayout('grid'))
                    ->setOutputs([new Output()->setFile(new FileOutput()->setFilepath('f'))])
                    ->setStorage(new StorageConfig()->setS3(new S3Upload()->setBucket('b')))
            )
        )];

        yield 'GCP through the deployment\'s own identity' => [new RoomConfiguration()->setEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setFileOutputs([
                new EncodedFileOutput()->setFilepath('f')->setGcp(new GCPUpload()->setBucket('b')),
            ]))
        )];

        yield 'a proxy user without a password' => [new RoomConfiguration()->setEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setFileOutputs([
                new EncodedFileOutput()->setS3(new S3Upload()->setBucket('b')->setProxy(
                    new ProxyConfig()->setUrl('http://user:@proxy.example:3128')
                )),
            ]))
        )];

        yield 'an open proxy' => [new RoomConfiguration()->setEgress(
            new RoomEgress()->setRoom(new RoomCompositeEgressRequest()->setFileOutputs([
                new EncodedFileOutput()->setS3(new S3Upload()->setBucket('b')->setProxy(
                    new ProxyConfig()->setUrl('http://proxy.example:3128')
                )),
            ]))
        )];

        yield 'agents, timeouts and metadata' => [new RoomConfiguration()
            ->setName('r')
            ->setEmptyTimeout(300)
            ->setMetadata('{"tier":"gold"}'), ];
    }

    #[DataProvider('configsThatAreSafe')]
    public function test_a_configuration_without_credentials_signs_normally(RoomConfiguration $config): void
    {
        self::assertFalse(SensitiveCredentials::presentIn($config));

        $token = new AccessToken(self::API_KEY, self::API_SECRET, new AccessTokenOptions(
            identity: 'alice',
            roomConfig: $config,
        ));
        $token->addGrant(new VideoGrant(roomJoin: true, room: 'r'));

        self::assertNotSame('', $token->toJwt());
    }

    public function test_no_room_configuration_is_nothing_to_check(): void
    {
        self::assertFalse(SensitiveCredentials::presentIn(null));
    }

    /**
     * Where a credential can sit is up to LiveKit's protos, so the places are read from
     * them: each string is set on its own, everywhere it can appear, and has to be
     * refused or let through as the two lists above say.
     *
     * A protocol bump that adds a string fails here until somebody decides which it is,
     * and one that adds a way to reach a secret fails until SensitiveCredentials knows
     * it. v1.56.0 did both, and no other test noticed.
     */
    public function test_every_string_a_configuration_can_carry_is_refused_or_known_to_be_harmless(): void
    {
        $root = DescriptorPool::getGeneratedPool()->getDescriptorByClassName(new RoomConfiguration()::class);
        $found = [];
        $misjudged = [];

        foreach (self::stringsIn($root) as [$field, $only]) {
            $found[$field] = $field;
            $json = json_encode($only, JSON_THROW_ON_ERROR);
            $config = new RoomConfiguration();
            $config->mergeFromJsonString($json);

            if (SensitiveCredentials::presentIn($config) !== in_array($field, self::SECRET, true)) {
                $misjudged[] = $json;
            }
        }

        self::assertEqualsCanonicalizing(
            [...self::SECRET, ...self::HARMLESS],
            array_values($found),
            'A string was added to or removed from what a room configuration can carry. List it.',
        );
        self::assertSame([], $misjudged, 'Refused and harmless, or let through and secret.');
    }

    /**
     * @param  list<string> $within the messages this one is nested in, so that recursion ends
     * @return iterable<array{string, array<string, mixed>}> a string field, and protojson that sets it alone
     */
    private static function stringsIn(Descriptor $message, array $within = []): iterable
    {
        $name = $message->getFullName();

        if (in_array($name, $within, true)) {
            return;
        }

        for ($i = 0; $i < $message->getFieldCount(); $i++) {
            $field = $message->getField($i);
            $key = $field->getName();

            if ($field->isMap()) {
                yield ["{$name}.{$key}", [$key => ['key' => 'value']]];

                continue;
            }

            $strings = match ($field->getType()) {
                // Valid base64 as well, which is what protojson has for bytes.
                GPBType::STRING, GPBType::BYTES => [["{$name}.{$key}", 'SECRET==']],
                GPBType::MESSAGE => self::stringsIn($field->getMessageType(), [...$within, $name]),
                default => [],
            };

            foreach ($strings as [$path, $value]) {
                yield [$path, [$key => $field->isRepeated() ? [$value] : $value]];
            }
        }
    }
}
