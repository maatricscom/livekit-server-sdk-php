<?php

declare(strict_types=1);

namespace LiveKit\Tests\Grants;

use LiveKit\Grants\InferenceGrant;
use LiveKit\Tests\Support\TestCase;

final class InferenceGrantTest extends TestCase
{
    public function test_grants_inference_only_when_asked_to(): void
    {
        self::assertSame(['perform' => true], new InferenceGrant(perform: true)->toArray());
        self::assertSame([], new InferenceGrant()->toArray());
    }
}
