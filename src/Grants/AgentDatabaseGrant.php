<?php

declare(strict_types=1);

namespace LiveKit\Grants;

/**
 * The `agentDatabase` claim: the standalone databases of a project's agents.
 *
 * `read`, `write` and `delete` are for the databases in `databaseIds`, and grant nothing
 * without one. `create` and `list` are for the whole project.
 *
 * A thread has a database of its own as well. That one is AgentThreadGrant's, with `sql`.
 */
final readonly class AgentDatabaseGrant
{
    /**
     * @param list<string>|null $databaseIds
     */
    public function __construct(
        public ?array $databaseIds = null,
        public bool $read = false,
        public bool $write = false,
        public bool $delete = false,
        public bool $create = false,
        public bool $list = false,
    ) {
    }

    /**
     * @return array<string, bool|list<string>>
     */
    public function toArray(): array
    {
        $grant = [];

        if ($this->databaseIds !== null && $this->databaseIds !== []) {
            $grant['databaseIds'] = array_values($this->databaseIds);
        }

        foreach ([
            'read' => $this->read,
            'write' => $this->write,
            'delete' => $this->delete,
            'create' => $this->create,
            'list' => $this->list,
        ] as $key => $value) {
            if ($value) {
                $grant[$key] = true;
            }
        }

        return $grant;
    }
}
