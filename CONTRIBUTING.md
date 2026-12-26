# Contributing

Thanks for looking at this project. This document covers how to run the test suite, how the generated
protobuf code is maintained, and what to check before cutting a release.

## Setup

```bash
composer update
```

This installs both runtime and development dependencies. Two of those are PSR-18 clients, `guzzlehttp/guzzle`
and `symfony/http-client`, because this package sets a time limit on either and each is told in its own way.
With both installed `php-http/discovery` picks Symfony's, so that is what the mock-server and integration
suites use here; CI runs the first of them with each client alone. `update` rather than `install`:
`composer.lock` is not committed — a library resolves against its consumer's tree, not its own — so `install`
would tell you it is updating instead.

The PHP floor is 8.4. PHP 8.3 left active support at the end of 2025 and keeps only security fixes; a
package starting out now is better off not carrying it, and this is the one moment where setting the floor
costs nobody anything. It also means the dev tooling can be pinned to one major each rather than a range.

## Where things live

Root layout follows [`pds/skeleton`](https://github.com/php-pds/skeleton): `src/`, `tests/`, `bin/` and
`docs/` are its standard names, and `CHANGELOG`, `CONTRIBUTING`, `LICENSE` and `README` its standard
files. `examples/`, `metadata/`, `NOTICE` and `SECURITY.md` are outside that publication, which permits
root-level directories and files it does not describe.

`docs/` holds one tracked document, `design.md`: the design spec, which records why the package is shaped
the way it is and is kept current with the code rather than left as a dated snapshot. Anything else under
`docs/` is a local working directory and gitignored.

`CLAUDE.md` and `.claude/skills/` are for whoever works here with Claude Code — orientation in the first,
and the three procedures that fail expensively in the second. Neither ships: `.gitattributes` keeps them
out of the tarball alongside this file.

Inside `tests/`, a test for a class in `src/` mirrors its path: `src/Grants/VideoGrant.php` is tested by
`tests/Grants/VideoGrantTest.php`. Tests with no single class behind them — the README examples, the
generated tree, the tooling configuration — sit at the root of `tests/`. `tests/Support/` holds the base
classes and doubles the suites share; `tests/MockServer/Support/` holds the ones only that suite needs.
Note that `ZzEnvLeakProbeTest` has to sort last, because it checks that nothing before it leaked an
environment variable; `ToolingConfigTest` fails if a file is ever added that sorts after it.

### Why `metadata/` is not inside `src/`

Both generated trees are PHP, and one is inside `src/` while the other is not. The reason is mechanical,
not a matter of taste: there are two PSR-4 roots, and `src/` is the directory the first one maps to.

```
LiveKit\               ->  src/
GPBMetadata\LiveKit\   ->  metadata/
```

PSR-4's contract is that the path mirrors the namespace. Under `LiveKit\ => src/`, a file at
`src/Grants/VideoGrant.php` *must* be `LiveKit\Grants\VideoGrant`. Put the descriptors at
`src/Metadata/LivekitRoom.php` and that path claims `LiveKit\Metadata\LivekitRoom`, while the class in it
is `GPBMetadata\LiveKit\LivekitRoom`. Composer accepts the arrangement, and the result is one file
reachable under two class names — asking for the wrong one includes the file a second time:

```
Fatal error: Cannot redeclare class GPBMetadata\LiveKit\LivekitRoom
  ClassLoader->loadClass('LiveKit\Metadata\LivekitRoom')
```

A `class_exists()` probe or a static analyser walking the namespace is enough to trigger it. Keeping each
root in its own tree is what makes the wrong name resolve to nothing instead. `google-cloud-php` and
Temporal's PHP SDK both do the same — no root nested inside another's directory.

### Which tree a class belongs in

The namespace is the deciding question, and it follows from who governs the class:

| | governed by | namespace root | contents |
|---|---|---|---|
| `src/` (excluding `Proto/`) | this package | `LiveKit\` | 75 hand-written files, plus `ProtocolVersion.php` |
| `src/Proto/` | `livekit/protocol`'s `.proto` files | `LiveKit\` | nothing but protoc's output |
| `metadata/` | the protobuf runtime | `GPBMetadata\` | descriptors, one per `.proto` |

`ProtocolVersion.php` is the exception that proves the column: it is written by
`bin/generate-protos.sh`, not by hand, but its shape is this package's own rather than protoc's, so it
belongs with the code it serves instead of among protoc's output. Being outside the generated tree also
puts it under Pint and PHPStan, which is why its constants are typed like the rest of the package.

Descriptors are the runtime's plumbing rather than this package's API, which is why they live in the
runtime's shared `GPBMetadata` root instead of ours — beneath a prefix of our own, never at the bare
root, which two packages can claim at once.

Messages stay under `LiveKit\` because they are unavoidably part of this package's surface: the service
interfaces in `src/Contracts/` return `LiveKit\Proto\Room`. The `Proto` segment then tells a caller that
this type's stability tracks upstream rather than this package's own semver, which `LiveKit\Room` would
not. (`src/Proto/` also holds plenty nobody calls — `JoinRequest`, `Ping` and the rest of the signalling
messages arrive through the import closure — so it is the namespace that decides, not usage.)

Two consequences worth knowing before moving a file:

- A class generated by `bin/generate-protos.sh` rather than by protoc still belongs wherever its *shape*
  is decided. `LiveKit\ProtocolVersion` is generated, but its two constants are this package's own design,
  so it lives in `src/` with the code that reads it — not in `src/Proto/` among protoc's output.
- `src/Proto/` and `metadata/` are excluded from Pint, and `src/Proto/` from PHPStan, so anything you put
  there stops being checked — and the next `bin/generate-protos.sh` deletes it, since both directories are
  removed and rewritten. `ProtoGenerationTest` fails on any file in either tree that does not carry
  protoc's banner, which is what turns that from something you find out later into something CI says
  now. The exclusions are right for generated output and wrong for everything else.

### Examples

`examples/` ships with the package — `.gitattributes` does not export-ignore it — so those eight files
are the first code most people run. They are analysed like the rest: PHPStan at max level and Pint both
cover the directory, and a snippet that does not type-check is a failing build rather than someone else's
afternoon.

Two of them could ring a telephone, and neither may do so by accident. `sip.php` describes
`createSipParticipant()` without calling it; `connector.php` prints what it would dial and exits unless
`PLACE_A_REAL_WHATSAPP_CALL=yes`. Anything new with a side effect in the physical world, or a bill,
follows the same rule.

Run each one with nothing configured before you commit it. Every example should answer a missing variable
with a sentence and exit 1 — `webhook.php` used to answer with an uncaught exception and a stack trace,
which is not what you want the file teaching webhook handling to demonstrate.

### README snippets

`ReadmeCodeBlocksTest` parses every ```php block in `README.md` and checks that each class, named
argument, constant and resolvable method call in it exists. It does not run them; it catches the snippet
that names a parameter which was renamed two releases ago.

A block that continues an earlier one — a second `catch` body under the imports shown above it — is
exempt, listed in that test's `FRAGMENTS` by its first two lines. Two lines rather than one because
`try {` alone would exempt every block that happens to start that way. Prefer making a block
self-contained over adding to the list.

## Running the test suite

There are three PHPUnit test suites, declared in `phpunit.xml.dist`:

```bash
vendor/bin/phpunit                          # unit suite (the default; no network access)
vendor/bin/phpunit --testsuite unit         # same, explicit
vendor/bin/phpunit --testsuite mock-server  # exercises livekit/test-server
vendor/bin/phpunit --testsuite integration  # exercises a real LiveKit deployment
```

The **unit suite** is the one CI runs on every push and pull request. It never makes a network call and
never needs a live LiveKit project — HTTP interactions are tested against a fake PSR-18 client. This suite
must stay green and must stay free of any requirement on external state; if you find yourself wanting to
assert something that needs a real server, it belongs in the integration suite instead.

The **mock-server suite** (`tests/MockServer/`) runs in CI against
[`livekit/test-server`](https://github.com/livekit/livekit/tree/master/cmd/test-server), the programmable
mock of the LiveKit HTTP API that every official LiveKit server SDK tests against. It is a real HTTP round
trip to a real Twirp server, and it is what proves three things a unit test cannot:

- **Our request encoding is one the server can read**, in both wire formats. This is the only coverage the
  binary `application/protobuf` path has; no official LiveKit SDK sends that content type, so nothing
  upstream would catch us getting it wrong. `EchoRoundTripTest` is the test that proves it: the mock
  copies same-named scalar fields from the *decoded* request onto its response, so a value that comes back
  is a value that survived our encoder, the wire, and the server's decoder.
- **The `VideoGrant` we mint for each RPC satisfies the server's permission table.** The mock enforces the
  same table as the real server, so `RpcSweepTest` — which calls every RPC, twice, once per wire format —
  fails with `permission_denied` on any method whose grant is too narrow. `RpcCoverageTest`, in the unit
  suite, fails if a service client grows a method that sweep does not call, so the coverage cannot quietly
  fall behind.
- **A real Twirp error envelope maps onto our exception types**, including the SIP-specific
  `sip_status_code` metadata that only a dialing failure produces.

It is also where a server that does not answer is waited for with a real clock. `TimeLimitTest` takes seventeen
seconds, nearly all the time the suite needs; leave it out with `--exclude-filter TimeLimitTest` while you work on
something else.

Run it locally with Docker:

```bash
docker run --rm -p 9999-10002:9999-10002 \
  -e LK_TEST_SERVER_API_SECRET=test-server-secret-not-a-real-credential \
  livekit/test-server:latest
```

```bash
LIVEKIT_TEST_SERVER_URL=http://127.0.0.1:9999 \
LIVEKIT_TEST_SERVER_SECRET=test-server-secret-not-a-real-credential \
vendor/bin/phpunit --testsuite mock-server
```

Without Docker, build it from source instead. Note the first line: `go install` does **not** work here,
because `livekit/livekit`'s `go.mod` carries `replace` directives and Go refuses to install a package
whose module would be interpreted differently as a dependency than as the main module. Cloning makes it
the main module, which is what the refusal is asking for. Take v1.14.0 or later: an older mock does not know
the sensitive-input RPCs, and `RpcSweepTest` says so.

```bash
git clone --depth 1 --branch v1.14.1 https://github.com/livekit/livekit.git
cd livekit && go build -o test-server ./cmd/test-server
LK_TEST_SERVER_API_SECRET=test-server-secret-not-a-real-credential ./test-server
```

Expect that to pull several hundred megabytes of Go modules the first time; the Docker image is much
cheaper if you have a daemon to run it on. Either way the server binds 9999 for the primary region and
10000-10002 for the failover targets it advertises on `GET /settings/regions`, which is what `FailoverTest`
and `RegionPinTest` need.

The secret must be **at least 32 bytes** and must match the server's. `AccessToken` refuses to sign with
anything shorter, which rules out the mock's own default of `secret` (the `livekit-server --dev` value) —
so the mock has to be started with a longer one. It is not a credential; the mock accepts whatever it is
given.

Both variables are required, and each test skips itself if either is missing. CI therefore runs this suite
with `--fail-on-skipped`. Measured, so that the flag is not folklore: with the environment gone, the suite
skips every test, asserts nothing and exits **0** — under the words "OK, but some tests were skipped",
which is what makes it dangerous — and with the flag the same run exits **1**, as does a half-configured
one with only the URL set. Keep that flag.

It works here only because a skip in this suite can mean one thing. `MockServerTestCase`'s check for the
two variables is its *only* skip, so every skip is a broken environment. Do not add a feature-conditional
one: the moment a test here skips for a reason other than the environment, the flag stops being a guard
and starts failing healthy runs. `ToolingConfigTest` fails if one appears, and says this when it does.

That is also why the integration job does not use the flag, and the difference is deliberate rather than
an oversight. `skipIfUnavailable()` is called two dozen times over there, because a deployment without SIP
or egress provisioned is a perfectly valid one to run against and a skip is the correct answer; that job
checks its environment in the shell before running instead.

The **integration suite** (`tests/Integration/`) is the release gate. Where the mock-server suite proves
the SDK behaves correctly against LiveKit's *model* of its API, this one proves the model is faithful — it is the only thing that touches a real deployment, with real state, real latency and real
region behaviour. It is skipped entirely, test by test, unless all three of these environment variables
are set:

- `LIVEKIT_URL`
- `LIVEKIT_API_KEY`
- `LIVEKIT_API_SECRET`

Point them at a disposable LiveKit project, such as one on LiveKit Cloud's free tier, and run:

```bash
LIVEKIT_URL=https://your-project.livekit.cloud \
LIVEKIT_API_KEY=... \
LIVEKIT_API_SECRET=... \
vendor/bin/phpunit --testsuite integration
```

A local `livekit-server` runs most of it too, given a Redis to talk to: without one it fails every
ingress, egress and SIP call instead of saying that it does not have them. Two groups of failures are left
even then, and neither is the SDK. `ConnectorIntegrationTest` needs LiveKit Cloud, and in
`ServiceMethodSweepIntegrationTest` some of the calls that start an egress need an egress service, or a
server recent enough to know them.

Run this, against your own project, before every release. A green unit suite says the SDK's logic is
self-consistent; a green mock-server run says LiveKit's own mock accepts what this SDK puts on the wire;
only a green integration run says a real deployment does.

CI runs it too, as the `integration` job, from the same three values held as repository secrets. Two
things about that job are deliberate and worth knowing before you change it.

**It does not run on pull requests.** A workflow triggered by a pull request runs the code in that pull
request, so a job holding these secrets would hand a live API key to anyone who opens one — editing a
test to print them is all it takes. GitHub already withholds secrets from fork-triggered runs, which
would make such a job fail rather than make it safe, so this one declines to run at all: `push` to
`main` and `workflow_dispatch` are the trusted paths. Run it on a branch with the Actions tab's *Run
workflow* button when you need it before merging.

**It checks the secrets are set before running, instead of passing `--fail-on-skipped`.** Those are not
the same test. Without the environment the suite skips every test and PHPUnit exits 0 — "OK, but some
tests were skipped", sixty tests and no assertions, which is a green tick over nothing. But a skip is
also the correct outcome for a feature the deployment does not have, and `--fail-on-skipped` cannot tell
the two apart: it would fail the job for a project with SIP switched off. Checking the environment first
separates "not configured" from "configured and broken", and leaves the feature skips alone.

A repository with no secrets set gets a notice and a pass, so a fork is not left with a permanently red
job it cannot fix.

It runs against someone's real project, which constrains what it may do:

- **Everything it creates, it deletes**, including when an assertion fails —
  `IntegrationTestCase::cleanUpAfter()` exists to get that right, and to report the original failure
  rather than the cleanup failure that follows it. A leaked room or ingress costs the project owner.
  There is one documented exception, in `ConnectorIntegrationTest`: `connectTwilioCall()` provisions a
  room of its own that `listRooms()` does not report for at least twenty seconds, so deleting it is a
  race the test loses; it is empty, carries its own timeout and closes itself, and the test says so
  rather than shipping cleanup code that looks thorough and does nothing.
- **Nothing it calls places a call, starts a recording, or incurs a charge.** `createSipParticipant()`
  dials a real number; `transferSipParticipant()` moves a live call; the `ConnectorClient` RPCs reach
  WhatsApp and Twilio; starting any egress needs storage credentials and bills for what it records. None
  of those belongs in a suite someone runs against their own project on a whim. They are covered against
  the mock server, and named in the test that would otherwise cover them so the absence is deliberate
  rather than forgotten.
- **A feature the deployment does not have is a skip, not a failure.** SIP, egress and agent dispatch are
  provisioned per project, and a server without them is a valid deployment that simply cannot answer.
  `IntegrationTestCase::skipIfUnavailable()` handles that; a genuine bad-request or bad-auth error still
  fails.

You can point this suite at `livekit/test-server` instead of a real project, and it is worth doing once
after changing it — not as a pass, but to catch mistakes in the test code before spending a real
deployment on them. **Expect most of them to fail, and expect none of those failures to be the SDK.** No
count is given here on purpose: it moved from seven-of-sixteen to most-of-sixty while nobody was looking,
and a number in this paragraph rots the moment a test is added. The reasons do not:

- the mock echoes same-named **scalar** fields, so nothing survives a repeated message. `listRooms()` and
  `listIngress()` come back as a canned entry with an empty name, and `createDispatch()` returns an empty
  id because `dispatch_id` is not a field of the request to echo.
- it keeps no state, so a room it just created is not a room it knows about, and a room that never
  existed is not one it will refuse. Every assertion that something is *gone* fails here, and
  `ServiceMethodSweepIntegrationTest` fails almost entirely, because its whole design is to ask a real
  deployment about objects that do not exist.
- it enforces no permission table and implements none of LiveKit's own validation gates, so the token
  tests and the connector tests — which turn on exactly those — cannot pass against it.

What that run does prove is the part the mock-server suite cannot: it is the only place the credentials
come from `LIVEKIT_URL`/`LIVEKIT_API_KEY`/`LIVEKIT_API_SECRET` and the HTTP client comes from
`php-http/discovery`, over a real socket. `tests/MockServer/` passes a host and secret explicitly and
injects its own client, so that path is otherwise never exercised.

Do not adjust these tests to pass against the mock. They exist to fail when a real deployment disagrees
with the model, and the mock is the model.

One limit no amount of care fixes: `updateParticipant`, `mutePublishedTrack`, `removeParticipant`,
`updateSubscriptions`, `forwardParticipant`, `moveParticipant` and `performRpc` all act on a participant
connected over WebRTC, which a server SDK cannot produce. They are not untested — `ServiceMethodSweepIntegrationTest`
drives every one of them against a real deployment and asserts the code it answers with, which proves the
route, the encoding and the grant. What cannot be proved without a client in the room is what they do when
the participant is actually there.

### Running against `ext-protobuf`

Every suite above runs on whichever protobuf runtime is installed, and there are two: the pure-PHP one in
`google/protobuf`, and the C extension. They are not identical below the API, so a suite that has only
ever run on one of them has only ever tested half the installed base. CI runs the unit suite against both;
run it against the extension yourself before changing anything that encodes, decodes or validates a
message.

The extension must be **5.34 or newer** — `composer.json` conflicts below that, and the README explains
why. Building it from PECL needs a full toolchain; Alpine's `edge` branch has it prebuilt, which is
considerably less to download:

```bash
docker run --rm -v "$PWD":/project:ro -w /project alpine:edge sh -c '
  apk add --no-cache php85 php85-pecl-protobuf php85-mbstring php85-ctype \
    php85-dom php85-xml php85-xmlwriter php85-simplexml php85-tokenizer \
    php85-fileinfo php85-phar php85-openssl php85-curl php85-iconv php85-bcmath socat >/dev/null
  php85 -r "printf(\"ext-protobuf %s\n\", phpversion(\"protobuf\"));"
  php85 vendor/bin/phpunit --testsuite unit --cache-directory /tmp/pu'
```

`vendor/` is mounted from the host, so install dependencies first with your normal PHP. For the
mock-server suite the container also has to reach the mock on the host *at the addresses the mock
advertises*, or the region-failover tests will follow URLs that resolve to the container itself. Forward
the ports rather than passing `--advertise-host`, so the container sees exactly what the host sees:

Add `socat` to the `apk add` line above, and run this **inside** the container, before PHPUnit:

```bash
for p in 9999 10000 10001 10002; do
  socat TCP-LISTEN:$p,bind=127.0.0.1,fork,reuseaddr TCP:host.docker.internal:$p &
done
sleep 1
```

Two things to know when writing tests that have to hold on both runtimes:

- **They disagree about malformed input, in opposite directions.** The pure-PHP parser accepts a JSON
  array where a message belongs and returns a default message; `ext-protobuf` accepts an empty body and
  does the same. Never pin one runtime's answer as though it were the specification — decide in `src/`
  and assert the decision.
- **A protobuf map has no order.** The pure-PHP runtime iterates one in insertion order and the extension
  in hash order, so `assertSame(['a' => 1, 'b' => 2], iterator_to_array($msg->getSomeMap()))` passes
  reliably on one and intermittently on the other. `ksort()` first, then assert. A single green run under
  the extension does not mean an order-dependent assertion is safe — the one this rule came from failed
  22 times in 40.

## Reporting a security problem

Not here, and not in an issue. `SECURITY.md` has the process: report it privately
through the repository's Security tab, which opens a draft advisory only the
maintainers can see. A public report is readable by everyone running the affected
version before there is a release for them to move to.

## Static analysis and style

```bash
composer analyse             # phpstan, level max, no baseline, no suppressions
vendor/bin/pint --test       # PSR-12 plus this project's rules in pint.json
composer validate --strict   # composer.json sanity
composer refactor            # rector, dry run: what a newer PHP idiom would change
```

`bin/` is checked too, by two CI jobs and by these commands if you have the tools locally:

```bash
shellcheck --enable=check-unassigned-uppercase,check-set-e-suppressed,avoid-nullary-conditions,deprecate-which bin/*.sh
gofmt -l bin/                # prints nothing when clean
```

Both are clean today, and two details about them are worth knowing before you copy
either line somewhere else.

`gofmt -l` exits 0 whether or not it listed a file, so its exit code reports nothing
and only its output does. A CI step written as plain `gofmt -l bin/` passes forever
while printing the failures it was added to catch; the job captures the output and
fails on a non-empty string instead.

The `--enable` list is the four optional ShellCheck checks that find bugs rather
than state a preference: an unassigned uppercase variable is usually a typo, a
function called where `set -e` is suppressed does not abort, a nullary `[ $x ]`
tests the wrong thing, and `which` is not reliably present. The rest of
`shellcheck --list-optional` is style — braces around every variable reference,
`[[ ]]` over `[ ]` — which between them would rewrite most lines of both scripts
and catch nothing. CI pins ShellCheck 0.11.0 rather than using the runner's, which
is older: new releases add diagnostics, and an `--enable` name an older build does
not recognise is a hard error rather than a skipped check. gofmt is deliberately
*not* pinned, because it has one canonical output and following it is the point —
if a Go release reformats something, run `gofmt -w bin/` and commit.

`composer refactor` exits 2 when it has suggestions and 0 when it has none — that is Rector's contract
for `--dry-run`, not a failure. It is advisory and not a CI gate. Rector reports what it *could* rewrite,
which is not the same as what should be rewritten, so read the diff before taking any of it.

It is currently clean, and two of its rules have been applied across the tree:

- `ReadOnlyClassRector` promoted `TokenVerifier`, `WebhookReceiver`, `TwirpClient` and `LiveKitAPI` to
  `final readonly class`. All four were already `final` with every property `readonly`, so this removes a
  repeated modifier rather than changing what the classes allow — and it is load-bearing going forward:
  adding a mutable property to one of them is now a compile error instead of quiet mutable state in a
  class built to be immutable. Note that PHP rejects a `readonly` property *inside* a readonly class, so
  the modifier moves to the class declaration, it does not accumulate in both places.
- `NewMethodCallWithoutParenthesesRector` rewrote `(new Foo())->bar()` as `new Foo()->bar()` at every
  hand-written call site. This is cosmetic and 8.4-only, which is exactly why it is applied everywhere
  rather than left to taste: the package already requires `^8.4`, and half a codebase in each style is
  worse than either one. `README.md` was brought along by hand, since Rector does not read Markdown.

If you write the parenthesised form, `composer refactor` will tell you; it is not a CI gate, so nothing
breaks, but the tree is expected to stay on one side of it. The script passes `--clear-cache`, because Rector's cache is
keyed on file contents and a warm one reports only what it has not seen — fine for a gate that runs on
every commit, wrong for a command whose entire output is meant to be read by a person. It is slower for
that reason.

Run PHPStan through the composer script rather than `vendor/bin/phpstan` directly: it carries
`--memory-limit=512M`, and PHP's 128M default is not enough for PHPStan's parallel workers on this tree.
When a worker runs out, PHPStan reports a crashed child process rather than an analysis error, which reads
like a finding but is not one.

`composer analyse`, Pint, `composer validate --strict`, ShellCheck and gofmt must all be clean;
`composer refactor` is advisory, as above. The generated trees are
excluded: `src/Proto` from PHPStan (`phpstan.neon.dist`) and Pint (`pint.json`), and `metadata/` from
Pint, with PHPStan never pointed at it. Both are machine-generated by `protoc`, were never written to
satisfy either tool, and reformatting or re-annotating them by hand would just be undone by the next
regeneration. Run Pint through the composer scripts, which pass no path arguments: naming a path on the
command line (`pint src`) overrides `exclude` in `pint.json` and reformats every generated file in `src/Proto`,
which the CI drift check then rejects. Everything you hand-write, including test code and `examples/`,
is expected to pass at the configured strictness with no exceptions carved out.

## Regenerating the protobuf classes

`src/Proto/` is generated from a pinned tag of [`livekit/protocol`](https://github.com/livekit/protocol)
and is **committed to the repository**, not built at install time. Two reasons:

- Composer has no build step, and end users of this package must not need `protoc` installed just to
  `composer require` it.
- A CI job (`proto-drift` in `.github/workflows/ci.yml`) regenerates from the pinned tag on every push and
  fails the build if the working tree then differs from what's committed, so the checked-in output cannot
  silently drift from what the pinned tag actually produces.

To regenerate:

```bash
bin/generate-protos.sh
```

Requirements: `protoc >= 36.2` (the script checks the version and refuses to run on anything older:
its output names the canonical `RepeatedField`, gives repeated fields a generic element type, and types
every setter natively — 1153 of them, where 33.1 typed none), and bash
`>= 4` (macOS ships bash 3.2 at `/bin/bash`; `brew install bash` gets you a current one). The script clones
`livekit/protocol` at the pinned tag, computes the transitive import closure of the public Twirp-facing
protos, injects PHP namespace options so the output lands under this package's own prefixes instead of the
global `Livekit\` and `GPBMetadata\` roots the upstream protos would otherwise produce, and runs
`protoc --php_out` into two trees: message classes into `src/Proto/` as `LiveKit\Proto\`, and descriptors
into `metadata/` as `GPBMetadata\LiveKit\`.

After regenerating, confirm nothing changed unexpectedly:

```bash
git status --porcelain --untracked-files=all -- src/Proto metadata src/ProtocolVersion.php
```

All three paths, because the script writes all three: `src/ProtocolVersion.php` is generated too, and a
check that leaves it out passes locally and then fails in CI, which does not. `git status`, not
`git diff`: the script removes and rewrites both output directories, so a message type added upstream
arrives as an *untracked* file, which `git diff` never reports. Empty output means the
committed code still matches the pinned tag. A non-empty diff is expected only
when you have just bumped the pinned tag (see below) — review it like any other generated-code diff, then
commit it together with the tag bump.

### Bumping the pinned `livekit/protocol` version

1. Edit `PROTOCOL_VERSION` near the top of `bin/generate-protos.sh` to the new tag (currently `v1.56.0`).
2. Run `composer generate-protos` and review the resulting diff under `src/Proto/`. The script also
   rewrites `src/ProtocolVersion.php`, which records the tag and the exact upstream commit.
3. Compare the two tags for what the regeneration does not show: new RPCs, webhook event names, grants and
   newly deprecated fields. The suite stays green with all of them outstanding.
   `.claude/skills/livekit-protocol-bump/SKILL.md` says where each one is defined.
4. Run `composer check-protocol` and let it tell you what to edit. It names every file still on the old
   tag, so there is no list to keep here — a list in this file is exactly what went stale last time, when
   the design spec was added to the check and this step was not updated with it.

   Two of those files are worth understanding rather than just editing. The `go get` line in
   `bin/generate-jwt-fixtures.go` and `bin/generate-webhook-fixture.go` decides which protocol the
   reference fixtures are built from: leave them behind and the fixtures are regenerated from the old
   tag, so the suite stays green while asserting new code against stale references. Regenerate the
   fixtures after changing them, following the `go run` line in each generator's header.
5. Run `composer check-protocol` again until it passes. It also compares the generated
   `src/ProtocolVersion.php` exactly, so it fails if you edited the tag without regenerating. CI runs the
   same check, so a missed file will not reach `main`.
6. Run the full verification sweep (unit suite, phpstan, pint, and ideally the integration suite against a
   real project) to confirm the new generated code still behaves correctly.
7. Commit the diff together with the `PROTOCOL_VERSION` edit in one commit.

Do **not** rewrite the `v1.52.0` references in `src/Services/SipClient.php`,
`src/Contracts/SipClientInterface.php` or `tests/Services/SipClientTest.php`. Those state a historical
fact — `CreateSIPTrunk` was removed in that release — and stay true after a bump. `check-protocol` leaves
them alone for the same reason.

## Forbidden symbols

CI's `forbidden-symbols` job rejects any use of `\Google\Protobuf\Internal\RepeatedField` anywhere in
shipped code — `src` and `metadata`, generated trees included. That class survives only as a
`class_alias`, created when `\Google\Protobuf\RepeatedField` loads, so PSR-4 cannot autoload it and no
static analyser can see it.
In hand-written code, referencing it fatals on a cold autoloader; in generated code it does not fatal,
but it costs every downstream project the types on any repeated field it touches.

protoc has emitted the canonical name since 33.1, and the generator requires 36.2 for the native
setter types on top of it.
This job is what catches a regeneration done with something older.

```bash
grep -rn 'Internal\\RepeatedField' src metadata
```

An empty result is correct.

## Before opening a pull request

Every one of these is a CI job that runs on your pull request, so anything you skip here is something you
find out about later rather than never.

- `vendor/bin/phpunit` (unit suite) passes
- `vendor/bin/phpunit --testsuite mock-server --fail-on-skipped` passes against a local
  `livekit/test-server`. Keep the flag: without it, a run with the server down skips every test, asserts
  nothing and still exits 0
- If you changed how a message is encoded, decoded or validated: the unit suite passes under
  [`ext-protobuf`](#running-against-ext-protobuf) too
- `composer analyse` is clean
- `vendor/bin/pint --test` is clean
- `composer validate --strict` is clean
- `composer check-protocol` is clean
- If you touched `bin/*.sh`: ShellCheck is clean, with the `--enable` list from
  [Static analysis and style](#static-analysis-and-style)
- If you touched `bin/*.go`: `gofmt -l bin/` prints nothing
- If you touched anything under `src/Proto` or `metadata/` by hand: don't. Both are generated. Change
  `bin/generate-protos.sh` or bump `PROTOCOL_VERSION` instead, and regenerate.

The integration suite is not on this list. It needs a real deployment, does not run on pull requests, and
is the release gate rather than a contribution gate — see [Running the test suite](#running-the-test-suite).

## Cutting a release

Nothing here is automated, and the order matters: the integration suite is the only step that can tell you
the package works against something other than this repository's own idea of LiveKit.

1. Everything in [Before opening a pull request](#before-opening-a-pull-request) is clean.
2. `vendor/bin/phpunit --testsuite integration` passes against a **real** LiveKit project. This is the
   release gate. A green unit suite says the logic is self-consistent, a green mock-server run says
   LiveKit's own mock accepts what goes on the wire, and only this says a deployment does.
3. `CHANGELOG.md` has an entry for the version, with its link at the bottom of the file pointing at the
   tag you are about to create. The format is [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
   the versioning is [semver](https://semver.org/spec/v2.0.0.html), which before 1.0 permits a breaking
   change in a minor — say so in the entry when one is there.
4. `TwirpClient::VERSION` is that same version. It goes out in the `User-Agent` of every request, and
   `ToolingConfigTest` fails until it matches the newest release in `CHANGELOG.md`.
5. `composer check-protocol` passes, so the pinned `livekit/protocol` tag is stated consistently in every
   file that names it.
6. Tag the commit `vX.Y.Z` and push the tag. Packagist builds the release from it, and
   `.gitattributes` decides what the tarball contains — check with
   `git archive --format=tar HEAD | tar -t` if you have changed what ships.
