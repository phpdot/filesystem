<?php

declare(strict_types=1);

/**
 * Capability: the adapter makes stretches of an object it holds into objects of their own without the bytes leaving
 * the storage, as an S3 ranged part copy does. Many small files sent as one object are cut apart this way, at the
 * cost of a few short calls each and no transfer.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem\Contract;

use PHPdot\Filesystem\Attributes\FileFacts;
use PHPdot\Filesystem\Write\RangeCopy;

interface RangeCopier
{
    /**
     * Every stretch made an object of its own, `$atOnce` at a time under Swoole coroutines (one after another outside
     * them); the answer holds the facts of each object made, by its path. A stretch that could not be made is absent
     * from the answer and never stops the others; its destination may still hold a copy the storage finished without
     * saying so, which the caller overwrites. An error no stretch expects reaches the caller.
     *
     * @param list<RangeCopy> $copies
     * @param positive-int $atOnce
     *
     * @return array<string, FileFacts>
     */
    public function copyRanges(string $source, array $copies, int $atOnce = 16): array;
}
