<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use LiveKit\Grants\AgentDatabaseGrant;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AgentDatabaseGrantTest extends TestCase
{
    /** @return iterable<string, array{AgentDatabaseGrant}> */
    public static function eachPermission(): iterable
    {
        yield 'read' => [new AgentDatabaseGrant(read: true)];
        yield 'write' => [new AgentDatabaseGrant(write: true)];
        yield 'delete' => [new AgentDatabaseGrant(delete: true)];
        yield 'create' => [new AgentDatabaseGrant(create: true)];
        yield 'list' => [new AgentDatabaseGrant(list: true)];
    }

    /** Each on its own: written under a neighbour's name it would be a permission nobody asked for. */
    #[DataProvider('eachPermission')]
    public function test_every_permission_grants_itself_and_nothing_else(AgentDatabaseGrant $grant): void
    {
        self::assertSame([$this->dataName() => true], $grant->toArray());
    }

    public function test_names_the_databases_it_is_for(): void
    {
        self::assertSame(['databaseIds' => ['DB_a', 'DB_b']], new AgentDatabaseGrant(databaseIds: ['DB_a', 'DB_b'])->toArray());
    }

    public function test_grants_nothing_by_default(): void
    {
        self::assertSame([], new AgentDatabaseGrant()->toArray());
        self::assertSame([], new AgentDatabaseGrant(databaseIds: [])->toArray());
    }

    /** As VideoGrant's sources: json_encode() writes an array with a gap in it as an object. */
    public function test_database_ids_that_were_filtered_are_still_a_list(): void
    {
        /** @var list<string> $ids what a caller believes it has */
        $ids = array_filter(['', 'DB_a'], static fn (string $id): bool => $id !== '');

        self::assertSame('{"databaseIds":["DB_a"]}', json_encode(new AgentDatabaseGrant(databaseIds: $ids)->toArray()));
    }
}
