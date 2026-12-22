<?php

declare(strict_types=1);

namespace Slimfony\Core\Observability;

/**
 * Distribution of durations in seconds. Create it with MetricsRegistry::histogram() at boot.
 * Per observation only the matching bucket and the sum (whole microseconds, so it is an atomic integer increment)
 * are written; the cumulative view and the count (the sum of all buckets) are built when the metrics are rendered.
 *
 * @api
 */
final class Histogram
{
    /** label value tuples remembered per worker; more distinct tuples than this are encoded on every call */
    private const int MEMO_LIMIT = 1024;

    /** @var array<string, array{list<string>, string, string}> per label tuple: the tuple, the bucket key without its index, the sum key */
    private array $keys = [];

    /**
     * @internal create histograms with MetricsRegistry::histogram()
     *
     * @param list<string> $labelNames
     * @param list<float>  $buckets    upper bounds in seconds, ascending
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly string $name,
        private readonly array $labelNames,
        private readonly array $buckets,
    ) {}

    /**
     * @param list<string> $labelValues one value per label name, in the order they were declared
     */
    public function observe(float $seconds, array $labelValues = []): void
    {
        if (\count($labelValues) !== \count($this->labelNames)) {
            throw new \InvalidArgumentException(\sprintf('Histogram %s needs %d label value(s).', $this->name, \count($this->labelNames)));
        }

        $index = \count($this->buckets); // the +Inf bucket
        foreach ($this->buckets as $i => $upperBound) {
            if ($seconds <= $upperBound) {
                $index = $i;

                break;
            }
        }

        [, $bucketPrefix, $sumKey] = $this->keys($labelValues);
        $this->storage->add($bucketPrefix . $index, 1);
        $this->storage->add($sumKey, max(0, (int) round($seconds * 1_000_000)));
    }

    /**
     * @param list<string> $labelValues
     *
     * @return array{list<string>, string, string}
     */
    private function keys(array $labelValues): array
    {
        $lookup = implode("\0", $labelValues);
        $known = $this->keys[$lookup] ?? null;
        if (null !== $known && $known[0] === $labelValues) {
            return $known;
        }

        $labels = Keys::labels($labelValues);
        $keys = [$labelValues, Keys::of(Kind::Bucket, $this->name, $labels) . '|', Keys::of(Kind::SumMicroseconds, $this->name, $labels)];
        if (null === $known && \count($this->keys) < self::MEMO_LIMIT) {
            $this->keys[$lookup] = $keys;
        }

        return $keys;
    }
}
