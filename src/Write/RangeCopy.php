<?php

declare(strict_types=1);

/**
 * One stretch of an object the storage holds, to be made an object of its own: where it goes, where it starts, how
 * long it is, and how the new object is stored (its media type, its checksum algorithm).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem\Write;

use PHPdot\Filesystem\Config;

final readonly class RangeCopy
{
    /**
     * @param string $destination The new object's path
     * @param non-negative-int $offset The first byte of the stretch in the source
     * @param positive-int $length How many bytes the stretch holds
     * @param Config $config How the new object is stored: Config::MIME_TYPE, Config::CHECKSUM_ALGORITHM
     */
    public function __construct(
        public string $destination,
        public int $offset,
        public int $length,
        public Config $config = new Config(),
    ) {}
}
