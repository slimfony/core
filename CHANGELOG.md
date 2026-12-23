# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com), versioning: [SemVer](https://semver.org).

## [Unreleased]

## [2.0.3] - 2026-12-23

### Fixed
- **A rotated key is accepted at once by every worker.** A worker that had just taken an older document from the shared cache, or that found another worker fetching, answered `401` to tokens signed with the new key for up to `minRefetchSeconds` (30 seconds by default).
- Log masking: `password => x` (printed PHP arrays) is masked, and a URL with an IPv6 host (`http://[::1]:8080/…@…`) is not mistaken for one with a password.

## [2.0.2] - 2026-12-23

Fixes from a security and enterprise-use review. Nothing to change in your code.

### Security
- **`X-HTTP-Method-Override` is ignored** once `Trust::apply()` has run. Symfony honours the header on a `POST` by default, so a rule by method at an ingress or a firewall could be bypassed.
- **Log masking** also covers a DSN without a user (`redis://:secret@host`), a password with a `/`, and the value after a secret's name in any spelling: `client_secret=x`, `PASSWORD="x"`, `"password": "x"` (also in escaped JSON), `X-Api-Key: x`.
- **`JwksKeyProvider` counts the age of the keys from the download.** A worker that took the document from the shared cache counted from the moment it read it, so a key the provider had withdrawn could stay valid for almost twice `ttlSeconds`.

### Fixed
- **Input that cannot be read is a `400`, not a `500`** with an error in the log: every `RequestExceptionInterface` of Symfony (`?limit=abc` for `getInt()`, an array where a text is expected, a body that is not JSON for `toArray()`).
- **`JwtAuthenticator` reads `scp` as a space separated string too**, which is what Microsoft Entra ID sends; the caller had no scopes before.
- **A replayed answer has its `Location` header.** `StoredResponse` has a fourth, optional argument for it. The table is unchanged; during a rolling update a replica with an older version answers a replay of such a request with `409` and `Retry-After`.
- An error `detail` that is not valid UTF-8 no longer turns the answer into a `500`.

### Added
- `JwksKeyProvider` implements `ResetInterface`: registered as a service, it renews the keys between requests, before they expire.

## [2.0.1] - 2026-12-22

### Fixed
- **A Kernel that compiles at boot resolves `%env()%` placeholders.** Without a warmed cache (or with the debug fallback) the container is used as it is, and the placeholders stayed text: a service configured with `%env(METRICS_TOKEN)%` got the placeholder instead of the value (so `/metrics` answered 401). The `warmup` path was not affected: the dumped container reads the environment when the service is built.

## [2.0.0] - 2026-12-22

PHP 8.6 and Symfony 8.2 are the minimum: a major version. What it asks of your code is in [UPGRADE.md](UPGRADE.md#1x-to-20).

### Changed
- **Requirements**: PHP `^8.6`, Symfony components `^8.2`, Doctrine DBAL `^4.6`. The core also replaces the `php82`, `php83`, `php85` and `php86` polyfills.
- **`#[\NoDiscard]`** on `Kernel::handle()`, `Retry::read()`, `Principal::from()` and the getters of `Env`.
- The default clocks and other test seams (`now`, `sleep`, `fetch`, `requestFactory`) are closures in the signature instead of `null`.
- Classes whose state is fixed at construction are `readonly` classes; `DbalIdempotencyStore` implements `ResetInterface`; `DbalIdempotencyStore::$ttlSeconds`, `$lockSeconds` and `IdempotencyMiddleware::$retryAfterSeconds` validate themselves.
- `JwksKeyProvider` parses its URI with `Uri\Rfc3986\Uri` (absolute `https` with a host) and downloads with TLS 1.2 or newer; a failed download is reported through PHP 8.6's stream error mode instead of the `@` operator.
- `Trust::apply()` refuses a `TRUSTED_HOSTS` entry that is not a host name; `Env` refuses a `NAME_FILE` path with a NUL byte.

### Performance
- The middleware chain has one closure per layer instead of two; the kernel resolves the state resetter once, at boot, and puts the matched route into the request attributes in one call.
- `Counter` and `Histogram` remember the storage keys of the label values they have seen (bounded per worker); a histogram encodes its labels once per observation instead of twice.
- `JwtAuthenticator` decodes the verified payload once instead of encoding the library's object to JSON and decoding it again.
- `DbalIdempotencyStore`: a new key costs one statement instead of two, a repeated key two instead of three or four (the kept answer is read with the state).
- The dumped container carries no doc comments.

### Quality
- PHPStan with bleeding edge, the PHPUnit and deprecation rules, and stricter checks (callable signatures, too wide return types, uninitialized properties); php-cs-fixer with PER-CS 3.0, the PHP 8.5 and PHPUnit 11 migration sets and more risky rules; PHPUnit fails on incomplete tests, an empty suite and its own notices and warnings too. `composer ci` runs `composer validate --strict` first.
- `ArchitectureTest` also checks that a class whose every property is readonly is a readonly class, that nothing is suppressed with `@` (one documented exception), that no parameter is implicitly nullable, and which methods carry `#[\NoDiscard]`.
- CI, the smoke test (FrankenPHP 1.14, APCu 5.2), the benchmark and the release run PHP 8.6.

### Documentation
- Production: recommended `php.ini` settings for PHP 8.6. Contributing: running the checks in a PHP 8.6 container.

## [1.0.6] - 2026-12-17

A security release after a third review (vulnerability review, modern PHP, performance). No API change.

### Security
- **The masking of secrets in log texts took quadratic time**: a text of `eyJ-eyJ-...` made the JWT pattern restart at every position (200 KB took 3.6 s of CPU, a megabyte took minutes), so any request-derived text in a log line or exception message could stall a worker. The patterns are linear now (a JWT can only start where a run of its characters starts), a text is cut at 16 KiB before masking, and when PCRE gives up the text is withheld instead of being logged unmasked.
- **`JwksKeyProvider` shares its APCu document per provider URI** (a hash of the URI is part of the default key prefix). Two services or two providers in one FrankenPHP process used to share one document, so one could plant the keys the other accepts. A document without a usable key no longer replaces the keys that work, and only a `200` answer counts as a document.
- **A route's `_scopes` that is not a list of names fails closed**: it is refused when the container is built (`warmup`), and a request is answered `403` if one gets through (it used to mean "no scope needed"). `_public` and `_idempotent` must be true or false.
- **`IdempotencyMiddleware` before `AuthMiddleware` is refused at boot**: before authentication every caller shares one key space (the client address), so one caller could be replayed another's stored response.
- Log masking also covers the keys `private_key`, `jwt`, `signature` and `session`.

### Changed
- `ProcessMetricsEndpoint` reads a request head in slices of a fifth of a second, so a slow peer holds the process for about a second in all.
- `#[\SensitiveParameter]` on the DSN of `ConnectionFactory::create()` and the token of `MetricsController`; `JsonStdoutLogger` builds its timestamp with `DateTimeImmutable::createFromTimestamp()`; the request id middleware makes one `random_bytes()` call instead of three.

### Documentation
- Production: the compiled cache is code (do not let the runtime user write it), the body limit belongs at the edge, `TRUSTED_PROXIES=REMOTE_ADDR`. Database: `sslmode`.

## [1.0.5] - 2026-11-23

### Changed
- `doctrine/dbal` is `^4.5` again (4.6 is tested in CI and is what gets installed): an automatic update had raised the minimum to 4.6, which nothing in the core needs, and which would have forced it on everyone who uses the library. Dependabot no longer raises the minimums (`versioning-strategy: increase-if-necessary`).

## [1.0.4] - 2026-11-23

### Fixed
- **`Retry` no longer repeats a connect failure that cannot get better**: a wrong password, an unknown database or role, no `pg_hba.conf` entry (PostgreSQL reports them all as SQLSTATE 08006, so the message text decides) fail at once. 1.0.3 repeated them three times. A server that is away, starting up or refusing connections is still repeated, for any work.

## [1.0.3] - 2026-11-23

### Fixed
- **`Retry` repeats a failure to connect for any work**, idempotent or not: nothing ran, so repeating is safe, and a server that is starting up (57P03) or a database that is restarting no longer fails a write at once. It connects on its own before each attempt, and counts the repeat with the reason `connection_lost`. (PostgreSQL reports every connect failure, a wrong password or an unknown database included, as SQLSTATE 08006, so these are repeated three times too.)
- **`WorkerRunner` prepares the response before sending it** (`Response::prepare()`): no body for `HEAD`, `204` and `304`, and the `Content-Length` that matches the content.
- **`CompilationCache` removes the container and route files of earlier warmups** after it has written the new manifest.
- **`ProcessMetricsEndpoint` writes its answer within the same second** a request head may take; a peer that sends a request and never reads the answer can no longer hold the process.

## [1.0.2] - 2026-11-23

A bug-fix release after a second independent review. No API change.

### Fixed
- **`Retry` retries a lock timeout** (SQLSTATE 55P03, `lock_timeout`), as its documentation says: DBAL has no exception class for it, so it used to fail at the first attempt. It is counted with the reason `retryable`.
- **`DatabaseReadinessCheck` closes the connection when its probe fails**, so a dead connection DBAL did not notice (a reset by the peer) cannot keep `/readyz` failing until the pod is restarted.
- **`WorkerRunner` closes every output buffer a request left open** (a controller that called `ob_start()` and not `ob_end_*()`); only one was closed before, and the next request ran inside the leaked buffer.
- **`IdempotencyMiddleware` sends the answer when keeping it fails** (the database went away after the work was done) instead of a `500` that invites a duplicate.
- **Log messages mask `password=`, `token=`, `access_token=`, `api_key=` and `secret=` values** in query strings and texts, and a password that contains an `@` in a connection URL is masked up to the last one.
- `Env::bool()` ignores whitespace around the value.

### Documentation
- The idempotency table is not purged by the store: the guide says how. The consumers page says that `ConsumerRunner` does not call `ConnectionLifecycle::beginRequest()`.

## [1.0.1] - 2026-11-19

No change to the library code.

### Documentation
- `guide/database.md`: a stray fragment in the first sample's comment is removed. `guide/worker-mode-pitfalls.md`: a service that implements `ResetInterface` needs no autoconfiguration.
- The README shows the Anthropic CVP badge.

## [1.0.0] - 2026-11-18

The public API (see STABILITY.md) is now covered by SemVer. The release follows an independent review of the whole library; what it found is fixed below.

### Fixed
- **`ProcessMetricsEndpoint` checked its address list against `127.0.0.1` for every client**, so a list that named the cluster network matched nobody, and a list with `127.0.0.1` admitted everybody. It uses the address of the connected client now. The head of a request must also arrive within one second in all (before, one second per read).
- **A middleware that throws is answered at its own layer.** The middleware around it ran no more, so the `500` had no request id and no security headers and was not counted by the metrics.
- **`JwksKeyProvider` leaves a provider that failed alone for `minRefetchSeconds`**; with the keys expired and the provider down, every request used to try the download again (the worker that held the lock waited up to 3 seconds each time). One key the library cannot use (an unsupported curve) no longer takes the other keys with it.
- **`DbalIdempotencyStore`: a request that lost its claim** (it ran longer than `lockSeconds` and another request took the key over) no longer finishes or deletes the claim of the other one.
- The `Bearer` scheme is matched without regard to case (RFC 9110).

### Changed
- Services that implement `ResetInterface` are reset after every request without a tag, synthetic ones included; the README no longer asks for `ResetPass::TAG` (an `@internal` class).
- `IdempotencyMiddleware` does not keep `408`, `425` and `429` answers.
- The default of `TRUSTED_HOSTS` is stated where it is described: empty means any `Host` is accepted.
- STABILITY.md lists the constructor parameters that are seams for tests (`now`, `sleep`, `fetch`, `handleRequest`) as not covered. SECURITY.md: only the latest release is supported.

### Documentation
- `guide/failure-behaviour.md`: what happens when the database is away for several seconds, with the PgBouncer settings that decide how long a request waits (measured in the demo with a failure injection under load).

## [0.7.0] - 2026-11-10

No change to the library code. This release is about how it is checked and how it is delivered.

### Added
- **Releases are attested.** A pushed `v*` tag builds the source archive and a CycloneDX SBOM of the runtime dependencies, signs the build provenance of both with GitHub's OIDC identity, and attaches them to the release (`gh attestation verify <file> --repo slimfony/core`).
- **Fuzz tests** (seeded, so a failure reproduces) for the parsers that take outside input: the JWT header and signature (`alg`, `kid`, nesting, junk, one changed character in the claims), `Env`, and the metric storage keys.
- `SECURITY.md` has the supported-versions table and how to verify a release.

### Changed
- **CI also runs the oldest dependencies `composer.json` allows** (`--prefer-lowest`, PHP 8.4), next to the newest ones on PHP 8.4 and 8.5.
- **Line coverage is checked: the build fails below 95%** (it is 95.9%), and the coverage table is in the job summary.

## [0.6.0] - 2026-11-10

### Changed
- **Breaking: `WorkerRunner` takes its garbage-collection settings as one object.** The parameters `gcEvery`, `deferGc`, `gcRootsThreshold`, `gcRuns` and `gcCollected` are replaced by `gc: new GarbageCollection(every:, deferred:, rootsThreshold:, runs:, collected:)` (see UPGRADE.md). The constructor had eleven parameters, five of them for one concern; the parameter names are part of the API, so this is the time to group them.
- The constructors of `Counter`, `Gauge` and `Histogram` are marked `@internal`: make them with `MetricsRegistry`.

### Documentation
- **The README is shorter, the chapters are in `guide/`** (production, database, metrics and health, authentication, consumers, reliable processing, failure behaviour, sizing, worker mode pitfalls). The README keeps the idea, the quickstart, the overview and the performance figures. The tests run the code samples of the guide and check that every link to a file works.
- `STABILITY.md` (what SemVer covers: the `@api` classes and the contracts that are not classes; what it does not; the deprecation rule; the supported versions), `UPGRADE.md`, `CONTRIBUTING.md`, `CODE_OF_CONDUCT.md`, issue and pull request templates.

## [0.5.0] - 2026-11-10

### Added
- **`Idempotency\IdempotencyMiddleware`**: `Idempotency-Key` for the routes marked `_idempotent: true` (`POST` and `PATCH`). The first answer is kept and sent again for the same request (`Idempotent-Replayed: true`); a different request with the same key is `422`, the same one while the first runs is `409` with `Retry-After`; a `5xx` or an exception is not kept; keys belong to the caller. The `IdempotencyStore` contract has a database implementation (`DbalIdempotencyStore`, `TABLE_SQL`); the request attribute `Attributes::IDEMPOTENCY_KEY` lets a handler guard its own effect with a unique column.
- **Tracing context.** `RequestIdMiddleware` gives every request a span id of its own (`Attributes::SPAN_ID`, logged as `span_id`) and an outgoing `traceparent` (`Attributes::TRACEPARENT`): the same trace, this request's span as the parent, the sampling flags of the caller (a new trace is sampled). Put it on the calls the service makes and the next service continues the trace; an OpenTelemetry SDK can export the spans.
- `Retry` handles a database failover: a server that refuses the work because it is read-only (SQLSTATE 25006, the old primary or a standby) or still starting up (57P03) is retried on a new connection, for any work, idempotent or not (the statement was refused before it ran). Counted with the reason `failover`. A connection that could not be made (`ConnectionException`) is now treated like a lost one.

### Changed
- **`BodySizeLimitMiddleware` limits a body without a declared length too** (a chunked body, whose size the web server does not announce): it is read up to the limit plus one byte, and answered with 413 beyond that. Before, only a declared `Content-Length` was checked.
- **Log messages mask `Bearer`, `Basic` and JWT values** wherever they stand in a text, not only passwords inside URLs.
- `Histogram` no longer stores a separate count: it is the sum of the buckets when the metrics are rendered (one APCu write less per observation, and the cumulative buckets can never be ahead of the count within one scrape). Not measurable in the benchmark, so it is a simplification, not a speed-up. A count key that an older version left in APCu is ignored.

### Fixed
- `JwksKeyProvider` and `CompilationCache` no longer let PHP write a warning for a failure they already report by an exception (an unreachable key provider, a cache directory that cannot be created).

### Documentation
- README "Failure behaviour and restarts": what the core does when something goes wrong (a table of the cases), what is left to the platform (timeouts, load shedding, the graceful shutdown of a pod) and what the core leaves out on purpose.
- README "When to use it": the kinds of service the core is for (a resource server, an intake endpoint with an outbox, a consumer that shares the service's code, many small services with one set of rules) and what it is not for.
- README "Sizing": the garbage collector never ran in the demo's load, with or without `deferGc`; it is insurance for code that builds reference cycles.

## [0.4.0] - 2026-11-09

### Added
- `WorkerRunner` `deferGc`: the cycle collector is off while a request is handled and runs between requests (when `gcRootsThreshold` possible cycles have piled up), so no response pays for it. Optional counters `gcRuns` and `gcCollected`.
- `Observability\ProcessMetricsEndpoint`: lets Prometheus read the metrics of a command line process (relay, consumer) over a tiny non-blocking `GET /metrics` listener, polled between units of work; access is decided by `MetricsController`.
- `Retry` counts the operations that failed after all attempts in an optional second counter (`exhausted`, same `reason` label), and the pause between attempts is configurable (`backoffMicros`).
- `JwksKeyProvider::warmUp()`: loads the keys at worker start.

### Documentation
- README: chapters on reliable processing (outbox, leases, idempotent handlers, sweeper, deadlock prevention) and sizing (workers per core, garbage collection, classic mode).

### Fixed
- `JwksKeyProvider`: a worker that starts while another thread fetches the first JWKS document waits for it (`coldStartWaitSeconds`, 3 s) instead of failing its first requests with 401.
- `WorkerRunner` in FrankenPHP's classic mode (no worker script): `frankenphp_handle_request()` exists there and throws, so the runner now serves the one request instead of failing.

## [0.3.0] - 2026-11-05

### Added
- `Kernel::get()`: a public service of the container for code that runs without an HTTP request.
- `Worker\ConsumerRunner`: the loop of a non-HTTP process (reset after every message, message and memory limits, stop on SIGTERM or SIGINT).
- `Observability\Gauge` and `MetricsRegistry::gauge()`.
- `Retry` counts its retries in an optional counter (`db_retries_total`, label `reason`).

### Changed
- `Observability\Storage` gains `set()`; custom implementations must add it.

## [0.2.0] - 2026-11-05

### Added
- JWT bearer authentication (`Auth\Jwt\*`): `JwtAuthenticator`, `JwtConfiguration`, `JwksKeyProvider` (JWKS shared in APCu), `StaticKeyProvider`. Optional dependency `firebase/php-jwt`; a token that verified is remembered for 30 seconds.
- Benchmark scenarios with real RS256, ES256 and EdDSA tokens.
- Logo, avatar and social preview image (`assets/`).

## [0.1.0] - 2026-11-05

First tagged release: the foundation of the core. Pre-1.0: only classes marked `@api` are covered by SemVer, and they may still change.

### Added
- `Kernel`: compiled router and container, middleware chain, `application/problem+json` errors (400, 404, 405, 413, 500), synthetic services.
- Middleware: `RequestIdMiddleware` (request id and trace id), `SecurityHeadersMiddleware`, `BodySizeLimitMiddleware`.
- `WorkerRunner` and `StateResetter`: FrankenPHP worker loop with max requests, memory limit, fail-fast on reset errors.
- Build-time warmup: `vendor/bin/slimfony warmup` (`ContainerCompiler`, `CompilationCache`).
- `Config\Env` (typed, `NAME_FILE` secrets) and `Config\Trust` (trusted proxies and hosts).
- `Log\JsonStdoutLogger` with request correlation and secret redaction.
- Database: `ConnectionFactory`, `ConnectionLifecycle` (leaked transactions, idle connections), `Retry`.
- Observability: `MetricsRegistry` with boot-time declared `Counter`/`Histogram`, `ApcuStorage`, `MetricsMiddleware`, protected `MetricsController` (Prometheus text format).
- Health: `LivenessController` (`/healthz`), `ReadinessController` (`/readyz`, cached), `ReadinessCheck`, `DatabaseReadinessCheck`.
- `ConnectionLifecycle` can count leaked transactions (`db_transactions_leaked_total`).
- Auth: `Authenticator` contract, `Principal`, `AuthMiddleware` (deny by default, `_public`, `_scopes`). The Kernel now matches the route before the middleware chain runs, so middleware sees the matched route and its defaults; routing failures are still answered through the chain.
- `composer bench`: per-request latency percentiles of the core; CI guards the p95 at 250 µs (goal: below 1 ms).
- Exception hierarchy: `SlimfonyException`, `ConfigurationException`, `BuildException`, `HttpException`.
- CI: PHP 8.4 and 8.5, real PostgreSQL, FrankenPHP worker smoke test, Codecov, weekly outdated check.
- Quality gates: PHPStan level max, php-cs-fixer (PER-CS and PHP 8.4 risky sets), architecture tests (strict_types, final, `#[\Override]`, typed constants, `@api`/`@internal`, declared dependencies only), random-order tests, executable README samples.
- Supply chain: GitHub Actions pinned to commit SHAs, Dependabot, weekly outdated-dependency check, `composer audit` in CI.

[Unreleased]: https://github.com/slimfony/core/compare/v2.0.3...HEAD
[2.0.3]: https://github.com/slimfony/core/compare/v2.0.2...v2.0.3
[2.0.2]: https://github.com/slimfony/core/compare/v2.0.1...v2.0.2
[2.0.1]: https://github.com/slimfony/core/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/slimfony/core/compare/v1.0.6...v2.0.0
[1.0.6]: https://github.com/slimfony/core/compare/v1.0.5...v1.0.6
[1.0.5]: https://github.com/slimfony/core/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/slimfony/core/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/slimfony/core/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/slimfony/core/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/slimfony/core/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/slimfony/core/compare/v0.7.0...v1.0.0
[0.7.0]: https://github.com/slimfony/core/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/slimfony/core/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/slimfony/core/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/slimfony/core/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/slimfony/core/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/slimfony/core/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/slimfony/core/releases/tag/v0.1.0
