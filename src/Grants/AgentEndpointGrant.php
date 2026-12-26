<?php

declare(strict_types=1);

namespace LiveKit\Grants;

use LiveKit\Exceptions\ConfigurationException;

/**
 * The `agentEndpoint` claim. `call` grants calling the HTTP endpoints of an agent that are
 * not public.
 */
final readonly class AgentEndpointGrant
{
    /**
     * @param string|null $agentName  the one agent this is for, matched exactly. Left out it is every
     *                                agent in the project. Blank is refused on serialization
     * @param string|null $deployment the one deployment this is for, matched exactly; a worker registered
     *                                without one is 'default'. Left out it is every deployment. Blank is
     *                                refused on serialization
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

        foreach (['agentName' => $this->agentName, 'deployment' => $this->deployment] as $key => $name) {
            if ($name === '') {
                throw ConfigurationException::blankAgentScope($key);
            }

            if ($name !== null) {
                $grant[$key] = $name;
            }
        }

        return $grant;
    }
}
