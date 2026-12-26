<?php

declare(strict_types=1);

namespace LiveKit\Grants;

use LiveKit\Enums\ProtoEnum;
use LiveKit\Exceptions\ConfigurationException;
use LiveKit\Proto\SensitivityClass;
use LiveKit\Proto\TrackSource;

/**
 * The `video` claim of a LiveKit access token.
 *
 * Field names and JSON keys mirror auth/grants.go in livekit/protocol.
 *
 * Six fields are nullable on purpose. They are *bool in Go, so they carry three
 * states: unset (the server applies its default), explicitly true, explicitly
 * false. Serializing them with any kind of truthiness filter would drop an
 * explicit `false` and silently grant the permission it was meant to deny.
 */
final readonly class VideoGrant
{
    /**
     * @param list<string|int>|null $canPublishSources Track sources this participant may publish, which
     *                                                  supersedes $canPublish when set. Either the names
     *                                                  — camera, microphone, screen_share,
     *                                                  screen_share_audio — or LiveKit\Proto\TrackSource
     *                                                  constants. Validated on serialization.
     * @param list<string|int>|null $canReceiveSensitiveData Classes of sensitive data this participant may
     *                                                       receive; none when left out. Either the names
     *                                                       — call_input, for what a caller keys in during
     *                                                       a SipClient::startSipSensitiveInput() — or
     *                                                       LiveKit\Proto\SensitivityClass constants.
     *                                                       Validated on serialization. LiveKit Cloud only.
     */
    public function __construct(
        public bool $roomCreate = false,
        public bool $roomList = false,
        public bool $roomRecord = false,
        public bool $roomAdmin = false,
        public bool $roomJoin = false,
        public ?string $room = null,
        public ?bool $canPublish = null,
        public ?bool $canSubscribe = null,
        public ?bool $canPublishData = null,
        public ?array $canPublishSources = null,
        public ?bool $canUpdateOwnMetadata = null,
        public bool $ingressAdmin = false,
        public bool $hidden = false,
        public bool $recorder = false,
        public bool $agent = false,
        public ?bool $canSubscribeMetrics = null,
        public ?bool $canManageAgentSession = null,
        public ?string $destinationRoom = null,
        public ?array $canReceiveSensitiveData = null,
    ) {
    }

    /**
     * Normalizes one track source to the name LiveKit expects.
     *
     * The server does TrackSource_value[strings.ToUpper(s)] and falls back to
     * UNKNOWN, which is the failure worth preventing here: a typo like
     * "screenshare" is not rejected anywhere, it simply grants nothing, and the
     * participant discovers it when publishing fails for no stated reason.
     *
     * The accepted set comes from the generated enum rather than a list written
     * here, so it follows the pinned protocol instead of drifting from it.
     */
    private static function trackSource(string|int $source): string
    {
        // TrackSource::name() throws for a value the enum does not define, and that
        // exception is the protobuf runtime's, not ours.
        try {
            $name = is_int($source) ? TrackSource::name($source) : strtoupper($source);
        } catch (\Throwable) {
            $name = null;
        }

        $known = ProtoEnum::names(TrackSource::class);

        if (!is_string($name) || !isset($known[$name]) || $name === 'UNKNOWN') {
            throw ConfigurationException::unknownTrackSource(
                is_int($source) ? (string) $source : $source,
                array_map(strtolower(...), array_keys(array_diff_key($known, ['UNKNOWN' => 0])))
            );
        }

        return strtolower($name);
    }

    /**
     * Normalizes one sensitivity class to the name LiveKit reads in a token: lowercase, and
     * without the SC_ its constant starts with.
     *
     * Checked for the reason the track sources are. LiveKit takes any other name for no
     * class at all, SC_CALL_INPUT included, and the participant is just never sent the data.
     */
    private static function sensitivityClass(string|int $class): string
    {
        $names = [];

        foreach (ProtoEnum::names(SensitivityClass::class) as $constant => $value) {
            if ($value !== SensitivityClass::SC_NONE) {
                $names[$value] = strtolower(substr($constant, strlen('SC_')));
            }
        }

        $name = is_int($class) ? $names[$class] ?? null : strtolower($class);

        if ($name === null || !in_array($name, $names, true)) {
            throw ConfigurationException::unknownSensitivityClass((string) $class, array_values($names));
        }

        return $name;
    }

    /**
     * @return array<string, bool|string|list<string>>
     */
    public function toArray(): array
    {
        $grant = [];

        // Plain bools use omitempty semantics: present only when true.
        foreach ([
            'roomCreate' => $this->roomCreate,
            'roomList' => $this->roomList,
            'roomRecord' => $this->roomRecord,
            'roomAdmin' => $this->roomAdmin,
            'roomJoin' => $this->roomJoin,
        ] as $key => $value) {
            if ($value) {
                $grant[$key] = true;
            }
        }

        if ($this->room !== null && $this->room !== '') {
            $grant['room'] = $this->room;
        }

        // Tri-state fields: null omits, false emits false, true emits true.
        foreach ([
            'canPublish' => $this->canPublish,
            'canSubscribe' => $this->canSubscribe,
            'canPublishData' => $this->canPublishData,
        ] as $key => $value) {
            if ($value !== null) {
                $grant[$key] = $value;
            }
        }

        if ($this->canPublishSources !== null && $this->canPublishSources !== []) {
            $grant['canPublishSources'] = array_map(self::trackSource(...), array_values($this->canPublishSources));
        }

        if ($this->canUpdateOwnMetadata !== null) {
            $grant['canUpdateOwnMetadata'] = $this->canUpdateOwnMetadata;
        }

        foreach ([
            'ingressAdmin' => $this->ingressAdmin,
            'hidden' => $this->hidden,
            'recorder' => $this->recorder,
            'agent' => $this->agent,
        ] as $key => $value) {
            if ($value) {
                $grant[$key] = true;
            }
        }

        if ($this->canSubscribeMetrics !== null) {
            $grant['canSubscribeMetrics'] = $this->canSubscribeMetrics;
        }

        if ($this->canManageAgentSession !== null) {
            $grant['canManageAgentSession'] = $this->canManageAgentSession;
        }

        if ($this->canReceiveSensitiveData !== null && $this->canReceiveSensitiveData !== []) {
            $grant['canReceiveSensitiveData'] = array_map(self::sensitivityClass(...), array_values($this->canReceiveSensitiveData));
        }

        if ($this->destinationRoom !== null && $this->destinationRoom !== '') {
            $grant['destinationRoom'] = $this->destinationRoom;
        }

        return $grant;
    }
}
