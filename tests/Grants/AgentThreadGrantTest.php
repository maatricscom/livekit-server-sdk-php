<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use LiveKit\Grants\AgentThreadGrant;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AgentThreadGrantTest extends TestCase
{
    /** @return iterable<string, array{AgentThreadGrant}> */
    public static function eachPermission(): iterable
    {
        yield 'all' => [new AgentThreadGrant(all: true)];
        yield 'list' => [new AgentThreadGrant(list: true)];
        yield 'create' => [new AgentThreadGrant(create: true)];
        yield 'write' => [new AgentThreadGrant(write: true)];
        yield 'read' => [new AgentThreadGrant(read: true)];
        yield 'delete' => [new AgentThreadGrant(delete: true)];
        yield 'sql' => [new AgentThreadGrant(sql: true)];
    }

    /** Each on its own: written under a neighbour's name it would be a permission nobody asked for. */
    #[DataProvider('eachPermission')]
    public function test_every_permission_grants_itself_and_nothing_else(AgentThreadGrant $grant): void
    {
        self::assertSame([$this->dataName() => true], $grant->toArray());
    }

    public function test_names_the_scope_and_the_threads_it_is_for(): void
    {
        self::assertSame(['scope' => 'support'], new AgentThreadGrant(scope: 'support')->toArray());
        self::assertSame(['threadIds' => ['a', 'b']], new AgentThreadGrant(threadIds: ['a', 'b'])->toArray());
    }

    public function test_grants_nothing_by_default(): void
    {
        self::assertSame([], new AgentThreadGrant()->toArray());
    }

    public function test_blank_and_empty_values_are_omitted(): void
    {
        self::assertSame([], new AgentThreadGrant(scope: '', threadIds: [])->toArray());
    }

    /** As VideoGrant's sources: json_encode() writes an array with a gap in it as an object. */
    public function test_thread_ids_that_were_filtered_are_still_a_list(): void
    {
        /** @var list<string> $ids what a caller believes it has */
        $ids = array_filter(['', 'a'], static fn (string $id): bool => $id !== '');

        self::assertSame('{"threadIds":["a"]}', json_encode(new AgentThreadGrant(threadIds: $ids)->toArray()));
    }
}
