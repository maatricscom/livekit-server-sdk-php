<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use LiveKit\Grants\AgentDatabaseGrant;
use LiveKit\Grants\AgentEndpointGrant;
use LiveKit\Grants\AgentGrant;
use LiveKit\Grants\AgentThreadGrant;
use LiveKit\Grants\ClaimGrants;
use LiveKit\Grants\InferenceGrant;
use LiveKit\Grants\ObservabilityGrant;
use LiveKit\Grants\SIPGrant;
use LiveKit\Grants\VideoGrant;
use LiveKit\Proto\EncodedFileOutput;
use LiveKit\Proto\GCPUpload;
use LiveKit\Proto\RoomAgentDispatch;
use LiveKit\Proto\RoomCompositeEgressRequest;
use LiveKit\Proto\RoomConfiguration;
use LiveKit\Proto\RoomEgress;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClaimGrantsTest extends TestCase
{
    public function test_is_empty_by_default(): void
    {
        self::assertSame([], new ClaimGrants()->toArray());
    }

    /**
     * Go embeds ClaimGrants into tokenClaims alongside jwt.RegisteredClaims, so
     * every grant key sits at the top level of the payload. There is no `grants`
     * wrapper object.
     */
    public function test_produces_a_flat_payload(): void
    {
        $grants = new ClaimGrants()
            ->setIdentity('alice')
            ->setName('Alice')
            ->setVideo(new VideoGrant(roomJoin: true, room: 'my-room'));

        self::assertSame(
            [
                'identity' => 'alice',
                'name' => 'Alice',
                'video' => ['roomJoin' => true, 'room' => 'my-room'],
            ],
            $grants->toArray()
        );
    }

    public function test_omits_a_grant_that_was_never_set(): void
    {
        self::assertArrayNotHasKey('video', new ClaimGrants()->toArray());
    }

    /**
     * Go's `json:"video,omitempty"` is on a *pointer*, which tests nil rather than
     * emptiness: a grant that was explicitly set still serializes, as `{}` when it
     * carries no permissions. json_encode([]) would emit a JSON array (`[]`), which
     * Go cannot unmarshal into *VideoGrant, so an empty grant must become an object.
     */
    public function test_a_grant_set_but_carrying_no_permissions_serializes_as_an_empty_object(): void
    {
        $grants = new ClaimGrants()->setVideo(new VideoGrant())->setSip(new SIPGrant());

        $claims = $grants->toArray();

        self::assertArrayHasKey('video', $claims);
        self::assertArrayHasKey('sip', $claims);
        self::assertEquals(new \stdClass(), $claims['video']);
        self::assertEquals(new \stdClass(), $claims['sip']);

        self::assertSame('{"video":{},"sip":{}}', json_encode($claims));
    }

    public function test_includes_sip_grant_when_set(): void
    {
        $grants = new ClaimGrants()->setSip(new SIPGrant(call: true));

        self::assertSame(['sip' => ['call' => true]], $grants->toArray());
    }

    /** @return iterable<string, array{string, \Closure(ClaimGrants, bool): ClaimGrants}> */
    public static function eachGrant(): iterable
    {
        yield 'video' => ['roomList', static fn (ClaimGrants $g, bool $granted): ClaimGrants => $g->setVideo(new VideoGrant(roomList: $granted))];
        yield 'sip' => ['admin', static fn (ClaimGrants $g, bool $granted): ClaimGrants => $g->setSip(new SIPGrant(admin: $granted))];
        yield 'agent' => ['dispatchAdmin', static fn (ClaimGrants $g, bool $granted): ClaimGrants => $g->setAgent(new AgentGrant(dispatchAdmin: $granted))];
        yield 'inference' => ['perform', static fn (ClaimGrants $g, bool $granted): ClaimGrants => $g->setInference(new InferenceGrant(perform: $granted))];
        yield 'observability' => ['write', static fn (ClaimGrants $g, bool $granted): ClaimGrants => $g->setObservability(new ObservabilityGrant(write: $granted))];
        yield 'agentEndpoint' => ['call', static fn (ClaimGrants $g, bool $granted): ClaimGrants => $g->setAgentEndpoint(new AgentEndpointGrant(call: $granted))];
        yield 'agentThread' => ['read', static fn (ClaimGrants $g, bool $granted): ClaimGrants => $g->setAgentThread(new AgentThreadGrant(read: $granted))];
        yield 'agentDatabase' => ['read', static fn (ClaimGrants $g, bool $granted): ClaimGrants => $g->setAgentDatabase(new AgentDatabaseGrant(read: $granted))];
    }

    /**
     * Their permissions share names: `read` is in two of them and `write` in three. One
     * written under a neighbour's claim would be a permission over something else.
     *
     * @param \Closure(ClaimGrants, bool): ClaimGrants $set
     */
    #[DataProvider('eachGrant')]
    public function test_every_grant_is_written_under_a_claim_of_its_own(string $permission, \Closure $set): void
    {
        $claim = (string) $this->dataName();

        self::assertSame([$claim => [$permission => true]], $set(new ClaimGrants(), true)->toArray());

        // Set, but granting nothing: still there, and an object.
        self::assertSame(sprintf('{"%s":{}}', $claim), json_encode($set(new ClaimGrants(), false)->toArray()));
    }

    public function test_carries_participant_metadata_and_kind(): void
    {
        $grants = new ClaimGrants()
            ->setKind('agent')
            ->setKindDetails(['worker'])
            ->setMetadata('{"tier":"pro"}')
            ->setSha256('Zm9vYmFy')
            ->setRoomPreset('default');

        self::assertSame(
            [
                'kind' => 'agent',
                'kindDetails' => ['worker'],
                'sha256' => 'Zm9vYmFy',
                'metadata' => '{"tier":"pro"}',
                'roomPreset' => 'default',
            ],
            $grants->toArray()
        );
    }

    /** @return iterable<string, array{\Closure(ClaimGrants): ClaimGrants}> */
    public static function blankClaims(): iterable
    {
        yield 'identity' => [static fn (ClaimGrants $g): ClaimGrants => $g->setIdentity('')];
        yield 'name' => [static fn (ClaimGrants $g): ClaimGrants => $g->setName('')];
        yield 'kind' => [static fn (ClaimGrants $g): ClaimGrants => $g->setKind('')];
        yield 'kindDetails' => [static fn (ClaimGrants $g): ClaimGrants => $g->setKindDetails([])];
        yield 'metadata' => [static fn (ClaimGrants $g): ClaimGrants => $g->setMetadata('')];
        yield 'sha256' => [static fn (ClaimGrants $g): ClaimGrants => $g->setSha256('')];
        yield 'roomPreset' => [static fn (ClaimGrants $g): ClaimGrants => $g->setRoomPreset('')];
    }

    /**
     * Go's omitempty, which drops a blank value as well as an absent one.
     *
     * @param \Closure(ClaimGrants): ClaimGrants $blank
     */
    #[DataProvider('blankClaims')]
    public function test_a_blank_claim_is_omitted(\Closure $blank): void
    {
        self::assertSame([], $blank(new ClaimGrants())->toArray());
    }

    /** As VideoGrant's sources: json_encode() writes an array with a gap in it as an object. */
    public function test_kind_details_that_were_filtered_are_still_a_list(): void
    {
        /** @var list<string> $details what a caller believes it has */
        $details = array_filter(['', 'cloud_agent'], static fn (string $detail): bool => $detail !== '');

        self::assertSame(
            '{"kindDetails":["cloud_agent"]}',
            json_encode(new ClaimGrants()->setKindDetails($details)->toArray())
        );
    }

    /**
     * PHP's json_encode([]) produces `[]`, but the server expects `attributes`
     * to be a JSON object. Go omits it entirely when empty, so we do too.
     */
    public function test_omits_empty_attributes_rather_than_encoding_an_array(): void
    {
        $grants = new ClaimGrants()->setAttributes([]);

        self::assertArrayNotHasKey('attributes', $grants->toArray());
    }

    public function test_encodes_non_empty_attributes_as_an_object(): void
    {
        $grants = new ClaimGrants()->setAttributes(['seat' => '3A']);

        self::assertSame('{"attributes":{"seat":"3A"}}', json_encode($grants->toArray()));
    }

    /**
     * PHP turns the keys '0', '1', '2' into integers, and an array keyed that way is
     * what json_encode() writes as a list. No literal shows it being typed as strings,
     * but attributes out of a form or a JSON body arrive like this.
     */
    public function test_attributes_keyed_like_a_list_are_still_an_object(): void
    {
        /** @var array<string, string> $attributes */
        $attributes = json_decode('{"0":"a","1":"b"}', true, 512, JSON_THROW_ON_ERROR);

        $grants = new ClaimGrants()->setAttributes($attributes);

        self::assertSame('{"attributes":{"0":"a","1":"b"}}', json_encode($grants->toArray()));
    }

    public function test_a_room_configuration_is_serialized_the_way_the_server_reads_it(): void
    {
        $config = new \LiveKit\Proto\RoomConfiguration()
            ->setName('my-room')
            ->setEmptyTimeout(300)
            ->setMetadata('{"tier":"gold"}');

        $claims = new ClaimGrants()->setRoomConfig($config)->toArray();

        // Go marshals this field with protojson, not encoding/json. That means
        // camelCase field names from the proto's json_name, which a hand-built
        // array would get wrong for anything multi-word.
        self::assertSame(
            '{"name":"my-room","emptyTimeout":300,"metadata":"{\\"tier\\":\\"gold\\"}"}',
            json_encode($claims['roomConfig'], JSON_THROW_ON_ERROR)
        );
    }

    /** @return iterable<string, array{RoomConfiguration, string}> */
    public static function roomConfigurationsWithEmptyParts(): iterable
    {
        yield 'an egress that asks for nothing' => [
            new RoomConfiguration()->setEgress(new RoomEgress()),
            '{"egress":{}}',
        ];

        yield 'an upload that leaves the credentials to the deployment' => [
            new RoomConfiguration()->setEgress(new RoomEgress()->setRoom(
                new RoomCompositeEgressRequest()->setFileOutputs([new EncodedFileOutput()->setGcp(new GCPUpload())])
            )),
            '{"egress":{"room":{"fileOutputs":[{"gcp":{}}]}}}',
        ];

        yield 'an agent with no name' => [
            new RoomConfiguration()->setAgents([new RoomAgentDispatch()]),
            '{"agents":[{}]}',
        ];

        yield 'a tag keyed like a list' => [
            new RoomConfiguration()->setTags(['0' => 'a']),
            '{"tags":{"0":"a"}}',
        ];
    }

    /**
     * An empty message is {} and an empty list is [], and a PHP array cannot say which
     * it came from. LiveKit parses this claim with protojson, which refuses the whole
     * token over a [ where it expects a message: the holder gets a 401 that says
     * nothing about the room configuration.
     */
    #[DataProvider('roomConfigurationsWithEmptyParts')]
    public function test_an_empty_part_of_a_room_configuration_stays_an_object(RoomConfiguration $config, string $json): void
    {
        $claims = new ClaimGrants()->setRoomConfig($config)->toArray();

        self::assertSame($json, json_encode($claims['roomConfig'], JSON_THROW_ON_ERROR));
    }

    public function test_a_room_configuration_set_but_empty_stays_an_object(): void
    {
        $claims = new ClaimGrants()->setRoomConfig(new \LiveKit\Proto\RoomConfiguration())->toArray();

        // Same reason as the grants: Go's omitempty on a pointer tests nil, so a
        // config that was set serializes even when it carries nothing -- and it has
        // to be {} rather than [], which is what json_encode makes of an empty array.
        self::assertInstanceOf(\stdClass::class, $claims['roomConfig']);
        self::assertSame('{"roomConfig":{}}', json_encode($claims, JSON_THROW_ON_ERROR));
    }

    public function test_no_room_configuration_means_no_claim(): void
    {
        self::assertArrayNotHasKey('roomConfig', new ClaimGrants()->toArray());
    }
}
