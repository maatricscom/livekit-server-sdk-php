<?php

declare(strict_types=1);

namespace LiveKit\Tests\Enums;

use LiveKit\Enums\WebhookEventType;
use LiveKit\Tests\Support\TestCase;

final class WebhookEventTypeTest extends TestCase
{
    /**
     * webhook/consts.go in livekit/protocol, every constant of it. A name spelled
     * differently here raises nothing: tryFrom() answers null, as it does for an event
     * from a newer server, and the handler is never called.
     */
    public function test_names_every_event_the_way_livekit_does(): void
    {
        self::assertSame([
            'RoomStarted' => 'room_started',
            'RoomFinished' => 'room_finished',
            'ParticipantJoined' => 'participant_joined',
            'ParticipantLeft' => 'participant_left',
            'ParticipantConnectionAborted' => 'participant_connection_aborted',
            'TrackPublished' => 'track_published',
            'TrackUnpublished' => 'track_unpublished',
            'EgressStarted' => 'egress_started',
            'EgressUpdated' => 'egress_updated',
            'EgressEnded' => 'egress_ended',
            'IngressStarted' => 'ingress_started',
            'IngressEnded' => 'ingress_ended',
            'AgentJobPending' => 'agent_job_pending',
            'AgentJobStarted' => 'agent_job_started',
            'AgentJobEnded' => 'agent_job_ended',
        ], array_column(WebhookEventType::cases(), 'value', 'name'));
    }
}
