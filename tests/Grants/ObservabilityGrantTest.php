<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use LiveKit\Grants\ObservabilityGrant;
use LiveKit\Tests\Support\TestCase;

final class ObservabilityGrantTest extends TestCase
{
    public function test_grants_writing_only_when_asked_to(): void
    {
        self::assertSame(['write' => true], new ObservabilityGrant(write: true)->toArray());
        self::assertSame([], new ObservabilityGrant()->toArray());
    }

    /** The narrower of the two: written as `write` it would open every route there is. */
    public function test_client_telemetry_is_a_permission_of_its_own(): void
    {
        self::assertSame(['clientWrite' => true], new ObservabilityGrant(clientWrite: true)->toArray());
    }
}
