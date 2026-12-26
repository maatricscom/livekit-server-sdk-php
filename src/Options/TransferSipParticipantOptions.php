<?php

declare(strict_types=1);

namespace LiveKit\Options;

/**
 * Options for SipClient::transferSipParticipant().
 *
 * Maps onto livekit.TransferSIPParticipantRequest.
 */
final readonly class TransferSipParticipantOptions
{
    /**
     * @param bool|null                  $playDialtone   deprecated upstream in favour of $dialtone; true plays the ETSI
     *                                                   tone. A LiveKit built from a protocol before v1.53.2 knows only
     *                                                   this one, so set both to get a tone out of either
     * @param array<string, string>|null $headers        added to the REFER SIP request
     * @param int|null                   $ringingTimeout seconds the transfer destination has to answer
     * @param int|null                   $timeout        HTTP request timeout in seconds. NOT a proto field: it is a
     *                                                   transport-level knob. See SipClient::dialRequestTimeout().
     * @param int|null                   $dialtone       a LiveKit\Proto\SIPDialtone constant: what the SIP participant
     *                                                   hears while being transferred. Wins over $playDialtone when both
     *                                                   are set, SIP_DIALTONE_DISABLED included
     */
    public function __construct(
        public ?bool $playDialtone = null,
        public ?array $headers = null,
        public ?int $ringingTimeout = null,
        public ?int $timeout = null,
        public ?int $dialtone = null,
    ) {
    }
}
