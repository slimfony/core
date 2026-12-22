# Production

[Back to the README](../README.md)

Compile once when the image is built, not in every worker:

```
vendor/bin/slimfony warmup config/services.php config/routes.php var/cache
```

Workers then only `require` the dumped container and route table (shared by opcache). A broken configuration fails the warmup, so it never ships. Without a cache, or with `APP_DEBUG=1`, the Kernel compiles at boot, which is fine for development.

| Variable | Read by | Meaning |
|---|---|---|
| `APP_DEBUG` | `index.php` | `1` shows exception class and message in 500 responses. Default off. |
| `LOG_LEVEL` | `index.php` | Minimum log level, default `info`. |
| `MAX_REQUESTS` | `index.php` | Restart the worker after N requests, `0` = never. |
| `TRUSTED_PROXIES` | `Config\Trust` | Comma separated IPs/CIDRs of your ingress or load balancer. Without it `X-Forwarded-*` is ignored and the client IP is the ingress. |
| `TRUSTED_HOSTS` | `Config\Trust` | Comma separated exact host names; any other `Host` gets a 400. Empty (the default) accepts any `Host`: set it where the service can be reached with a `Host` you did not choose. |
| `METRICS_TOKEN` | `MetricsController` | Bearer token for `/metrics`, at least 16 characters. |
| `JWT_ISSUER`, `JWT_AUDIENCE`, `JWT_JWKS_URI` | `index.php` (JWT sample) | Expected `iss`, expected audience and the JWKS endpoint of the identity provider. |
| `<NAME>_FILE` | `Config\Env` | For any `NAME`: read the value from this file (Docker/Kubernetes secrets). |

Never put secret values into `services.php`: use `%env(NAME)%`, so the dumped cache only ever holds the placeholder.

Three more settings that decide how safe a deployment is:

- **The compiled cache is code.** Container and routes are `require`d, with no integrity check: build them (`slimfony warmup`) as one user and run the service as another that can read the cache directory but not write to it (a read-only root file system does the same). If the runtime user can write there, any file-write bug becomes persistent code execution.
- **A limit on the request body belongs at the edge.** PHP parses `POST` forms and multipart bodies (and, with Symfony 8.2, `PUT`, `PATCH` and `DELETE` bodies when the `Request` is created) before `BodySizeLimitMiddleware` runs, so the middleware is the second line: set `request_body max_size` in the web server and `post_max_size` in PHP.
- **`TRUSTED_PROXIES=REMOTE_ADDR` trusts whoever connects.** Use it only when nothing but the proxy can reach the service (a network policy); otherwise a forged `X-Forwarded-For` becomes the client address that the metrics address list and the idempotency key space see.


## PHP settings

A starting point for the production `php.ini` of a service on PHP 8.6 (FrankenPHP reads `$PHP_INI_DIR/conf.d/*.ini`). Every name and default below was checked against PHP 8.6.1; start from `php.ini-production` and change only these:

```ini
; OPcache is part of PHP 8.6 itself; the worker keeps the compiled code for its whole life
opcache.enable = 1
opcache.memory_consumption = 256         ; MB, default 128
opcache.interned_strings_buffer = 32     ; MB, default 8: Symfony's container and route table hold many strings
opcache.max_accelerated_files = 20000    ; default 10000
opcache.validate_timestamps = 0          ; the image is immutable: never stat files (restart to deploy)
opcache.jit = tracing                    ; default disable
opcache.jit_buffer_size = 64M            ; the default size, used once the JIT is on

realpath_cache_size = 4096K
realpath_cache_ttl = 600                 ; seconds, default 120: paths do not change inside an image

expose_php = Off                         ; no X-Powered-By header
display_errors = Off
display_startup_errors = Off
log_errors = On
error_reporting = E_ALL
zend.assertions = -1                     ; production: assert() is compiled away (only settable in php.ini)
zend.exception_ignore_args = On          ; traces without arguments: arguments often hold secrets
error_include_args = Off                 ; the PHP 8.6 default: no arguments in error messages either

memory_limit = 128M                      ; per worker thread; size it with guide/sizing.md
post_max_size = 2M                       ; a little above BodySizeLimitMiddleware (1 MiB by default)
upload_max_filesize = 2M
max_input_vars = 1000
serialize_precision = -1                 ; the default: floats round-trip exactly in json_encode()
allow_url_fopen = On                     ; JwksKeyProvider downloads the keys with an https stream
allow_url_include = Off

apc.enabled = 1                          ; ApcuStorage and JwksKeyProvider
apc.shm_size = 64M
```

Notes:

- **Sessions are not used** by the core (services are stateless; see GUIDELINES), so `session.*` needs nothing. PHP 8.6 already defaults to `session.use_strict_mode = 1`, `session.cookie_httponly = 1` and `session.cookie_samesite = Lax`; keep them if an application starts a session anyway.
- **`opcache.preload`** buys little in worker mode: a worker loads every class once and keeps it. It still shortens the first request of each worker; generate the preload file from the warmed cache if you want it, and set `opcache.preload_user` when the server starts as root.
- **`opcache.validate_timestamps = 0`** means a changed PHP file is not seen until the workers restart. That is the point in an image; in development keep the default.
