<?php

declare(strict_types=1);

namespace Slimfony\Core\Observability;

/**
 * A counter that only goes up. Create it with MetricsRegistry::counter() at boot.
 *
 * @api
 */
final class Counter
{
    /** label value tuples remembered per worker; more distinct tuples than this are encoded on every call */
    private const int MEMO_LIMIT = 1024;

    /** @var array<string, array{list<string>, string}> the storage key of a label tuple (with the tuple, which settles a collision of the lookup key) */
    private array $keys = [];

    /**
     * @internal create counters with MetricsRegistry::counter()
     *
     * @param list<string> $labelNames
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly string $name,
        private readonly array $labelNames,
    ) {}

    /**
     * @param list<string> $labelValues one value per label name, in the order they were declared
     */
    public function inc(array $labelValues = [], int $by = 1): void
    {
        if (\count($labelValues) !== \count($this->labelNames) || $by < 0) {
            throw new \InvalidArgumentException(\sprintf('Counter %s needs %d label value(s) and a non-negative step.', $this->name, \count($this->labelNames)));
        }

        $this->storage->add($this->key($labelValues), $by);
    }

    /**
     * @param list<string> $labelValues
     */
    private function key(array $labelValues): string
    {
        $lookup = implode("\0", $labelValues);
        $known = $this->keys[$lookup] ?? null;
        if (null !== $known && $known[0] === $labelValues) {
            return $known[1];
        }

        $key = Keys::of(Kind::Counter, $this->name, Keys::labels($labelValues));
        if (null === $known && \count($this->keys) < self::MEMO_LIMIT) {
            $this->keys[$lookup] = [$labelValues, $key];
        }

        return $key;
    }
}
