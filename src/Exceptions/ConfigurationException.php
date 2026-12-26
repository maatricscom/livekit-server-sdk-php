<?php

declare(strict_types=1);

namespace LiveKit\Exceptions;

final class ConfigurationException extends \InvalidArgumentException implements LiveKitException
{
    public static function missingCredentials(): self
    {
        return new self(
            'LiveKit credentials are required: either an API key and secret, or a pre-signed '
            . 'token (ClientOptions::$token). Pass them to the constructor, or set '
            . 'LIVEKIT_API_KEY and LIVEKIT_API_SECRET, or LIVEKIT_TOKEN, in the environment. '
            . 'Note that the environment is read only when nothing was passed in at all: an '
            . 'API key given to the constructor is not completed with a secret from the '
            . 'environment.'
        );
    }

    /**
     * @param class-string  $enum
     * @param list<string>  $known
     */
    public static function unknownEnumValue(string $field, int $value, string $enum, array $known): self
    {
        return new self(sprintf(
            '%d is not a value of %s, which is what $%s expects. Valid constants: %s. '
            . 'The generated setters accept any integer, so an unchecked one is encoded '
            . 'and sent, and only the server ever sees that it makes no sense.',
            $value,
            $enum,
            $field,
            implode(', ', $known)
        ));
    }

    /** @param list<string> $known */
    public static function unknownTrackSource(string $source, array $known): self
    {
        return new self(sprintf(
            '"%s" is not a track source LiveKit knows. Use one of: %s. The server maps an '
            . 'unrecognised source to UNKNOWN rather than rejecting it, so an unchecked typo '
            . 'would mint a token that silently grants nothing.',
            $source,
            implode(', ', $known)
        ));
    }

    /** @param list<string> $known */
    public static function unknownSensitivityClass(string $class, array $known): self
    {
        return new self(sprintf(
            '"%s" is not a class of sensitive data LiveKit reads in a token. Use one of: %s. An '
            . 'unrecognised class is ignored rather than rejected, so an unchecked one would mint a '
            . 'token whose holder is never sent the data.',
            $class,
            implode(', ', $known)
        ));
    }

    public static function sensitiveCredentialsInRoomConfig(): self
    {
        return new self(
            'The room configuration on this token carries storage credentials or a stream key. '
            . 'A JWT is signed, not encrypted, so everything in it is readable by whoever holds '
            . 'the token — these would be published to that participant. Remove them, or call '
            . 'AccessToken::allowSensitiveCredentials() if the token really does stay private.'
        );
    }

    /**
     * LiveKit reads a blank name as no restriction, so a setting that is missing would turn
     * a token for one agent into a token for all of them.
     */
    public static function blankAgentScope(string $name): self
    {
        return new self(sprintf(
            'AgentEndpointGrant has a blank %1$s, which LiveKit reads as no restriction at all. '
            . 'Name the one this token is for, or leave %1$s out if it is for every one.',
            $name
        ));
    }

    public static function missingHost(): self
    {
        return new self(
            'A LiveKit host is required. Pass it to the constructor, '
            . 'or set the LIVEKIT_URL environment variable.'
        );
    }

    /**
     * Raised for a host that was given but cannot address a server, which is a
     * different mistake from not giving one at all and deserves to say so.
     */
    public static function invalidHost(string $host): self
    {
        return new self(sprintf(
            'The LiveKit host "%s" is not a usable URL. It needs a scheme and a host, '
            . 'as in https://my-project.livekit.cloud — ws:// and wss:// are accepted too '
            . 'and are rewritten to http(s), since the HTTP API lives on the same origin.',
            $host
        ));
    }

    /**
     * firebase/php-jwt v7 rejects HMAC keys shorter than 32 bytes with a bare
     * DomainException. We surface that as an SDK error naming the requirement.
     */
    public static function secretTooShort(int $length): self
    {
        return new self(sprintf(
            'The LiveKit API secret must be at least 32 bytes for HS256 signing; got %d. '
            . 'Use the real secret from your LiveKit project rather than a placeholder.',
            $length
        ));
    }

    public static function noHttpClient(\Throwable $previous): self
    {
        return new self(
            'No PSR-18 HTTP client could be discovered. Install one (for example '
            . 'guzzlehttp/guzzle or symfony/http-client) or pass a client explicitly '
            . 'to the service client constructor.',
            0,
            $previous
        );
    }

    public static function noHttpFactory(\Throwable $previous): self
    {
        return new self(
            'No PSR-17 HTTP factory could be discovered. Install one (for example '
            . 'nyholm/psr7 or guzzlehttp/psr7) or pass request and stream factories '
            . 'explicitly to the service client constructor.',
            0,
            $previous
        );
    }
}
