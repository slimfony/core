<?php

declare(strict_types=1);

namespace Slimfony\Core\Idempotency;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps the keys in one table of the service's database (the DDL is TABLE_SQL; it runs on PostgreSQL and SQLite).
 *
 * - A finished answer is kept for $ttlSeconds, then the key is free again.
 * - A claim that was never finished (the worker died) is taken over after $lockSeconds, so a key cannot block for ever.
 * - Every call is one statement of its own (no transaction of the caller is joined): an answer is kept only after the
 *   work is done. If the process dies between the two, the request runs again after the lock expires: for work that must
 *   never happen twice, the handler needs its own guard too (see Attributes::IDEMPOTENCY_KEY, a unique column).
 * - The body is kept as base64, followed by `:` and the base64 of the `Location` header when there is one: a character that
 *   base64 never contains, so the table needs no column of its own for it.
 * - A new key costs one statement (the claim, which also takes over an expired row); a repeated key one more, which
 *   also reads the kept answer, so stored() right after begin() needs no query.
 *
 * @api
 */
final class DbalIdempotencyStore implements IdempotencyStore, ResetInterface
{
    public const string TABLE_SQL = <<<'SQL'
        CREATE TABLE IF NOT EXISTS idempotency_keys (
            idempotency_key TEXT PRIMARY KEY,
            fingerprint     TEXT NOT NULL,
            state           TEXT NOT NULL,
            response_status INTEGER,
            response_body   TEXT,
            content_type    TEXT,
            created_at      BIGINT NOT NULL
        )
        SQL;

    /** claims the key, or takes over a row whose answer or claim has expired; affects no row while the key is in use */
    private const string CLAIM_SQL = <<<'SQL'
        INSERT INTO idempotency_keys (idempotency_key, fingerprint, state, created_at) VALUES (?, ?, 'working', ?)
        ON CONFLICT (idempotency_key) DO UPDATE
            SET fingerprint = excluded.fingerprint, state = 'working', response_status = NULL, response_body = NULL, content_type = NULL, created_at = excluded.created_at
            WHERE (idempotency_keys.state = 'done' AND idempotency_keys.created_at < ?) OR (idempotency_keys.state = 'working' AND idempotency_keys.created_at < ?)
        SQL;

    /** @var array<string, int> when this process claimed a key: only that claim is finished or released, not one that took it over */
    private array $claims = [];

    /** @var array{string, StoredResponse}|null the answer begin() found for a key that said Done, until stored() takes it */
    private ?array $found = null;

    /**
     * @param \Closure(): int $now seconds; defaults to time()
     */
    public function __construct(
        private readonly Connection $connection,
        private int $ttlSeconds = 86_400 { set => $value >= 1 ? $value : throw new \InvalidArgumentException('ttlSeconds must be at least 1.'); },
        private int $lockSeconds = 60 { set => $value >= 1 ? $value : throw new \InvalidArgumentException('lockSeconds must be at least 1.'); },
        private readonly \Closure $now = time(...),
    ) {}

    #[\Override]
    public function begin(string $key, string $fingerprint): Outcome
    {
        $this->found = null;
        $now = ($this->now)();
        if (1 === $this->connection->executeStatement(self::CLAIM_SQL, [$key, $fingerprint, $now, $now - $this->ttlSeconds, $now - $this->lockSeconds])) {
            $this->claims[$key] = $now;

            return Outcome::Fresh;
        }

        $row = $this->connection->fetchAssociative('SELECT fingerprint, state, response_status, response_body, content_type FROM idempotency_keys WHERE idempotency_key = ?', [$key]);
        if (false === $row) {
            return Outcome::InProgress; // released between our two statements: the client asks again in a moment
        }
        if ($row['fingerprint'] !== $fingerprint) {
            return Outcome::Mismatch;
        }
        if ('done' !== $row['state']) {
            return Outcome::InProgress;
        }

        $response = self::response($row);
        if (null !== $response) {
            $this->found = [$key, $response];
        }

        return Outcome::Done;
    }

    #[\Override]
    public function stored(string $key): ?StoredResponse
    {
        $found = $this->found;
        $this->found = null;
        if (null !== $found && $found[0] === $key) {
            return $found[1];
        }

        $row = $this->connection->fetchAssociative("SELECT response_status, response_body, content_type FROM idempotency_keys WHERE idempotency_key = ? AND state = 'done'", [$key]);

        return false === $row ? null : self::response($row);
    }

    #[\Override]
    public function complete(string $key, StoredResponse $response): void
    {
        $claimedAt = $this->claims[$key] ?? null;
        unset($this->claims[$key]);
        $this->connection->executeStatement(
            "UPDATE idempotency_keys SET state = 'done', response_status = ?, response_body = ?, content_type = ?, created_at = ? WHERE idempotency_key = ?" . (null === $claimedAt ? '' : " AND state = 'working' AND created_at = ?"),
            [$response->status, base64_encode($response->body) . (null === $response->location ? '' : ':' . base64_encode($response->location)), $response->contentType, ($this->now)(), $key, ...(null === $claimedAt ? [] : [$claimedAt])],
        );
    }

    #[\Override]
    public function release(string $key): void
    {
        $claimedAt = $this->claims[$key] ?? null;
        unset($this->claims[$key]);
        $this->connection->executeStatement(
            'DELETE FROM idempotency_keys WHERE idempotency_key = ?' . (null === $claimedAt ? '' : " AND state = 'working' AND created_at = ?"),
            [$key, ...(null === $claimedAt ? [] : [$claimedAt])],
        );
    }

    /** Nothing of one request is kept for the next: an answer begin() found, a claim that was neither finished nor released. */
    #[\Override]
    public function reset(): void
    {
        $this->found = null;
        $this->claims = [];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function response(array $row): ?StoredResponse
    {
        $status = $row['response_status'] ?? null;
        $body = $row['response_body'] ?? null;
        $contentType = $row['content_type'] ?? null;
        if (!is_numeric($status) || !\is_string($body) || !\is_string($contentType)) {
            return null;
        }
        $parts = explode(':', $body, 2);
        $decoded = base64_decode($parts[0], true);
        $location = isset($parts[1]) ? base64_decode($parts[1], true) : null;

        return false === $decoded || false === $location ? null : new StoredResponse((int) $status, $decoded, $contentType, $location);
    }
}
