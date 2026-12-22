<?php

declare(strict_types=1);

namespace Slimfony\Core\Observability;

/**
 * Storage key layout: "<kind>|<metric name>|<label values, url-encoded, comma separated>[|<bucket index>]".
 * Pure functions, no state.
 *
 * @internal
 */
final class Keys
{
    private function __construct() {}

    /**
     * The label part of a key. Url-encoding keeps `,` and `|` out of it, so a key always parses back.
     *
     * @param list<string> $labelValues
     */
    public static function labels(array $labelValues): string
    {
        return implode(',', array_map(rawurlencode(...), $labelValues));
    }

    public static function of(Kind $kind, string $name, string $labels, ?int $bucket = null): string
    {
        $key = $kind->value . '|' . $name . '|' . $labels;

        return null === $bucket ? $key : $key . '|' . $bucket;
    }

    /**
     * @return array{kind: Kind, name: string, labels: string, bucket: int|null}|null null for a key that is not ours; labels stay url-encoded
     */
    public static function parse(string $key): ?array
    {
        $parts = explode('|', $key);
        $kind = Kind::tryFrom($parts[0]);
        if (null === $kind || \count($parts) < 3 || \count($parts) > 4) {
            return null;
        }

        return [
            'kind' => $kind,
            'name' => $parts[1],
            'labels' => $parts[2],
            'bucket' => isset($parts[3]) ? (int) $parts[3] : null,
        ];
    }
}
