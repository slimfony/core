<?php

declare(strict_types=1);

namespace Slimfony\Core\Observability;

/**
 * What a storage key holds: the first field of the key layout (see Keys).
 *
 * @internal
 */
enum Kind: string
{
    case Counter = 'c';
    case Gauge = 'g';
    case Bucket = 'b';
    case SumMicroseconds = 's';
}
