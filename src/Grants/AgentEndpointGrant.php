<?php

declare(strict_types=1);

namespace LiveKit\Grants;

/**
 * The `agentEndpoint` claim. `call` grants calling the HTTP endpoints of an agent that are
 * not public.
 */
final readonly class AgentEndpointGrant
{
    /**
     * @param string|null $agentName  the one agent this is for, matched exactly. Left out or blank it is
     *                                every agent in the project
     * @param string|null $deployment the one deployment this is for, matched exactly; a worker registered
     *                                without one is 'default'. Left out or blank it is every deployment
     */
    public function __construct(
        public bool $call = false,
        public ?string $agentName = null,
        public ?string $deployment = null,
    ) {
    }

    /**
     * @return array<string, bool|string>
     */
    public function toArray(): array
    {
        $grant = [];

        if ($this->call) {
            $grant['call'] = true;
        }

        if ($this->agentName !== null && $this->agentName !== '') {
            $grant['agentName'] = $this->agentName;
        }

        if ($this->deployment !== null && $this->deployment !== '') {
            $grant['deployment'] = $this->deployment;
        }

        return $grant;
    }
}
