<?php

declare(strict_types=1);

namespace LiveKit\Grants;

/**
 * The `agentThread` claim: the threads of a project's agents.
 *
 * Which ones and what may be done with them are given separately, and both are needed.
 * `list` and `create` are for the threads of `scope`; `read`, `write`, `delete` and `sql`
 * are for the ones in `threadIds`. `all` stands for every scope and every thread, and
 * grants nothing without one of the six.
 *
 * It is about what a thread holds. Calling an agent's endpoints is AgentEndpointGrant.
 */
final readonly class AgentThreadGrant
{
    /**
     * @param list<string>|null $threadIds
     * @param bool              $write     sending to a thread, and changing its attributes and idle TTL
     * @param bool              $sql       opening the database a thread has of its own
     */
    public function __construct(
        public bool $all = false,
        public ?string $scope = null,
        public ?array $threadIds = null,
        public bool $list = false,
        public bool $create = false,
        public bool $write = false,
        public bool $read = false,
        public bool $delete = false,
        public bool $sql = false,
    ) {
    }

    /**
     * @return array<string, bool|string|list<string>>
     */
    public function toArray(): array
    {
        $grant = [];

        if ($this->scope !== null && $this->scope !== '') {
            $grant['scope'] = $this->scope;
        }

        if ($this->threadIds !== null && $this->threadIds !== []) {
            $grant['threadIds'] = array_values($this->threadIds);
        }

        foreach ([
            'all' => $this->all,
            'list' => $this->list,
            'create' => $this->create,
            'write' => $this->write,
            'read' => $this->read,
            'delete' => $this->delete,
            'sql' => $this->sql,
        ] as $key => $value) {
            if ($value) {
                $grant[$key] = true;
            }
        }

        return $grant;
    }
}
