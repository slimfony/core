# Contributing

Thank you for looking at slimfony/core. Please read [GUIDELINES.md](GUIDELINES.md) first: it says what the core is for, what it will not grow into, and the rules every change follows (section 6, *Definition of done*, is binding).

## Setting up

The core needs PHP 8.6 with the `ctype`, `mbstring`, `pdo_sqlite` and `apcu` extensions (`pdo_pgsql`, `sodium` and `openssl` for the database and JWT tests).

```
composer install
composer ci
```

`composer ci` runs `composer validate --strict`, the tests (PHPUnit fails on any warning, notice, deprecation or risky test), PHPStan at level max with bleeding edge, strict, PHPUnit and deprecation rules, and the code style check (PER-CS 3.0 and the PHP 8.5 migration sets, risky rules included); a change is ready when it exits with 0. Check the exit code, not the last line of output. The tests that need a real database run when `TEST_DATABASE_URL` is set (CI always sets it), for example `pdo-pgsql://postgres:postgres@127.0.0.1:5432/slimfony_test`; the tests that need APCu want `php -d apc.enable_cli=1`. Without them those tests are skipped, not failed. JWT tests generate keys with OpenSSL; if that fails on your machine, point `OPENSSL_CONF` at an existing `openssl.cnf`.

### On a machine with an older PHP

Run the checks in a container instead (copy the code in; do not bind-mount it if your Docker engine is slow with mounted drives). A `Dockerfile` next to a checkout, outside the repository:

```dockerfile
FROM dunglas/frankenphp:1.14.2-php8.6-trixie
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN install-php-extensions pdo_pgsql pdo_sqlite sodium zip mbstring pcntl
# APCu 5.2.0 is the first release for PHP 8.6; the image has no PECL, so it is built from the release archive
RUN set -eux; apt-get update; apt-get install -y --no-install-recommends $PHPIZE_DEPS git unzip; \
    curl -fsSL https://github.com/krakjoe/apcu/archive/refs/tags/v5.2.0.tar.gz -o /tmp/apcu.tgz; \
    echo "e01d1d9398dfd3e156b8bde36da054711734ab8ee04e1bac9bdb84bf153c3a5c  /tmp/apcu.tgz" | sha256sum -c -; \
    tar -xzf /tmp/apcu.tgz -C /tmp; cd /tmp/apcu-5.2.0; phpize && ./configure --enable-apcu && make -j"$(nproc)" && make install; \
    docker-php-ext-enable apcu; echo "apc.enable_cli=1" > "$PHP_INI_DIR/conf.d/zz-apcu-cli.ini"
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_ROOT_VERSION=2.0.x-dev
WORKDIR /app
COPY composer.json ./
RUN composer update --no-interaction --prefer-dist --no-autoloader --no-scripts
COPY . .
RUN composer dump-autoload --optimize
```

```
docker build -t slimfony-qa -f ../qa/Dockerfile .     # with a .dockerignore (or Dockerfile.dockerignore) that leaves out vendor/ and .git/
docker run --rm slimfony-qa sh -c 'composer ci; echo "exit=$?"'
docker run --rm slimfony-qa composer bench -- --max-p95-us=250
```

Rebuild the image after each change. For the PostgreSQL tests, start `postgres:17` on a Docker network and pass `-e TEST_DATABASE_URL=pdo-pgsql://postgres:postgres@<container>:5432/slimfony_test`.

## A change

- Keep it small, and keep the library small: a new dependency or abstraction has to earn its place (GUIDELINES section 1). Deleting code is welcome.
- Behaviour is tested, deterministically and few; reuse `tests/Support`. The samples in the README and in the guide are executed by `tests/ReadmeTest.php` (and its links are checked), so they must keep working.
- Public changes go into the `[Unreleased]` part of the CHANGELOG, and a breaking one also into UPGRADE.md. See [STABILITY.md](STABILITY.md) for what counts as public.
- Commit messages say what and why in the first line. One topic per commit; the CI must be green.

## Reporting

A bug or an idea: open an issue with what you did, what you expected and what happened. A vulnerability: not as an issue; follow [SECURITY.md](SECURITY.md).

By taking part you agree to the [Code of Conduct](CODE_OF_CONDUCT.md).