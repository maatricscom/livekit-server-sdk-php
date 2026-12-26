<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use LiveKit\Grants\AgentEndpointGrant;
use LiveKit\Tests\Support\TestCase;

final class AgentEndpointGrantTest extends TestCase
{
    public function test_grants_nothing_by_default(): void
    {
        self::assertSame([], new AgentEndpointGrant()->toArray());
    }

    public function test_grants_calling_only_when_asked_to(): void
    {
        self::assertSame(['call' => true], new AgentEndpointGrant(call: true)->toArray());
    }

    public function test_names_the_agent_and_the_deployment_it_is_for(): void
    {
        self::assertSame(['agentName' => 'support'], new AgentEndpointGrant(agentName: 'support')->toArray());
        self::assertSame(['deployment' => 'eu'], new AgentEndpointGrant(deployment: 'eu')->toArray());
    }

    /** Go's omitempty: LiveKit reads an absent name and a blank one alike, as no restriction. */
    public function test_a_blank_name_is_omitted(): void
    {
        self::assertSame([], new AgentEndpointGrant(agentName: '', deployment: '')->toArray());
    }
}
