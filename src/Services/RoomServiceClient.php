<?php

declare(strict_types=1);

namespace LiveKit\Services;

use LiveKit\Contracts\RoomServiceClientInterface;
use LiveKit\Enums\ProtoEnum;
use LiveKit\Grants\VideoGrant;
use LiveKit\Options\CreateRoomOptions;
use LiveKit\Options\ListRoomsOptions;
use LiveKit\Options\SendDataOptions;
use LiveKit\Options\UpdateParticipantOptions;
use LiveKit\Proto\CreateRoomRequest;
use LiveKit\Proto\DataPacket\Kind;
use LiveKit\Proto\DeleteRoomRequest;
use LiveKit\Proto\DeleteRoomResponse;
use LiveKit\Proto\ForwardParticipantRequest;
use LiveKit\Proto\ForwardParticipantResponse;
use LiveKit\Proto\ListParticipantsRequest;
use LiveKit\Proto\ListParticipantsResponse;
use LiveKit\Proto\ListRoomsRequest;
use LiveKit\Proto\ListRoomsResponse;
use LiveKit\Proto\MoveParticipantRequest;
use LiveKit\Proto\MoveParticipantResponse;
use LiveKit\Proto\MuteRoomTrackRequest;
use LiveKit\Proto\MuteRoomTrackResponse;
use LiveKit\Proto\ParticipantInfo;
use LiveKit\Proto\PerformRpcRequest;
use LiveKit\Proto\PerformRpcResponse;
use LiveKit\Proto\RemoveParticipantResponse;
use LiveKit\Proto\Room;
use LiveKit\Proto\RoomParticipantIdentity;
use LiveKit\Proto\SendDataRequest;
use LiveKit\Proto\SendDataResponse;
use LiveKit\Proto\UpdateParticipantRequest;
use LiveKit\Proto\UpdateRoomMetadataRequest;
use LiveKit\Proto\UpdateSubscriptionsRequest;
use LiveKit\Proto\UpdateSubscriptionsResponse;

final class RoomServiceClient extends ServiceBase implements RoomServiceClientInterface
{
    private const string SERVICE = 'RoomService';

    /** Matches the 16 bytes every other LiveKit SDK puts on a data packet. */
    private const int NONCE_BYTES = 16;

    /** The response window LiveKit assumes when performRpc() names none. Older versions assume ten. */
    private const int DEFAULT_RESPONSE_WINDOW_SECONDS = 15;

    /**
     * How much longer than the response window to wait for performRpc(). LiveKit adds a round
     * trip to the participant: seven seconds today, two in older versions. This is twice as
     * much, so that it can grow again without costing a reply that was on its way.
     */
    private const int RPC_WAIT_MARGIN_SECONDS = 15;

    #[\Override]
    public function createRoom(CreateRoomOptions $options): Room
    {
        $request = new CreateRoomRequest();
        $request->setName($options->name);

        if ($options->roomPreset !== null) {
            $request->setRoomPreset($options->roomPreset);
        }

        if ($options->emptyTimeout !== null) {
            $request->setEmptyTimeout($options->emptyTimeout);
        }

        if ($options->departureTimeout !== null) {
            $request->setDepartureTimeout($options->departureTimeout);
        }

        if ($options->maxParticipants !== null) {
            $request->setMaxParticipants($options->maxParticipants);
        }

        if ($options->nodeId !== null) {
            $request->setNodeId($options->nodeId);
        }

        if ($options->metadata !== null) {
            $request->setMetadata($options->metadata);
        }

        if ($options->tags !== null) {
            $request->setTags($options->tags);
        }

        if ($options->egress !== null) {
            $request->setEgress($options->egress);
        }

        if ($options->minPlayoutDelay !== null) {
            $request->setMinPlayoutDelay($options->minPlayoutDelay);
        }

        if ($options->maxPlayoutDelay !== null) {
            $request->setMaxPlayoutDelay($options->maxPlayoutDelay);
        }

        if ($options->syncStreams !== null) {
            $request->setSyncStreams($options->syncStreams);
        }

        if ($options->replayEnabled !== null) {
            $request->setReplayEnabled($options->replayEnabled);
        }

        if ($options->agents !== null) {
            $request->setAgents($options->agents);
        }

        return $this->rpc(
            self::SERVICE,
            'CreateRoom',
            $request,
            Room::class,
            $this->authHeader(new VideoGrant(roomCreate: true)),
        );
    }

    /**
     * @return list<Room>
     */
    #[\Override]
    public function listRooms(?ListRoomsOptions $options = null): array
    {
        $request = new ListRoomsRequest();

        if ($options?->names !== null) {
            $request->setNames($options->names);
        }

        $response = $this->rpc(
            self::SERVICE,
            'ListRooms',
            $request,
            ListRoomsResponse::class,
            $this->authHeader(new VideoGrant(roomList: true)),
        );

        $rooms = [];

        foreach ($response->getRooms() as $room) {
            $rooms[] = $room;
        }

        return $rooms;
    }

    /**
     * Requires the roomCreate grant — not roomAdmin. This mirrors LiveKit's Node SDK and the
     * server-side check; it looks wrong and is correct.
     */
    #[\Override]
    public function deleteRoom(string $room): DeleteRoomResponse
    {
        $request = new DeleteRoomRequest();
        $request->setRoom($room);

        return $this->rpc(
            self::SERVICE,
            'DeleteRoom',
            $request,
            DeleteRoomResponse::class,
            $this->authHeader(new VideoGrant(roomCreate: true)),
        );
    }

    /**
     * @return list<ParticipantInfo>
     */
    #[\Override]
    public function listParticipants(string $room): array
    {
        $request = new ListParticipantsRequest();
        $request->setRoom($room);

        $response = $this->rpc(
            self::SERVICE,
            'ListParticipants',
            $request,
            ListParticipantsResponse::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
        );

        $participants = [];

        foreach ($response->getParticipants() as $participant) {
            $participants[] = $participant;
        }

        return $participants;
    }

    #[\Override]
    public function getParticipant(string $room, string $identity): ParticipantInfo
    {
        $request = new RoomParticipantIdentity();
        $request->setRoom($room);
        $request->setIdentity($identity);

        return $this->rpc(
            self::SERVICE,
            'GetParticipant',
            $request,
            ParticipantInfo::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
        );
    }

    /**
     * Removes a participant from a room.
     *
     * @param int|null $revokeTokenTs Unix timestamp, in seconds. Tokens for this participant whose
     *                                `nbf` falls before it stop being accepted, so a token that was
     *                                already handed out cannot be used to rejoin. Left null, the
     *                                server picks now plus a minute of leeway. Only RemoveParticipant
     *                                reads this field, which is why getParticipant() has no such
     *                                parameter even though it sends the same message type.
     */
    #[\Override]
    public function removeParticipant(
        string $room,
        string $identity,
        ?int $revokeTokenTs = null,
    ): RemoveParticipantResponse {
        $request = new RoomParticipantIdentity();
        $request->setRoom($room);
        $request->setIdentity($identity);

        if ($revokeTokenTs !== null) {
            $request->setRevokeTokenTs($revokeTokenTs);
        }

        return $this->rpc(
            self::SERVICE,
            'RemoveParticipant',
            $request,
            RemoveParticipantResponse::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
        );
    }

    #[\Override]
    public function mutePublishedTrack(
        string $room,
        string $identity,
        string $trackSid,
        bool $muted,
    ): MuteRoomTrackResponse {
        $request = new MuteRoomTrackRequest();
        $request->setRoom($room);
        $request->setIdentity($identity);
        $request->setTrackSid($trackSid);
        $request->setMuted($muted);

        return $this->rpc(
            self::SERVICE,
            'MutePublishedTrack',
            $request,
            MuteRoomTrackResponse::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
        );
    }

    #[\Override]
    public function updateParticipant(
        string $room,
        string $identity,
        ?UpdateParticipantOptions $options = null,
    ): ParticipantInfo {
        $request = new UpdateParticipantRequest();
        $request->setRoom($room);
        $request->setIdentity($identity);

        if ($options?->metadata !== null) {
            $request->setMetadata($options->metadata);
        }

        if ($options?->permission !== null) {
            $request->setPermission($options->permission);
        }

        if ($options?->name !== null) {
            $request->setName($options->name);
        }

        if ($options?->attributes !== null) {
            $request->setAttributes($options->attributes);
        }

        return $this->rpc(
            self::SERVICE,
            'UpdateParticipant',
            $request,
            ParticipantInfo::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
        );
    }

    /**
     * @param list<string> $trackSids
     */
    #[\Override]
    public function updateSubscriptions(
        string $room,
        string $identity,
        array $trackSids,
        bool $subscribe,
    ): UpdateSubscriptionsResponse {
        $request = new UpdateSubscriptionsRequest();
        $request->setRoom($room);
        $request->setIdentity($identity);
        $request->setTrackSids($trackSids);
        $request->setSubscribe($subscribe);

        return $this->rpc(
            self::SERVICE,
            'UpdateSubscriptions',
            $request,
            UpdateSubscriptionsResponse::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
        );
    }

    /**
     * @param string $data raw bytes of the payload
     * @param int    $kind one of LiveKit\Proto\DataPacket\Kind
     */
    #[\Override]
    public function sendData(
        string $room,
        string $data,
        int $kind = Kind::RELIABLE,
        ?SendDataOptions $options = null,
    ): SendDataResponse {
        $request = new SendDataRequest();
        $request->setRoom($room);
        $request->setData($data);
        $request->setKind(ProtoEnum::check(Kind::class, $kind, 'kind'));

        if ($options?->destinationIdentities !== null) {
            $request->setDestinationIdentities($options->destinationIdentities);
        }

        if ($options?->topic !== null) {
            $request->setTopic($options->topic);
        }

        // livekit_room.proto: "added by SDK to enable de-duping of messages". The
        // server never asks for this -- every SDK is expected to put one on every
        // packet, and a packet without one cannot be de-duplicated at all. A
        // caller-supplied value is honoured so that a retry of a send that timed
        // out can carry the nonce of the send it is retrying, which is the case
        // de-duping exists for; the alternative is a duplicate message.
        // (?? tolerates a null $options here; ?-> would be redundant in front of it.)
        $request->setNonce($options->nonce ?? random_bytes(self::NONCE_BYTES));

        return $this->rpc(
            self::SERVICE,
            'SendData',
            $request,
            SendDataResponse::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
        );
    }

    #[\Override]
    public function updateRoomMetadata(string $room, string $metadata): Room
    {
        $request = new UpdateRoomMetadataRequest();
        $request->setRoom($room);
        $request->setMetadata($metadata);

        return $this->rpc(
            self::SERVICE,
            'UpdateRoomMetadata',
            $request,
            Room::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
        );
    }

    /**
     * Cloud-only. Forwards a participant's tracks into another room.
     */
    #[\Override]
    public function forwardParticipant(
        string $room,
        string $identity,
        string $destinationRoom,
    ): ForwardParticipantResponse {
        $request = new ForwardParticipantRequest();
        $request->setRoom($room);
        $request->setIdentity($identity);
        $request->setDestinationRoom($destinationRoom);

        return $this->rpc(
            self::SERVICE,
            'ForwardParticipant',
            $request,
            ForwardParticipantResponse::class,
            $this->authHeader(new VideoGrant(
                roomAdmin: true,
                room: $room,
                destinationRoom: $destinationRoom,
            )),
        );
    }

    /**
     * Cloud-only. Moves a participant out of the current room and into the destination room.
     */
    #[\Override]
    public function moveParticipant(
        string $room,
        string $identity,
        string $destinationRoom,
    ): MoveParticipantResponse {
        $request = new MoveParticipantRequest();
        $request->setRoom($room);
        $request->setIdentity($identity);
        $request->setDestinationRoom($destinationRoom);

        return $this->rpc(
            self::SERVICE,
            'MoveParticipant',
            $request,
            MoveParticipantResponse::class,
            $this->authHeader(new VideoGrant(
                roomAdmin: true,
                room: $room,
                destinationRoom: $destinationRoom,
            )),
        );
    }

    /**
     * Calls a method a participant registered, and returns its reply.
     *
     * Sent once: failover does not repeat it, because a failure does not mean the method did
     * not run. One that ran and threw is itself reported as a failure.
     *
     * @param int|null $responseTimeoutMs how long the participant may take to reply; the server
     *                                    has a default when this is null. It bounds this call in
     *                                    place of ClientOptions::$requestTimeout, and an HTTP client
     *                                    you pass in needs a timeout that is longer still.
     */
    #[\Override]
    public function performRpc(
        string $room,
        string $destinationIdentity,
        string $method,
        string $payload,
        ?int $responseTimeoutMs = null,
    ): PerformRpcResponse {
        $request = new PerformRpcRequest();
        $request->setRoom($room);
        $request->setDestinationIdentity($destinationIdentity);
        $request->setMethod($method);
        $request->setPayload($payload);

        if ($responseTimeoutMs !== null) {
            $request->setResponseTimeoutMs($responseTimeoutMs);
        }

        return $this->rpc(
            self::SERVICE,
            'PerformRpc',
            $request,
            PerformRpcResponse::class,
            $this->authHeader(new VideoGrant(roomAdmin: true, room: $room)),
            // No deadline. The server works one out from the response window, adding a round
            // trip whose length has changed between its versions, and cuts that short at
            // whatever X-Twirp-Timeout-Ms says.
            timeoutSeconds: 0,
            replayable: false,
            waitSeconds: self::rpcWait($responseTimeoutMs),
        );
    }

    /**
     * How long, in seconds, to wait for a server that has been told no deadline and may be
     * waiting for the participant.
     */
    private static function rpcWait(?int $responseTimeoutMs): int
    {
        $window = $responseTimeoutMs !== null && $responseTimeoutMs > 0
            ? (int) ceil($responseTimeoutMs / 1000)
            : self::DEFAULT_RESPONSE_WINDOW_SECONDS;

        return $window + self::RPC_WAIT_MARGIN_SECONDS;
    }
}
