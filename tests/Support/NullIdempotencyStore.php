<?php

declare(strict_types=1);

namespace Slimfony\Core\Tests\Support;

use Slimfony\Core\Idempotency\IdempotencyStore;
use Slimfony\Core\Idempotency\Outcome;
use Slimfony\Core\Idempotency\StoredResponse;

/** A store that keeps nothing: for tests that only need the middleware to exist. */
final class NullIdempotencyStore implements IdempotencyStore
{
    #[\Override]
    public function begin(string $key, string $fingerprint): Outcome
    {
        return Outcome::Fresh;
    }

    #[\Override]
    public function stored(string $key): ?StoredResponse
    {
        return null;
    }

    #[\Override]
    public function complete(string $key, StoredResponse $response): void {}

    #[\Override]
    public function release(string $key): void {}
}
