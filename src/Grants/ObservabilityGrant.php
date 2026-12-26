<?php

declare(strict_types=1);

namespace LiveKit\Grants;

/**
 * The `observability` claim. `write` grants publishing observability data of every kind;
 * `clientWrite` only the telemetry of a client SDK, which `write` already covers.
 */
final readonly class ObservabilityGrant
{
    public function __construct(
        public bool $write = false,
        public bool $clientWrite = false,
    ) {
    }

    /**
     * @return array<string, bool>
     */
    public function toArray(): array
    {
        $grant = [];

        if ($this->write) {
            $grant['write'] = true;
        }

        if ($this->clientWrite) {
            $grant['clientWrite'] = true;
        }

        return $grant;
    }
}
