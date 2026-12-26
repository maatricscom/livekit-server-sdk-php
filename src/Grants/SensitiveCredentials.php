<?php

declare(strict_types=1);

namespace LiveKit\Grants;

use LiveKit\Proto\AutoTrackEgress;
use LiveKit\Proto\EncodedFileOutput;
use LiveKit\Proto\ImageOutput;
use LiveKit\Proto\ParticipantEgressConfig;
use LiveKit\Proto\ProxyConfig;
use LiveKit\Proto\RoomConfiguration;
use LiveKit\Proto\SegmentedFileOutput;
use LiveKit\Proto\StartEgressRequest;
use LiveKit\Proto\StorageConfig;
use LiveKit\Proto\TrackEgressConfig;

/**
 * Finds storage credentials hiding in a room configuration.
 *
 * A room configuration travels inside an access token, and an access token is
 * handed to a client. Anyone holding it can read it: a JWT is signed, not
 * encrypted. So an egress configuration carrying an S3 secret, a GCP service
 * account, an Azure account key or a stream key does not stay on the server —
 * it is published to whoever the token was minted for.
 *
 * LiveKit's own Go SDK refuses to sign such a token unless the caller opts in.
 * This is that check, and it looks in more places, because Go's lets four things
 * through:
 *
 *   - everything in the v2 configurations, `room_egress`, `participant_egress` and
 *     `track_egress`, which it does not open;
 *   - a room's image outputs, which it walks without a case for them;
 *   - the deprecated singular `output` of a room composite request, which takes the
 *     same objects as the arrays that replaced it;
 *   - every credential but the main secret of an upload: a session token, the
 *     external id of an assumed role, a proxy password.
 *
 * All of them leak the same way. Being stricter can only refuse a token that would
 * have published a credential, and the opt-out is there for anyone who means to.
 */
final class SensitiveCredentials
{
    /** Whether $config carries anything that must not be handed to a token holder. */
    public static function presentIn(?RoomConfiguration $config): bool
    {
        $egress = $config?->getEgress();

        if ($egress === null) {
            return false;
        }

        $participant = $egress->getParticipant();

        if ($participant !== null
            && (self::inOutputs($participant->getFileOutputs()) || self::inOutputs($participant->getSegmentOutputs()))
        ) {
            return true;
        }

        $room = $egress->getRoom();

        if ($room !== null) {
            // A stream output carries the stream key itself, so there is no field to
            // inspect: its presence is the problem.
            if (count($room->getStreamOutputs()) > 0 || $room->getStream() !== null) {
                return true;
            }

            if (self::inOutputs($room->getFileOutputs())
                || self::inOutputs($room->getSegmentOutputs())
                || self::inOutputs($room->getImageOutputs())
                || self::inOutput($room->getFile())
                || self::inOutput($room->getSegments())
            ) {
                return true;
            }
        }

        return self::inOutput($egress->getTracks())
            || self::inV2Config($egress->getRoomEgress())
            || self::inV2Config($egress->getParticipantEgress())
            || self::inV2Config($egress->getTrackEgress());
    }

    /**
     * The three differ in what they record, not in where it goes: one storage for the
     * whole request, and any output can bring its own.
     */
    private static function inV2Config(StartEgressRequest|ParticipantEgressConfig|TrackEgressConfig|null $config): bool
    {
        if ($config === null) {
            return false;
        }

        foreach ($config->getOutputs() as $output) {
            if ($output->hasStream()
                || self::inOutput($output->getStorage())
                || self::inOutput($output->getSegments())
                || self::inOutput($output->getImages())
            ) {
                return true;
            }
        }

        return self::inOutput($config->getStorage());
    }

    /** @param iterable<mixed> $outputs */
    private static function inOutputs(iterable $outputs): bool
    {
        foreach ($outputs as $output) {
            if (self::inOutput($output)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The upload destination is a oneof, and only one branch can be set. Each
     * carries its secret under a different name, which is why this cannot be one
     * lookup.
     */
    private static function inOutput(mixed $output): bool
    {
        if (!$output instanceof EncodedFileOutput
            && !$output instanceof SegmentedFileOutput
            && !$output instanceof AutoTrackEgress
            && !$output instanceof ImageOutput
            && !$output instanceof StorageConfig
        ) {
            return false;
        }

        $s3 = $output->getS3();
        $gcp = $output->getGcp();

        return ($s3?->getSecret() ?? '') !== ''
            || ($s3?->getSessionToken() ?? '') !== ''
            || ($s3?->getAssumeRoleExternalId() ?? '') !== ''
            || ($gcp?->getCredentials() ?? '') !== ''
            || ($output->getAzure()?->getAccountKey() ?? '') !== ''
            || ($output->getAliOSS()?->getSecret() ?? '') !== ''
            || self::inProxy($s3?->getProxy())
            || self::inProxy($gcp?->getProxy());
    }

    /** A proxy takes its password in a field of its own or inside the URL. */
    private static function inProxy(?ProxyConfig $proxy): bool
    {
        return $proxy !== null
            && ($proxy->getPassword() !== '' || (string) parse_url($proxy->getUrl(), PHP_URL_PASS) !== '');
    }
}
