<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use LiveKit\Grants\AgentGrant;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AgentGrantTest extends TestCase
{
    /** @return iterable<string, array{AgentGrant}> */
    public static function eachPermission(): iterable
    {
        yield 'admin' => [new AgentGrant(admin: true)];
        yield 'simulationAdmin' => [new AgentGrant(simulationAdmin: true)];
        yield 'databaseAdmin' => [new AgentGrant(databaseAdmin: true)];
        yield 'dispatchAdmin' => [new AgentGrant(dispatchAdmin: true)];
    }

    /** Each on its own: written under a neighbour's name it would be a permission nobody asked for. */
    #[DataProvider('eachPermission')]
    public function test_every_permission_grants_itself_and_nothing_else(AgentGrant $grant): void
    {
        self::assertSame([$this->dataName() => true], $grant->toArray());
    }

    public function test_grants_nothing_by_default(): void
    {
        self::assertSame([], new AgentGrant()->toArray());
    }
}
