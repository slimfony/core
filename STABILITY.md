# Stability and support

slimfony/core follows [Semantic Versioning](https://semver.org). A breaking change to what is listed here is a new major version; every change is in the [CHANGELOG](CHANGELOG.md), and what a major version asks of your code is in [UPGRADE.md](UPGRADE.md).

## What is covered

- **The classes marked `@api`** in `src/`: their public constructors, methods, properties and constants. Constructor parameters are called by name in practice (`new Retry($connection, maxAttempts: 5)`), so **the names of parameters are part of the API**; adding a parameter at the end, with a default, is not a break.
- **`#[\NoDiscard]`** on a method (`Kernel::handle()`, `Retry::read()`, `Principal::from()`, the getters of `Env`) means its result is the reason to call it: PHP warns when a caller drops it. Where dropping it is deliberate (a test that only expects an exception), write `(void) $env->string('X');`. Adding the attribute to a method is not counted as a break; removing it is not either.
- **The contracts that are not classes:**
  - the *metrics the core creates itself*: `http_requests_total{method,route,status}` and `http_request_duration_seconds{method,route}` (the other counters, such as the retry counters, are made and named by you; the core only fixes their label: its values are `Retry::REASON_*`);
  - the *fields of a log line* (`ts`, `level`, `message`, `context`, `request_id`, `trace_id`, `span_id`);
  - the *shape of an error response*: RFC 9457 `application/problem+json` with `type`, `title`, `status`, `detail` (when there is one) and `request_id`;
  - the *request attributes* of `Http\Attributes` and the route defaults (`_controller`, `_public`, `_scopes`, `_idempotent`);
  - the *environment variables and files* the core reads (`Config\Env`, `Config\Trust`: `NAME_FILE`, `TRUSTED_PROXIES`, `TRUSTED_HOSTS`);
  - the command `vendor/bin/slimfony warmup` and its arguments.

## What is not covered

- Everything marked `@internal`, and everything not marked `@api`.
- The constructors of `Counter`, `Gauge` and `Histogram` (make them with `MetricsRegistry`).
- The constructor parameters that are seams for tests: `now` (the clock), `sleep` and `fetch` (the JWKS download), and `handleRequest` of `WorkerRunner`.
- The wording of log messages and of exception messages (match on the exception class, or on the codes and fields above).
- The layout of what the core stores for itself: APCu keys, the files of the compiled container and route cache (run `warmup` again after an upgrade), the table of `DbalIdempotencyStore` beyond what `TABLE_SQL` creates.
- Performance figures (the benchmark guard in CI protects them, but they are not a promise).
- `tests/Support` and `benchmarks/`.

## Deprecation

Something that is going to be removed is first marked `@deprecated` (with what to use instead) and kept for at least one minor version, and the CHANGELOG says so.

## Supported versions

| | |
|---|---|
| PHP | 8.6 (CI runs it with the highest and the lowest versions of the dependencies that composer.json allows). |
| Symfony components | `^8.2` (`http-foundation`, `routing`, `dependency-injection`). |
| Doctrine DBAL | `^4.6`; PostgreSQL is the database the retries and the failover handling are written and tested for. |
| FrankenPHP | worker mode and classic mode, 1.14 with PHP 8.6 (the smoke test in CI). |

Raising a minimum (a newer PHP, a new major or minor of a dependency that the code starts to need) is a new major version of the core, with the reasons in the CHANGELOG and what to do in UPGRADE.md. Within a major version the minimums stay where they are.

Security fixes go to the latest release. See [SECURITY.md](SECURITY.md) for how to report a vulnerability.