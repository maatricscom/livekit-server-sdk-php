<?php

declare(strict_types=1);

namespace LiveKit\Tests\Support;

use Http\Discovery\ClassDiscovery;
use Http\Discovery\Strategy\DiscoveryStrategy;
use Psr\Http\Client\ClientInterface;

/**
 * Has php-http/discovery find the HTTP client a test built, so that the test can see what
 * happens to a client nobody passed in.
 */
final class FixedClientStrategy implements DiscoveryStrategy
{
    private static ?ClientInterface $client = null;

    /**
     * @param string $type
     *
     * @return list<array{class: \Closure(): ?ClientInterface}>
     */
    public static function getCandidates($type): array
    {
        return $type === ClientInterface::class ? [['class' => static fn (): ?ClientInterface => self::$client]] : [];
    }

    /**
     * Runs $body while $client is the one discovery finds.
     *
     * @template T
     *
     * @param \Closure(): T $body
     *
     * @return T
     */
    public static function finding(ClientInterface $client, \Closure $body): mixed
    {
        $strategies = [...ClassDiscovery::getStrategies()];
        self::$client = $client;
        ClassDiscovery::setStrategies([self::class, ...$strategies]);

        try {
            return $body();
        } finally {
            self::$client = null;
            ClassDiscovery::setStrategies($strategies);
        }
    }
}
