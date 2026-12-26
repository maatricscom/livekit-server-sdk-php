<?php

declare(strict_types=1);

namespace LiveKit\Http;

use Google\Protobuf\Internal\Message;
use LiveKit\Enums\WireFormat;
use LiveKit\Exceptions\ConfigurationException;
use LiveKit\Exceptions\SipCallError;
use LiveKit\Exceptions\TwirpErrorCode;
use LiveKit\Exceptions\TwirpException;
use LiveKit\Options\ClientOptions;
use LiveKit\ProtocolVersion;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The only component in this SDK that performs HTTP.
 *
 * Twirp is a thin protocol: POST {host}{prefix}/livekit.{Service}/{Method} with
 * the serialized request as the body. Errors always come back as a JSON
 * {code, msg, meta} envelope, even when the request was binary protobuf.
 *
 * A request may be attempted against more than one host: see Failover for when
 * that happens and why it is restricted to LiveKit Cloud domains.
 */
final readonly class TwirpClient
{
    /** The release this is, sent in the User-Agent. ToolingConfigTest holds it to CHANGELOG.md. */
    public const string VERSION = '0.4.0';

    public const string REQUEST_ID_HEADER = 'X-Livekit-Request-Id';

    public const string USER_AGENT_PREFIX = 'livekit-server-sdk-php/';

    /**
     * How much longer than LiveKit's deadline a request is waited for. That deadline starts
     * when the request arrives, and what LiveKit says when it is over still has to travel
     * back. It is worth waiting for: a SIP status, or an error that says what went wrong.
     */
    public const int ANSWER_MARGIN_SECONDS = 2;

    /**
     * A longer timeout is waited for as if it were this, a day. No request stays open for one,
     * and PHP_INT_MAX, for somebody who means forever, is more than an HTTP client can count.
     */
    private const int LONGEST_TIMEOUT_SECONDS = 86_400;

    /** Origin-rooted, never relative to the configured host's path. */
    private const string REGIONS_PATH = '/settings/regions';

    private string $host;

    private ClientInterface $httpClient;

    private RequestFactoryInterface $requestFactory;

    private StreamFactoryInterface $streamFactory;

    private RegionCache $regionCache;

    public function __construct(
        string $host,
        private ClientOptions $options = new ClientOptions(),
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?RegionCache $regionCache = null,
    ) {
        $this->host = self::normalizeHost($host);
        $this->httpClient = HttpClientResolver::client($httpClient);
        $this->requestFactory = HttpClientResolver::requestFactory($requestFactory);
        $this->streamFactory = HttpClientResolver::streamFactory($streamFactory);
        // Shared by default so the five clients behind one LiveKitAPI discover the
        // project's regions once between them rather than once each.
        $this->regionCache = $regionCache ?? RegionCache::shared();
    }

    /**
     * Identifies both the SDK and the protocol revision its generated classes came
     * from. The protocol part is what tells you whether a missing field is a bug or
     * simply newer than the tree this package was built against — it shows up in
     * LiveKit's server logs and in any bug report that pastes the request.
     */
    public static function userAgent(): string
    {
        return sprintf('%s%s (protocol %s)', self::USER_AGENT_PREFIX, self::VERSION, ProtocolVersion::TAG);
    }

    /**
     * @template T of Message
     *
     * @param class-string<T> $responseClass
     * @param int|null        $timeoutSeconds   Overrides ClientOptions::$requestTimeout for this call
     * @param bool            $replayable       Whether failover may send this again at all. False for a
     *                                          call that may have done its work even though LiveKit
     *                                          reported that it failed.
     * @param bool            $replayUnanswered Whether it may when no answer came back from LiveKit.
     *                                          False for a call that rings a telephone.
     * @param int|null        $waitSeconds      How long to wait for the answer to a call that gives
     *                                          LiveKit no deadline; null is for as long as it takes.
     *                                          With a deadline, the wait ends a little after that.
     *                                          Either way it takes a TimeLimitedClient to end it.
     *
     * @return T
     */
    public function request(
        string $service,
        string $method,
        Message $request,
        string $responseClass,
        #[\SensitiveParameter] string $jwt,
        ?int $timeoutSeconds = null,
        bool $replayable = true,
        bool $replayUnanswered = true,
        ?int $waitSeconds = null,
    ): Message {
        $path = sprintf('%s/livekit.%s/%s', $this->options->prefix, $service, $method);

        $body = $this->options->wireFormat === WireFormat::Json
            ? $request->serializeToJsonString()
            : $request->serializeToString();

        $timeout = $timeoutSeconds ?? $this->options->requestTimeout;
        $limit = $timeout > 0
            ? min($timeout, self::LONGEST_TIMEOUT_SECONDS) + self::ANSWER_MARGIN_SECONDS
            : $waitSeconds;

        // One id for the whole call, reused by every attempt. A retry is the same
        // request sent again, so regenerating the id here would present it to the
        // server as a new one and defeat server-side deduplication.
        $requestId = self::requestId();
        $jwtHeader = 'Bearer ' . $jwt;

        // Some calls get one attempt, because even a failure LiveKit reports does not mean
        // that nothing happened. A performRpc() whose method ran and threw comes back as a
        // 500, and so does a transfer the provider accepted and then stopped reporting on.
        $maxAttempts = $replayable
            ? Failover::attempts(
                $this->options->failover,
                Failover::hostnameOf($this->host),
                $this->options->failoverForce,
                $timeout,
            )
            : 1;

        $current = $this->host;
        $attempted = [Failover::hostKey($this->host) => true];
        /** @var list<string>|null $regions */
        $regions = null;

        $attempt = 0;
        $pinRedirects = 0;

        // Asked once: may this call's token travel to a host we learn at runtime?
        // Both the failover retry and the region-pin redirect need the answer, and
        // the pin redirect needs it even when failover is switched off.
        $mayRedirect = Failover::allowsRedirect(Failover::hostnameOf($this->host), $this->options->failoverForce);

        while (true) {
            $uri = $current . $path;

            // Rebuilt per attempt rather than reused: a body stream that has been
            // read once is not guaranteed to rewind, and PSR-18 says nothing about
            // whether a client leaves it rewound.
            $httpRequest = $this->buildRequest($uri, $body, $jwtHeader, $requestId, $timeout);

            $response = null;
            $responseBody = '';
            $transportError = null;

            try {
                $response = $this->send($httpRequest, $limit);
            } catch (ClientExceptionInterface $e) {
                $transportError = $e;
            }

            // A client may return at the headers and fetch the body while it is read, as
            // Symfony's does. So the connection can break here, or the time run out, and
            // that is no different from its happening a moment earlier.
            try {
                $responseBody = $response === null ? '' : self::read($response);
            } catch (\RuntimeException $e) {
                $response = null;
                $transportError = $e;
            }

            $error = null;

            if ($response !== null) {
                $status = $response->getStatusCode();

                if ($status >= 200 && $status < 300) {
                    return $this->decode($response, $responseBody, $responseClass, $uri);
                }

                // A region pin is a redirect, not a failure: the project is pinned
                // to regions this one is not among, and the request was turned away
                // before it was served. Handled before the error is built, because
                // the body is the middleware's plain text rather than a Twirp
                // envelope -- there is no error here to report, only somewhere else
                // to go.
                if ($status === Failover::REGION_PIN_STATUS
                    && $mayRedirect
                    && $pinRedirects < Failover::MAX_PIN_REDIRECTS
                ) {
                    // The 451 names no destination. A pinned project's
                    // /settings/regions lists only the regions it is allowed, so
                    // rediscovering is what turns the rejection into a destination
                    // -- and anything cached from before the pin took effect is
                    // wrong by definition, hence the forced refresh.
                    $regions = $this->discoverRegions($jwtHeader, $requestId, refresh: true);
                    $next = Failover::pickNext($regions, $attempted, $this->options->failoverForce);

                    if ($next !== null) {
                        ++$pinRedirects;
                        $attempted[Failover::hostKey($next)] = true;
                        $current = $next;

                        // No backoff. Nothing failed and nothing is overloaded; the
                        // server answered immediately and deterministically.
                        continue;
                    }
                }

                $error = self::errorFromResponse($response, $responseBody);
            }

            // A transport error or a 5xx may be this region's problem; a 4xx is the
            // request's, and replaying it elsewhere would only repeat the answer.
            //
            // A SipCallError is the exception, and a deliberate divergence from the
            // Node SDK, which retries it. SIP status metadata means the call reached
            // the far end and the far end answered -- busy, declined, no answer. That
            // is not a region being unhealthy, so another region cannot give a better
            // answer; it would just dial the number a second time, ring a real phone
            // again, and bill for it. LiveKit returns these as HTTP 500, so nothing
            // but the metadata distinguishes them from a genuine server fault.
            $retryable = $transportError !== null
                || ($error !== null && $error->getHttpStatus() >= 500 && !$error instanceof SipCallError);

            // A timeout, whether the HTTP client's own or that of a gateway in between, does
            // not say whether the request arrived, and the phone it was to ring may be
            // ringing. A 5xx from LiveKit does say: once it has dialled it answers with a
            // code that is not retried, so that an SDK with failover does not place the call
            // a second time (livekit/sip#736).
            if (!$replayUnanswered
                && ($transportError !== null || isset($error?->getMeta()[TwirpErrorCode::META_FROM_INTERMEDIARY]))
            ) {
                $retryable = false;
            }

            $next = null;

            if ($retryable && $attempt + 1 < $maxAttempts) {
                // ??= on purpose: under a pin, $regions already holds the allowed
                // list, and those are the only regions that will answer at all.
                $regions ??= $this->discoverRegions($jwtHeader, $requestId);
                $next = Failover::pickNext($regions, $attempted, $this->options->failoverForce);
            }

            if ($next === null) {
                if ($error !== null) {
                    throw $error;
                }

                /** @var ClientExceptionInterface|\RuntimeException $transportError */
                throw new TwirpException(
                    sprintf('The request to %s failed: %s', $uri, $transportError->getMessage()),
                    TwirpErrorCode::UNAVAILABLE,
                    0,
                    [],
                    $transportError,
                );
            }

            usleep(Failover::backoffMicroseconds($attempt, $this->options->failoverBackoffMs));

            ++$attempt;
            $attempted[Failover::hostKey($next)] = true;
            $current = $next;
        }
    }

    /**
     * Builds one attempt. Only the URI differs between attempts; everything else,
     * the request id included, is identical.
     */
    private function buildRequest(
        string $uri,
        string $body,
        #[\SensitiveParameter] string $jwtHeader,
        string $requestId,
        int $timeoutSeconds,
    ): RequestInterface {
        $httpRequest = $this->requestFactory->createRequest('POST', $uri)
            ->withHeader('Content-Type', $this->options->wireFormat->contentType())
            ->withHeader('Accept', $this->options->wireFormat->contentType())
            ->withHeader('Authorization', $jwtHeader)
            ->withHeader('User-Agent', self::userAgent())
            ->withHeader(self::REQUEST_ID_HEADER, $requestId)
            ->withBody($this->streamFactory->createStream($body));

        // Only a positive deadline says anything. Zero would tell the server it has
        // no time at all, and a negative one is not a deadline; either way, saying
        // nothing and letting the server apply its own is the honest request.
        return $timeoutSeconds > 0
            ? $httpRequest->withHeader('X-Twirp-Timeout-Ms', (string) ($timeoutSeconds * 1000))
            : $httpRequest;
    }

    /**
     * Sends one request and stops waiting after $limit seconds, on a client that can be told
     * to. One the application passed in cannot, and has the timeout it was given.
     */
    private function send(#[\SensitiveParameter] RequestInterface $request, ?int $limit): ResponseInterface
    {
        return $limit !== null && $this->httpClient instanceof TimeLimitedClient
            ? $this->httpClient->sendWithin($request, $limit)
            : $this->httpClient->sendRequest($request);
    }

    /**
     * The whole body of an answer, or a RuntimeException.
     *
     * Not a cast to string, which PSR-7 does not let throw. When a body breaks off, some
     * implementations return the part that arrived and only have PHP raise a warning, and
     * half a list decodes into a list with nothing to show that it is half of one.
     */
    private static function read(ResponseInterface $response): string
    {
        $body = $response->getBody();

        set_error_handler(
            static function (int $severity, string $message): never {
                throw new \RuntimeException($message);
            },
            // What a failing read raises: PHP a notice or a warning, Symfony a warning of its
            // own. A deprecation is not a failing read.
            E_NOTICE | E_WARNING | E_USER_WARNING,
        );

        try {
            if ($body->isSeekable()) {
                $body->rewind();
            }

            return $body->getContents();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @template T of Message
     *
     * @param class-string<T> $responseClass
     *
     * @return T
     */
    private function decode(
        ResponseInterface $response,
        string $responseBody,
        string $responseClass,
        string $uri,
    ): Message {
        $message = new $responseClass();
        $expected = $this->options->wireFormat->contentType();

        if ($this->options->wireFormat === WireFormat::Json) {
            // A 204, or a proxy that strips the body, leaves nothing to decode.
            // Binary mode yields an all-defaults message for empty input, so match
            // that rather than throwing for a response the server considered a success.
            if (trim($responseBody) !== '') {
                try {
                    // The second argument is ignore_unknown. Without it, any field
                    // LiveKit adds to a response throws and breaks the SDK.
                    $message->mergeFromJsonString($responseBody, true);
                } catch (\Throwable $e) {
                    throw new TwirpException(
                        sprintf(
                            'Could not decode the JSON response from %s: %s%s',
                            $uri,
                            $e->getMessage(),
                            self::contentTypeNote($response, $expected),
                        ),
                        TwirpErrorCode::INTERNAL,
                        $response->getStatusCode(),
                        [],
                        $e,
                    );
                }
            }
        } else {
            try {
                $message->mergeFromString($responseBody);
            } catch (\Throwable $e) {
                // The protobuf runtime throws GPBDecodeException, which is not one
                // of ours. Letting it out would break the promise that everything
                // this SDK throws is a LiveKitException -- and this is the default
                // wire format, so it is the likeliest path, not an exotic one.
                throw new TwirpException(
                    sprintf(
                        'Could not decode the protobuf response from %s: %s%s',
                        $uri,
                        $e->getMessage(),
                        self::contentTypeNote($response, $expected),
                    ),
                    'internal',
                    $response->getStatusCode(),
                    [],
                    $e,
                );
            }
        }

        return $message;
    }

    /**
     * Asks the host which regions it can offer, for a retry.
     *
     * Best-effort by design: this runs only when a request has already failed, so
     * a discovery that fails too must not replace the original error with its own.
     * Anything short of a usable list returns empty, which makes the caller throw
     * the failure the user actually cares about.
     *
     * The response is cached per host for the lifetime Cache-Control allows;
     * $refresh discards that entry first, for a caller that knows it is stale.
     *
     * @return list<string>
     */
    private function discoverRegions(
        #[\SensitiveParameter] string $jwtHeader,
        string $requestId,
        bool $refresh = false,
    ): array {
        $origin = Failover::origin($this->host);

        if ($origin === null) {
            return [];
        }

        $hostKey = Failover::hostKey($origin);

        if ($refresh) {
            // Dropped rather than merely bypassed, so a later call in this process
            // does not go on using a list the server has already contradicted.
            $this->regionCache->forget($hostKey);
        } else {
            $cached = $this->regionCache->get($hostKey);

            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            // Only the headers that identify the caller are forwarded. Content-Type
            // and Accept describe the Twirp body and would be wrong here; this
            // endpoint is plain JSON.
            $response = $this->send(
                $this->requestFactory->createRequest('GET', $origin . self::REGIONS_PATH)
                    ->withHeader('Authorization', $jwtHeader)
                    ->withHeader('User-Agent', self::userAgent())
                    ->withHeader(self::REQUEST_ID_HEADER, $requestId)
                    ->withHeader('Accept', 'application/json'),
                Failover::DISCOVERY_TIMEOUT_SECONDS,
            );
            $body = self::read($response);
        } catch (\Throwable) {
            // Deliberately broader than ClientExceptionInterface. Discovery runs only
            // after a request has already failed, and its single job is to produce
            // fallback hosts or none. Letting anything escape here would replace the
            // error the caller needs to see with one from the recovery attempt.
            return [];
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            return [];
        }

        $urls = self::regionUrls($body);

        $this->regionCache->put($hostKey, $urls, Failover::parseMaxAge($response->getHeaderLine('Cache-Control')));

        return $urls;
    }

    /**
     * Explains a decode failure when the server answered in the other encoding.
     *
     * The Twirp spec says a response's Content-Type must match the request's, so a
     * mismatch is the likeliest reason a body will not parse — usually a gateway
     * that rewrote the response, or a prefix that reached something other than the
     * Twirp handler. Said plainly here, because "could not decode" on its own sends
     * people looking at their own message definitions.
     *
     * Only ever added to a message that is already an error; the happy path never
     * looks at the header, so a server that omits it or spells it with a charset
     * costs nothing.
     */
    private static function contentTypeNote(ResponseInterface $response, string $expected): string
    {
        $actual = $response->getHeaderLine('Content-Type');

        if ($actual === '' || str_contains(strtolower($actual), strtolower($expected))) {
            return '';
        }

        return sprintf(' (the response was %s, but %s was requested)', $actual, $expected);
    }

    /**
     * Pulls the region URLs out of a /settings/regions payload, tolerating anything
     * unexpected in it. This body is the reason failover is restricted to LiveKit
     * Cloud hosts: every URL here becomes a candidate to receive the caller's token.
     *
     * @return list<string>
     */
    private static function regionUrls(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!is_array($decoded) || !isset($decoded['regions']) || !is_array($decoded['regions'])) {
            return [];
        }

        $urls = [];

        foreach ($decoded['regions'] as $region) {
            if (is_array($region) && isset($region['url']) && is_string($region['url']) && $region['url'] !== '') {
                $urls[] = $region['url'];
            }
        }

        return $urls;
    }

    /**
     * Turns a Twirp error envelope into the most specific exception it fits.
     *
     * The SIP-aware subclass is chosen here, from the payload, rather than by the
     * caller naming an exception class. Only CreateSIPParticipant and
     * TransferSIPParticipant ever produce SIP status metadata, but this is the one
     * place that parses the envelope, so this is where the decision belongs — and
     * a caller can never accidentally ask for the wrong class.
     */
    private static function errorFromResponse(ResponseInterface $response, string $responseBody): TwirpException
    {
        $status = $response->getStatusCode();

        // A redirect is never the Twirp service answering -- Twirp only speaks POST
        // -- so where it points is the useful part, not the body.
        $location = $status >= 300 && $status <= 399 ? $response->getHeaderLine('Location') : null;

        $exception = TwirpException::fromResponse($status, $responseBody, $location);
        $meta = $exception->getMeta();

        if (isset($meta['sip_status_code']) || isset($meta['sip_status'])) {
            // Built from the fields $exception already parsed out of $body, rather
            // than parsing the same JSON envelope again via SipCallError::fromResponse().
            // Equivalent result -- SipCallError adds no parsing of its own, only the
            // getters above -- without decoding $body twice.
            return new SipCallError($exception->getMessage(), $exception->getTwirpCode(), $status, $meta);
        }

        return $exception;
    }

    /**
     * LiveKit accepts ws:// and wss:// hosts for convenience because that is what
     * client SDKs are configured with; the HTTP API lives on the same origin.
     *
     * A path on the host is kept for the request itself but not carried onto a
     * failover replay, which is built from the origin a region list advertises.
     * Failover only engages for LiveKit Cloud, where a project host has no path,
     * so the two cannot meet in practice -- noted here rather than guarded.
     */
    private static function normalizeHost(string $host): string
    {
        $host = trim($host);

        if ($host === '') {
            throw ConfigurationException::missingHost();
        }

        if (str_starts_with($host, 'wss://')) {
            $host = 'https://' . substr($host, 6);
        } elseif (str_starts_with($host, 'ws://')) {
            $host = 'http://' . substr($host, 5);
        }

        $host = rtrim($host, '/');

        // Both halves matter. Without a host, "https://" survives and every request
        // goes to a nonsense URI. Without a scheme, "localhost:7880" parses as a
        // host and a port -- and then the request is sent with "localhost" as its
        // scheme. Either way the failure lands far from its cause.
        $scheme = strtolower((string) parse_url($host, PHP_URL_SCHEME));

        if (Failover::hostnameOf($host) === '' || !in_array($scheme, ['http', 'https'], true)) {
            throw ConfigurationException::invalidHost($host);
        }

        return $host;
    }

    /**
     * A UUID v4 for X-Livekit-Request-Id. No dependency needed for an opaque id.
     */
    private static function requestId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
