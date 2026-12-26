# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.4.0] - 2026-12-26

**Breaking for implementors of two client interfaces.** `SipClientInterface` gains three methods, and
`EgressClientInterface::updateStream()` a fourth parameter. Every existing call stays as it is. A `match`
without a `default` needs an arm for each value its enum gained; `WebhookEventType` and `JobStatus` gained one.
If you pass in no HTTP client, a call to a server that does not answer now ends, and one that is answered with a
redirect fails on Symfony's client too. See *Changed* and *Security*.

The generated classes now come from `livekit/protocol` **v1.56.0**, up from v1.52.0. No class, method or field
was removed. One generated constant has a new value, `DataTrackExtensionID::DTEI_PARTICIPANT_SID`, which nothing
here sends.

### Security

- `AccessToken::toJwt()` refuses a credential in the three egress configurations v1.56.0 adds to a room
  configuration: `room_egress`, `participant_egress` and `track_egress`. They take the same storage secrets
  and stream URLs as the older three, and LiveKit's Go SDK does not check them.
- The Symfony HTTP client this package finds for itself no longer follows redirects. On a 307 or a 308 it sent
  the body of the request along, wherever it pointed, and that can hold a SIP password or a storage secret. The
  token stayed behind. The call throws a `TwirpException` that names the target instead, as it always has with
  Guzzle. A client you pass in is not touched: create Symfony's with `max_redirects` set to 0.

### Added

- Sensitive input on a SIP call, for a caller who has to key in a card number or a PIN. LiveKit Cloud only.
  `SipClient::startSipSensitiveInput()` silences the caller's voice and keeps their keypad digits from everyone
  whose token does not list `call_input` in the new `VideoGrant::$canReceiveSensitiveData`, until
  `stopSipSensitiveInput()`. `listSipSensitiveInputs()` returns the ones that are active. Failover never
  repeats a start: a second one would keep the caller silenced after the first was stopped.
- `dialtone` on `CreateSipParticipantOptions` and `TransferSipParticipantOptions`, a `SIPDialtone` constant. It
  plays the ringback of one country, or of the country being called, where `playDialtone` knows only the ETSI
  tone. When both are set `dialtone` wins, even as `SIP_DIALTONE_DISABLED`; the Node SDK lets
  `playDialtone: true` override that one.
- `AgentEndpointGrant`, `AgentThreadGrant` and `AgentDatabaseGrant`, for the claims `agentEndpoint`,
  `agentThread` and `agentDatabase`. Each has a method on `AccessToken`, `addAgentEndpointGrant()` and so on.
  A blank `agentName` or `deployment` is a `ConfigurationException`, because LiveKit reads it as every one.
- `updateStream()` takes `$addDestinations`, a list of `StreamDestination`: a stream URL and an id of your
  choice. The `StreamInfo` of the stream carries the id back, where its URL comes without the stream key.
- `ObservabilityGrant::$clientWrite`, which permits publishing the telemetry of a client SDK and nothing else.
- `WebhookEventType::AgentJobPending`, for the `agent_job_pending` event.

### Changed

- A server that never answers no longer holds the process. When you pass in no HTTP client, the one this package
  finds, Guzzle's or Symfony's, gives up on each request two seconds after LiveKit should have answered: 12
  seconds by default, or your `requestTimeout` and two. The call throws a `TwirpException` with the code
  `unavailable`, and failover treats it like any other transport error. Guzzle used to wait for as long as the
  connection stayed open. Calls that are meant to take long get longer: one that waits for a phone has the
  ringing timeout and four seconds, and `performRpc()` has `responseTimeoutMs` and fifteen, or 30 seconds when
  you pass none. A client you pass in is not touched, and `requestTimeout: 0` turns the limit off.
- On the same clients, the list of regions that is asked for after a failure gets two seconds, as in LiveKit's
  Node and Python SDKs.
- A webhook about a cancelled agent job says `JobStatus::JS_CANCELLED`. The older classes did not know that
  status and read it as `JS_PENDING`, a job still waiting to start.
- `playDialtone` is deprecated upstream in favour of `dialtone`. It still works. What is new is the silenced
  `E_USER_DEPRECATED` its generated setter raises, which an error handler that logs those will show.
- `AgentGrant::$databaseAdmin` was removed upstream in v1.54.1, so a LiveKit from then on ignores it. The
  option stays for one that is older.

### Fixed

- With Symfony's client, an answer that broke off after its headers came out as a plain `RuntimeException`, past
  a `catch (LiveKitException)` and past failover. With Diactoros or Slim for PSR-7 it was worse: the part that had
  arrived was taken for the whole, so a list could come back short with nothing to show for it. Both are a
  `TwirpException` now, and failover handles them.

## [0.3.1] - 2026-12-26

Fixes only, and three of them are about credentials, so this one is worth taking soon. The client interfaces
did not change. What an upgrade can bring to the surface is something that used to go through and should not
have: a token with no expiry, a credential in a room configuration, an egress enum that does not exist.

### Security

- `AccessToken::toJwt()` refuses a room configuration that carries a credential in the places it used to
  miss: the deprecated singular `file`, `stream` and `segments` of a room composite egress, an S3 session
  token or role external id, and a proxy password. Each of these was signed into the token, where whoever
  held it could read it. `allowSensitiveCredentials()` still opts out.
- `TokenVerifier` and `WebhookReceiver` refuse a token with no `exp` claim, which they used to accept
  forever. LiveKit's server and its Node SDK require the claim as well.
- Credentials stay out of stack traces. The API secret, the tokens this package sends, the Meta API key, SIP
  trunk passwords and stream URLs are passed through parameters marked `#[\SensitiveParameter]`, so an
  error tracker that records arguments records a placeholder.

### Fixed

- A room configuration with an empty part, such as a `GCPUpload` that leaves the credentials to the
  deployment, produced a token LiveKit refused: the part was written as `[]` where a message has to be
  `{}`. Attributes keyed `'0'`, `'1'` had the same problem. `ClaimGrants::toArray()` now returns both as
  objects.
- `performRpc()` was cut off after ten seconds whatever `responseTimeoutMs` said. LiveKit cancels a request
  at the `X-Twirp-Timeout-Ms` sent with it, and that carried the client's default. This call no longer
  sends the header, so the server waits as long as the response window asks.
- Failover no longer repeats `createSipParticipant()`, `transferSipParticipant()`, `dialWhatsAppCall()` or
  `performRpc()` after a timeout or a gateway's 5xx, neither of which says whether the phone is ringing or
  the method ran; up to three attempts could each ring it. After a 5xx from LiveKit itself only
  `createSipParticipant()` still goes to another region, because LiveKit reports one for a dial only before
  dialling. For the other three it can follow a transfer the provider accepted or a method that ran and
  threw. A region pin is still followed by all of them.
- A `ringingTimeout` of zero or less no longer ends a call after two seconds. LiveKit's SIP service reads it
  as not set and rings for a default of its own, while this package read it as "no wait" and gave the request
  two seconds. That dropped a call that was still ringing, and reported an error for a transfer that could
  still go through. It counts as not set now, in every `transferSipParticipant()` and, with
  `waitUntilAnswered`, in `createSipParticipant()` and `acceptWhatsAppCall()`.
- The `User-Agent` names the release it comes from. Every release until now called itself 0.1.0.
- The README no longer promises that `performRpc()` to somebody who is not in the room comes back successful and
  empty. LiveKit Cloud did that in September 2026 and answers `not_found` now, which this package has always
  thrown as a `TwirpException`.
- `RoomCompositeOptions::$audioMixing` and a preset in `$encodingOptions` are checked like every other enum.
  A value LiveKit does not define used to be sent; it is a `ConfigurationException` now, on all four egress
  calls that take one.

## [0.3.0] - 2026-09-21

### Changed

- **Breaking:** `listEgress()` and `listIngress()` return `ListEgressResponse` and `ListIngressResponse`
  instead of an array. Every other list call in this package still returns an array, and the reason these
  two do not is that their response carries `next_page_token` besides the items: unwrapping is what throws
  a cursor away. The seven other list responses hold one field and lose nothing. It is also what LiveKit's
  Go, Python and Ruby SDKs return from these RPCs, so the one place this package cannot unwrap is the one
  place it now matches them exactly. Node unwraps and drops the cursor, which is the shape this used to
  have.
- **Breaking:** `listEgressPage()` and `listIngressPage()`, added in 0.2.0, are gone. They existed to hand
  back a response `listEgress()` had unwrapped; now `listEgress()` is that call.

### Added

- `listAllEgress()` and `listAllIngress()` return every page collected into one array — the behaviour
  0.1.1 gave `listEgress()`, under a name that says what it does. They walk the cursor, because an array
  that stopped at a page boundary would be indistinguishable from a complete one.

## [0.2.0] - 2026-09-21

**Breaking for implementors of the client interfaces**, which is what makes this a minor rather than a
patch: `EgressClientInterface` and `IngressClientInterface` each gain two methods. Nothing changes for
callers — every existing call keeps its signature, its return type and its behaviour.

### Added

- `listEgressPage()` and `listIngressPage()` send exactly one request and return the response as the
  server built it, cursor and all. 0.1.1 made the list calls walk every page, which fixed a wrong answer
  but took away the ability to fetch one page deliberately; this puts it back. It is the shape a paginated
  interface needs, where the cursor has to outlive the process that read it.
- `iterateEgress()` and `iterateIngress()`, generators that yield items and ask for the next page only
  when the caller reaches for it. Leaving the loop early leaves the remaining requests unmade, and memory
  stays at one page rather than the whole list. A unit test queues a single page and breaks out of the
  loop: an eager implementation asks the mock client for a response that was never queued, and fails.

### Changed

- `listEgress()` and `listIngress()` are now `iterator_to_array()` over the generators above, so the walk
  lives in one place. Their signatures, return types and behaviour are unchanged.

## [0.1.1] - 2026-09-21

### Fixed

- `listEgress()` and `listIngress()` follow the response cursor instead of returning the first page as
  though it were the whole list. A truncated array was indistinguishable from a complete one, so the
  caller had no way to notice. `livekit/protocol` added `TokenPagination` to `ListEgress` in v1.46.0 and
  LiveKit's own documentation does not mention it, which is why no official SDK follows it either. A
  deployment that does not paginate sends an empty cursor and the call behaves exactly as before. A server
  that repeats a cursor it has already sent ends the walk rather than being followed forever.

### Added

- `ListEgressOptions::$pageToken`, to resume a listing from a known cursor. `ListIngressOptions` already
  had one; the two RPCs take the same field in the protocol and there was no reason for only one of them
  to expose it.

## [0.1.0] - 2026-09-21

Initial release. Requires PHP 8.4 or later: 8.3 left active support at the end of 2025, and a package
starting out now has no reason to carry a version that only receives security fixes.

### Added

- `RoomServiceClient` covering all 14 RPCs of `livekit.RoomService`: creating, listing and deleting rooms;
  listing, muting, updating, removing and forwarding/moving participants; sending data; updating room
  metadata and subscriptions; and `performRpc`. `removeParticipant()` takes an optional `revokeTokenTs`,
  so a token already handed to the participant stops being accepted and cannot be used to rejoin.
- `EgressClient` covering all 10 RPCs of `livekit.Egress`, including room composite, web, participant and
  track (composite and single-track) egress, layout/stream updates, listing and stopping.
- `IngressClient` covering all 4 RPCs of `livekit.Ingress`: create, update, list and delete.
- `SipClient` covering all 16 RPCs of `livekit.SIP` plus 3 convenience wrappers: inbound/outbound trunk
  CRUD and partial field updates, dispatch rule CRUD and partial field updates, and SIP participant
  creation/transfer with `SipCallError` exposing the SIP-level status code and reason on failure.
- `AgentDispatchClient` covering all 3 RPCs of `livekit.AgentDispatchService`: create, delete and list,
  plus `getDispatch()` — `livekit.AgentDispatchService` has no GetDispatch rpc, so this is ListDispatch
  filtered by dispatch id, returning the dispatch or null rather than an array to index. A dispatch that
  does not exist is null whether the deployment reports it as an empty list or as `not_found`; the Node
  SDK checks only for the empty list and therefore throws in the case it documents.
- `ConnectorClient` covering all 5 RPCs of `livekit.Connector`, bridging WhatsApp and Twilio calls into
  rooms: dial, accept, connect and disconnect a WhatsApp call, and connect a Twilio one. A LiveKit Cloud
  service — the open-source server does not implement it. `acceptWhatsAppCall()` and
  `connectWhatsAppCall()` raise the request timeout past the ring window when `waitUntilAnswered` is set,
  the same way `SipClient::createSipParticipant()` does.
- `LiveKitAPI`, a facade constructing all six service clients from one set of credentials and one
  shared HTTP client.
- An interface per service client under `LiveKit\Contracts`, so application code can depend on the
  capability rather than the concrete class and stand in for it in tests. Each declares every method its
  client has.
- Credential resolution from the environment: `LIVEKIT_URL`, and then either `LIVEKIT_TOKEN` or
  `LIVEKIT_API_KEY` and `LIVEKIT_API_SECRET`, so `new LiveKitAPI()` needs no arguments. The environment is
  read only when no credential was passed in at all — never field by field, so an explicit API key is not
  completed with a secret from the environment and an ambient token cannot stand in for credentials that
  were passed. `LIVEKIT_TOKEN` takes precedence over the key and secret, being a complete credential on
  its own.
- `AccessToken` / `AccessTokenOptions` for minting HS256 JWTs, and `TokenVerifier` for verifying and
  decoding them, with grant types `VideoGrant`, `SIPGrant`, `AgentGrant`, `InferenceGrant` and
  `ObservabilityGrant`. Tri-state permission fields (`canPublish`, `canSubscribe`, `canPublishData`,
  `canUpdateOwnMetadata`, `canSubscribeMetrics`, `canManageAgentSession`) are modeled as nullable booleans
  so that "unset" (server default applies) and "explicitly denied" cannot be conflated. A token can carry
  a `RoomConfiguration`, and `toJwt()` refuses to sign one whose egress holds storage credentials or a
  stream output — a JWT is readable by its holder, so those would be published to the participant. Track
  sources for `canPublishSources` are validated against the generated `TrackSource` enum, because the
  server maps an unrecognised one to `UNKNOWN` rather than rejecting it: an unchecked typo mints a token
  that silently grants nothing.
- Every enum-typed integer in the public API is checked against its generated protobuf enum. protoc's
  setters accept any integer, so `inputType: 99` — or a constant borrowed from the neighbouring enum —
  would otherwise be encoded and sent, and only the server would ever see that it made no sense.
- `TokenVerificationException` and a widened `WebhookVerificationException`, so that every way a token or
  a webhook can be rejected is a `LiveKitException`. Each keeps the underlying cause as its previous
  exception. The verifier pins HS256 rather than reading the algorithm from the token.
- `WebhookReceiver` for verifying LiveKit's webhook signatures against the exact raw request body and
  parsing the result into the generated `WebhookEvent` message, plus `WebhookEventType` for the known
  event names.
- Hardening across the transport: a host is required to be an absolute `http(s)` URL and rejected with a
  message saying so rather than failing later on a nonsense URI; a malformed protobuf response raises a
  `TwirpException` like a malformed JSON one, instead of letting the protobuf runtime's own exception
  escape; a non-positive `requestTimeout` sends no deadline header; a region list can never redirect a
  request to a host outside `*.livekit.cloud`; a host that differs only by an
  explicit default port is recognised as one already tried; the region-list lifetime is capped at a day; a negative ringing timeout cannot produce a
  negative request timeout; and an unparseable error body is excerpted rather than echoed whole into the
  exception message.
- `TwirpErrorCode`, the eighteen error codes the Twirp specification defines, so a caller can match on a
  constant rather than a string literal.
- Twirp-conformant handling of failures that did not come from the service: a response that is not an
  error envelope is mapped to the nearest code by its HTTP status and marked with
  `http_error_from_intermediary`, so a load balancer's HTML `503` or an auth proxy's `401` is reported as
  `unavailable` and `unauthenticated` rather than `unknown`. A `3xx` reports the `Location` it pointed at;
  Twirp only speaks POST, so a redirect is never the service answering.
- A Twirp transport (`TwirpClient`) speaking binary protobuf by default (`ClientOptions::$wireFormat` can
  switch to JSON), with `ClientOptions::$requestTimeout` driving the server-side `X-Twirp-Timeout-Ms`
  deadline.
- Automatic region failover on LiveKit Cloud (`ClientOptions::$failover`, on by default). A transport
  error or an HTTP 5xx is replayed against another region discovered from `/settings/regions`, up to three
  attempts with exponential backoff, every attempt keeping the same `X-Livekit-Request-Id` so the server
  can deduplicate. It engages only for `*.livekit.cloud` hosts, because a replay sends the caller's token
  to an origin learned at runtime. A 4xx is never replayed, and neither is a `SipCallError` — SIP status
  metadata means the callee answered, so retrying elsewhere would only dial the number again.
- Region-pin redirects. A project pinned to particular regions is turned away from any other with an HTTP
  451; the SDK rediscovers regions and sends the request to one the project is allowed. Bounded at two
  redirects per call, charged separately from the failover attempts, and — unlike failover — not disabled
  by `failover: false`, since a pinned project has no other region that would answer. No official LiveKit
  SDK implements this yet; it follows the specification in LiveKit's own SDK test server.
- Generated protobuf classes under `LiveKit\Proto\`, pinned to `livekit/protocol` **v1.52.0**. Generated with
  protoc 36.2, which the generator requires: repeated fields carry a generic `RepeatedField<T>` type and
  every setter is natively typed, so both iterating a repeated field and passing the wrong type to a
  setter are things your own static analysis can see. This is why `google/protobuf` is constrained to
  `^5.36`: protoc 36's output calls `GPBUtil::compatibleInt64`, which the 4.x runtime does not have.
  The method itself arrived in 5.34, so 5.34 is where the code stops working rather than where support
  starts — `^5.36` is the version this package is generated against and tested on. `ext-protobuf` is
  conflicted below 5.34 instead, because a conflict states what is broken, not what is supported.
  `ProtoGenerationTest` checks that every runtime helper the generated tree calls exists on the
  installed runtime, so neither number rests on a comment.
- `WebhookReceiver` requires the body to be a JSON object and rejects anything else before the protobuf
  parser sees it, so a malformed webhook is rejected identically whichever protobuf runtime is installed.
  The two are lenient about different things, in opposite directions: the pure-PHP parser takes a JSON
  array where a message belongs and hands back a default message, `ext-protobuf` takes an empty body and
  does the same. Neither gets to decide what this SDK does with a body that is not an event.
- Protobuf descriptors under `GPBMetadata\LiveKit\`, autoloaded from `metadata/`, while `src/Proto/`
  holds message classes only. `GPBMetadata` is where a PHP consumer of protobuf looks for descriptors,
  and claiming a prefix beneath it rather than the bare root is what keeps two packages from colliding
  there: Composer settles a doubly-claimed prefix by merging the directories and using whichever it
  lists first, silently. `google-cloud-php` registers 238 prefixes under `GPBMetadata` and not one is
  the bare root. Two PSR-4 prefixes, 360 message classes and 16 descriptors.
- Both protobuf runtimes are supported and both are tested: CI runs the unit suite against the pure-PHP
  runtime and against `ext-protobuf`, on 8.4 and 8.5. They do not agree on every edge case, so testing
  only the one Composer installs would leave half the installed base unexercised.
- `ext-protobuf` is optional, and constrained to **5.34 or newer** by a `conflict` entry so an
  incompatible one is refused at install time rather than at a call site. The extension shadows
  `google/protobuf`'s classes, so the `^5.36` requirement on the Composer package stops applying the
  moment it is loaded; and before 5.34 its `GPBUtil` has no `compatibleInt64()`, which protoc 36's
  getters for `optional` int64 fields call. Measured against ext-protobuf 4.32.1, which is what Alpine
  shipped at the time of writing: `EventMetric::getEndTimestampMs()`, `ChatMessage::getEditTimestamp()` and
  `DataStream\Header::getTotalLength()` all raise `Call to undefined method`.
- `sendData()` puts a fresh 16-byte nonce on every packet, which is what `livekit_room.proto` asks the
  SDK to do ("added by SDK to enable de-duping of messages") and what the Node SDK does. A packet
  without one cannot be de-duplicated. `SendDataOptions::$nonce` overrides it, for the one case that
  wants it: retrying a send whose outcome is unknown, under the nonce of the send being retried.
- One naming rule across every client: the per-call option object is always `$options`, a room is `$room`
  or `$roomName` following the proto field, and `$output` / `$fields` keep their own meanings. Named
  arguments make a parameter name part of the API, so a name that changes between clients is a trap.
- Verified against LiveKit rather than only against itself, which is the claim a new SDK has to earn. Every
  RPC is exercised in both wire formats against `livekit/test-server`, LiveKit's own programmable mock and
  the one every official server SDK tests against — proving the server can decode what this package encodes
  and that the grant minted for each RPC satisfies its permission table. A second suite drives the same
  surface against a real LiveKit Cloud deployment, including the token grants, the SIP configuration path
  and the connector, and has been run green there in both wire formats. Nothing in either suite places a
  call, starts a recording or incurs a charge. `CONTRIBUTING.md` describes how to run both.

### Notes

- `src/Proto/` carries LiveKit's signalling messages (`JoinRequest`, `Ping`, `AddTrackRequest` and the rest
  of `livekit_rtc.proto`) even though no client here calls them, which is most of the package's size. They
  arrive through the import closure: `AcceptWhatsAppCall` carries a `SessionDescription`, which lives in
  that file, and protoc cannot generate one message out of a file. The alternative would be dropping
  `acceptWhatsAppCall()`.

Why the package is built and checked the way it is — the generated trees, the guard tests, the tooling —
is not repeated here. `CONTRIBUTING.md` covers how to work on it and `docs/design.md` records the
reasoning behind the design.

[0.4.0]: https://github.com/maatricscom/livekit-server-sdk-php/releases/tag/v0.4.0
[0.3.1]: https://github.com/maatricscom/livekit-server-sdk-php/releases/tag/v0.3.1
[0.3.0]: https://github.com/maatricscom/livekit-server-sdk-php/releases/tag/v0.3.0
[0.2.0]: https://github.com/maatricscom/livekit-server-sdk-php/releases/tag/v0.2.0
[0.1.1]: https://github.com/maatricscom/livekit-server-sdk-php/releases/tag/v0.1.1
[0.1.0]: https://github.com/maatricscom/livekit-server-sdk-php/releases/tag/v0.1.0
