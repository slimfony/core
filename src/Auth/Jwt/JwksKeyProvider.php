<?php

declare(strict_types=1);

namespace Slimfony\Core\Auth\Jwt;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Psr\Log\LoggerInterface;
use Slimfony\Core\Exception\ConfigurationException;
use Symfony\Contracts\Service\ResetInterface;
use Uri\Rfc3986\Uri;

/**
 * Keys from the identity provider's JWKS endpoint.
 *
 * - The JWKS document is shared between all worker threads in APCu; each worker keeps the parsed keys in memory, so a
 *   request never parses a key or touches the network.
 * - A key id that is not known triggers a refetch (the provider rotated its keys), at most once per
 *   $minRefetchSeconds, so an attacker sending random key ids cannot make the service hammer the provider.
 * - A worker that starts with nothing while another thread is fetching the first document waits for it (up to
 *   $coldStartWaitSeconds) instead of failing its first requests. warmUp() does this at boot.
 * - The keys are fetched again $ttlSeconds after the provider sent them, so a key it withdrew is refused after that long at most.
 *   Registered as a service, the provider does that between requests (reset()), shortly before it is due, so no caller waits for it.
 * - If the provider is unreachable the keys already loaded keep working (stale if error), for as long as it stays unreachable.
 * - Only https endpoints (TLS 1.2 or newer, verified certificate), a 3 second timeout and a 256 KiB size limit by default.
 *
 * @api
 */
final class JwksKeyProvider implements KeyProvider, ResetInterface
{
    private const int MAX_BYTES = 262_144;
    /** the part of the time to live after which reset() refreshes the keys, before a request has to */
    private const float REFRESH_AHEAD = 0.8;
    private const array DEFAULT_ALGORITHM_BY_KEY_TYPE = ['RSA' => 'RS256', 'EC' => 'ES256', 'OKP' => 'EdDSA'];

    /** @var array<string, Key> parsed keys of this worker */
    private array $keys = [];
    private float $loadedAt = 0.0; // when the provider sent the document these keys come from
    private float $lastRefetchAt = 0.0; // when the provider was last asked, by this worker or by the one whose document it took
    private readonly string $keyspace;
    private float $failedAt = -\INF; // when the provider last failed to answer: no new attempt for minRefetchSeconds

    /**
     * @param \Closure(string): string $fetch returns the JWKS JSON document of a URI; defaults to a bounded HTTPS GET
     * @param \Closure(): float        $now   seconds; defaults to microtime(true)
     */
    public function __construct(
        private readonly string $jwksUri,
        private readonly ?LoggerInterface $logger = null,
        private int $ttlSeconds = 600 { set => $value >= 1 ? $value : throw new \InvalidArgumentException('ttlSeconds must be at least 1.'); },
        private int $minRefetchSeconds = 30 { set => $value >= 0 ? $value : throw new \InvalidArgumentException('minRefetchSeconds must not be negative.'); },
        private readonly string $cachePrefix = '',
        private float $coldStartWaitSeconds = 3.0 { set => $value >= 0 ? $value : throw new \InvalidArgumentException('coldStartWaitSeconds must not be negative.'); },
        private readonly \Closure $fetch = self::download(...),
        private readonly \Closure $now = static function (): float {
            return microtime(true);
        },
    ) {
        $uri = Uri::parse($jwksUri);
        if (null === $uri || 'https' !== $uri->getScheme() || \in_array($uri->getHost(), [null, ''], true)) {
            throw new ConfigurationException('The JWKS URI must be an absolute https URI.');
        }
        // the shared APCu document belongs to one provider: another service (or another provider) in the same process must not share it
        $this->keyspace = '' !== $cachePrefix ? $cachePrefix : 'slimfony_jwks_' . substr(hash('sha256', $jwksUri), 0, 12) . ':';
        if (!\extension_loaded('apcu') || !filter_var(\ini_get('apc.enabled'), \FILTER_VALIDATE_BOOLEAN)) {
            throw new ConfigurationException('JwksKeyProvider shares the keys through APCu: enable the apcu extension (apc.enabled=1).');
        }
    }

    /**
     * Loads the keys now (at worker start), so the first request does not wait for the provider.
     */
    public function warmUp(): void
    {
        if ([] === $this->keys) {
            $this->load(($this->now)(), $this->ttlSeconds);
        }
    }

    /**
     * Runs after the response of every request: when the keys are about to expire they are refreshed here, where no caller waits.
     */
    #[\Override]
    public function reset(): void
    {
        $now = ($this->now)();
        $due = $this->ttlSeconds * self::REFRESH_AHEAD;
        if ([] !== $this->keys && $now - $this->loadedAt >= $due) {
            $this->load($now, $due);
        }
    }

    #[\Override]
    public function keyFor(string $keyId): ?Key
    {
        $now = ($this->now)();

        if ([] === $this->keys || $now - $this->loadedAt >= $this->ttlSeconds) {
            $this->load($now, $this->ttlSeconds);
        } elseif (!isset($this->keys[$keyId]) && $now - $this->lastRefetchAt >= $this->minRefetchSeconds) {
            $this->load($now, $this->minRefetchSeconds); // unknown key id: the provider may have rotated its keys
        }

        return $this->keys[$keyId] ?? null;
    }

    /**
     * @param float $maxAge seconds; the shared document is good enough when it is younger, otherwise the provider is asked
     */
    private function load(float $now, float $maxAge): void
    {
        $shared = $this->shared();
        if (null !== $shared && $now - $shared['at'] < $maxAge) {
            $this->lastRefetchAt = $shared['at'];
            $this->adopt($shared['json'], $shared['at']);

            return;
        }

        if ($now - $this->failedAt < $this->minRefetchSeconds) {
            return; // the provider failed a moment ago: no request waits for it again, the keys already loaded are used
        }

        // one worker fetches, the others keep using what they have (no thundering herd on the provider)
        if (apcu_add($this->keyspace . 'lock', 1, 10)) {
            $this->lastRefetchAt = $now;
            try {
                $fetched = ($this->fetch)($this->jwksUri);
                $this->adopt($fetched, $now);
                apcu_store($this->keyspace . 'doc', ['json' => $fetched, 'at' => $now]);
            } catch (\Throwable $e) {
                $this->failedAt = $now;
                $this->logger?->warning('JWKS refresh failed, keeping the keys already loaded: {error}', ['error' => $e::class]);
                if ([] === $this->keys && null !== $shared) {
                    $this->adopt($shared['json'], $shared['at']); // an expired document is better than none
                }
            } finally {
                apcu_delete($this->keyspace . 'lock');
            }
        } elseif ([] === $this->keys) {
            $this->adoptWhenPublished($shared, $now);
        }
    }

    /**
     * Another thread is fetching and this one has nothing: wait for the document (bounded), or take an expired one.
     *
     * @param array{json: string, at: float}|null $shared
     */
    private function adoptWhenPublished(?array $shared, float $start): void
    {
        while (null === $shared && ($this->now)() - $start < $this->coldStartWaitSeconds) {
            usleep(20_000);
            $shared = $this->shared();
        }
        if (null !== $shared) {
            $this->adopt($shared['json'], $shared['at']);
        }
    }

    /**
     * The document all workers share and when the provider sent it, null when there is none (or it is not ours).
     *
     * @return array{json: string, at: float}|null
     */
    private function shared(): ?array
    {
        $shared = apcu_fetch($this->keyspace . 'doc');
        $json = \is_array($shared) ? ($shared['json'] ?? null) : null;
        $at = \is_array($shared) ? ($shared['at'] ?? null) : null;

        return \is_string($json) && \is_float($at) ? ['json' => $json, 'at' => $at] : null;
    }

    private function adopt(string $json, float $fetchedAt): void
    {
        $document = json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
        $keys = \is_array($document) && \is_array($document['keys'] ?? null) ? $document['keys'] : [];

        $usable = [];
        foreach ($keys as $jwk) {
            if (!\is_array($jwk) || !\is_string($jwk['kid'] ?? null) || 'enc' === ($jwk['use'] ?? null)) {
                continue; // a key we cannot address, or one meant for encryption
            }
            $type = $jwk['kty'] ?? null;
            if (!isset($jwk['alg']) && \is_string($type) && isset(self::DEFAULT_ALGORITHM_BY_KEY_TYPE[$type])) {
                $jwk['alg'] = self::DEFAULT_ALGORITHM_BY_KEY_TYPE[$type];
            }
            $usable[] = $jwk;
        }

        $parsed = [];
        foreach ($usable as $jwk) {
            try { // a key this library cannot use (an unsupported curve) must not take the others with it
                $parsed += array_map(PreparedKey::of(...), JWK::parseKeySet(['keys' => [$jwk]]));
            } catch (\Throwable $e) {
                $this->logger?->warning('JWKS key skipped: {error}', ['error' => $e::class, 'kid' => $jwk['kid']]);
            }
        }
        if ([] === $parsed) { // an empty or unusable document must not replace the keys that work
            throw new \UnexpectedValueException('The JWKS document has no usable key.');
        }
        $this->keys = $parsed;
        $this->loadedAt = $fetchedAt;
    }

    private static function download(string $uri): string // @phpstan-ignore method.unused (the default of $fetch)
    {
        $context = stream_context_create([
            'http' => ['timeout' => 3, 'follow_location' => 0],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
            'stream' => ['error_mode' => \StreamErrorMode::Silent], // a failure is reported by the exception below, not by a PHP warning in the log
        ]);
        $body = file_get_contents($uri, false, $context, 0, self::MAX_BYTES);
        $status = http_get_last_response_headers()[0] ?? '';

        return false === $body || 1 !== preg_match('#^HTTP/\S+ 200\b#', $status) ? throw new \RuntimeException('JWKS download failed.') : $body;
    }
}
