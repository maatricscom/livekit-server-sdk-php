<?php

declare(strict_types=1);

namespace LiveKit\Tests;

use LiveKit\LiveKitAPI;
use LiveKit\Services\ServiceBase;
use LiveKit\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Holds the interfaces in LiveKit\Contracts to what README.md says of them: that they
 * declare every method their client has, and that a test fails if they stop.
 *
 * PHP checks only the other direction. A method added to a client and forgotten in its
 * interface works for whoever holds the class, and does not exist for whoever type-hints
 * the interface or mocks it, which is what the interfaces are there for. A parameter
 * added to one of the two is the same mistake.
 */
final class ClientInterfacesTest extends TestCase
{
    /** @return iterable<string, array{\ReflectionClass<ServiceBase>}> */
    public static function clients(): iterable
    {
        foreach (new \ReflectionClass(LiveKitAPI::class)->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $type = $property->getType();

            if ($type instanceof \ReflectionNamedType && is_subclass_of($type->getName(), ServiceBase::class)) {
                yield $property->name => [new \ReflectionClass($type->getName())];
            }
        }
    }

    /** @param \ReflectionClass<ServiceBase> $client */
    #[DataProvider('clients')]
    public function test_an_interface_declares_everything_its_client_has(\ReflectionClass $client): void
    {
        $interfaces = array_values($client->getInterfaces());
        self::assertCount(1, $interfaces);

        // A static helper is called on the class by name, so an interface adds nothing to it.
        $own = array_filter(
            $client->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn (\ReflectionMethod $method): bool => $method->class === $client->name && ! $method->isStatic()
        );

        self::assertSame(self::signatures($own), self::signatures($interfaces[0]->getMethods()));
    }

    /**
     * @param array<\ReflectionMethod> $methods
     *
     * @return array<string, string> each name with its parameters, their types and defaults
     */
    private static function signatures(array $methods): array
    {
        $signatures = [];

        foreach ($methods as $method) {
            $signatures[$method->name] = implode("\n", array_map(strval(...), $method->getParameters()));
        }

        ksort($signatures);

        return $signatures;
    }
}
