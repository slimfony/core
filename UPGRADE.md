# Upgrading

Each section lists what a change from the previous version asks of your code. The reasons and the other changes are in the [CHANGELOG](CHANGELOG.md).

## 1.x to 2.0

**Requirements.** PHP 8.6 (no other version), Symfony components `^8.2`, Doctrine DBAL `^4.6`. Run `composer update` in the service; nothing else is needed for the dependencies. Run `slimfony warmup` again (the dumped container changes).

**Signatures.**

- **The default closures of the clock and the other test seams are real defaults now**, not `null`: `now` of `JwtAuthenticator`, `JwksKeyProvider`, `ConnectionLifecycle`, `ReadinessController` and `DbalIdempotencyStore`, `sleep` of `Retry`, `fetch` of `JwksKeyProvider`, and `requestFactory` of `WorkerRunner`. Their type is `\Closure` instead of `?\Closure`: leave the argument out instead of passing `null`.

  ```
  // before
  new Retry($connection, sleep: null);
  // after
  new Retry($connection);
  ```

- **`#[\NoDiscard]` on `Kernel::handle()`, `Retry::read()`, `Principal::from()` and `Env::get()`, `string()`, `int()`, `bool()`**: PHP warns (`E_WARNING`) when the result is dropped. Use it, or write `(void)` in front of the call where dropping it is deliberate. `Retry::transactional()` has no such mark: work that only writes returns nothing.
- **Classes whose state is fixed when they are built are `readonly` classes**: `Kernel`, `Env`, `Trust`, `AuthMiddleware`, `StaticKeyProvider`, `RequestIdMiddleware`, `ConnectionLifecycleMiddleware`, `DatabaseReadinessCheck`, `MetricsController`, `MetricsMiddleware`, `ApcuStorage`, `Gauge`. They were final already; nothing changes for code that uses them.
- **`DbalIdempotencyStore` implements `ResetInterface`** (the kernel resets it after every request without a tag), and `ttlSeconds` and `lockSeconds` must be at least 1. `IdempotencyMiddleware`'s `retryAfterSeconds` must not be negative. Nonsense fails when the object is built.

**Behaviour.**

- **`JwksKeyProvider` parses its URI** (RFC 3986): it must be an absolute `https` URI with a host (`HTTPS://` is accepted now, `https:///path` is refused), and the download insists on TLS 1.2 or newer with a verified certificate.
- **A `TRUSTED_HOSTS` entry that is not a host name** (`https://api.example.com`, `api.example.com:443`, `api.example.com/x`) is refused by `Trust::apply()` with a `ConfigurationException`. Such an entry never matched a `Host` header, so every request was answered `400`.
- **`Env` refuses a `NAME_FILE` path that contains a NUL byte** with a `ConfigurationException` (PHP 8.6 would throw a `ValueError` from the file check).
- **The `Kernel` resolves the `StateResetter` when it is built**, so a container without it fails at boot instead of at the first `reset()` (a container compiled by the core always has it).
- **`JwtAuthenticator` decodes the claims from the verified token** instead of converting the library's object: a numeric claim beyond the 64-bit integer range is a float in `Principal::$claims` (it was a string).
- **`DbalIdempotencyStore` claims a key in one statement** (an `INSERT ... ON CONFLICT ... DO UPDATE ... WHERE` that also takes over an expired answer or claim) and reads a kept answer together with the state. The table stays the same; a custom `IdempotencyStore` is not affected.

## 0.7 to 1.0

Nothing breaks. What behaves differently:

- **A service that implements `ResetInterface` is reset after every request without a tag**, also an object handed to the kernel as a synthetic service (the request context, the connection lifecycle). A `->addTag(ResetPass::TAG)` that is still there does no harm.
- **A failing middleware is answered at its own layer**: the middleware around it still run, so the `500` has the request id and the security headers and is counted by the metrics.
- **`IdempotencyMiddleware` does not keep `408`, `425` and `429` answers** (like a `5xx`, they ask the client to try again).
- **The `Bearer` scheme of an `Authorization` header is matched without regard to case** (RFC 9110).
- **`ProcessMetricsEndpoint` checks the address list against the address of the client** that connected (it saw `127.0.0.1` for everyone before).

## 0.5 to 0.6

- **`WorkerRunner` takes its garbage-collection settings as one object.** The parameters `gcEvery`, `deferGc`, `gcRootsThreshold`, `gcRuns` and `gcCollected` are replaced by `gc: new GarbageCollection(...)` with the parameters `every`, `deferred`, `rootsThreshold`, `runs` and `collected`:

  ```
  // before
  new WorkerRunner($kernel, $logger, deferGc: true, gcRuns: $runs, gcCollected: $collected);
  // after
  new WorkerRunner($kernel, $logger, gc: new GarbageCollection(deferred: true, runs: $runs, collected: $collected));
  ```

## 0.4 to 0.5

- **`BodySizeLimitMiddleware` limits a body without a declared length too** (a chunked body): it is read up to the limit plus one byte and answered with `413` beyond that. A `POST`, `PUT`, `PATCH` or `DELETE` without `Content-Length` and with a body larger than the limit used to pass.
- **`Retry` retries more.** A connection that could not be made (`ConnectionException`) is treated like a lost one, and a server that refuses writes because it is read-only or starting up (SQLSTATE 25006, 57P03) is retried on a new connection. A new value of the `reason` label, `failover`, appears on `db_retries_total` and `db_retries_exhausted_total`.
- **Log messages mask `Bearer`, `Basic` and JWT values** wherever they stand.
- **`Histogram` stores no separate count.** Nothing to do; the count is the sum of the buckets when the metrics are rendered.

## 0.3 to 0.4

- Nothing breaks. New: `WorkerRunner` serves one request in FrankenPHP's classic mode, `ProcessMetricsEndpoint`, `JwksKeyProvider::warmUp()`, the `exhausted` counter of `Retry`.

## 0.2 to 0.3

- **`Observability\Storage` gains `set()`**; a custom implementation must add it.

After any upgrade run `vendor/bin/slimfony warmup` again (the compiled container is rebuilt from your configuration).