<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use LiveKit\Exceptions\ConfigurationException;
use LiveKit\Grants\AgentEndpointGrant;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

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

    /** @return iterable<string, array{AgentEndpointGrant}> */
    public static function blankNames(): iterable
    {
        yield 'agentName' => [new AgentEndpointGrant(call: true, agentName: '')];
        yield 'deployment' => [new AgentEndpointGrant(call: true, agentName: 'support', deployment: '')];
    }

    /** LiveKit reads a blank name as no restriction, so a setting that is missing would open every agent. */
    #[DataProvider('blankNames')]
    public function test_a_blank_name_is_refused(AgentEndpointGrant $grant): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("blank {$this->dataName()}");

        $grant->toArray();
    }
}
