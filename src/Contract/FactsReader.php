<?php

declare(strict_types=1);

/**
 * Capability: the adapter reads every fact of a file in one request, as an S3 HEAD with its checksum mode does;
 * absent it, the operator asks each fact on its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem\Contract;

use PHPdot\Filesystem\Attributes\FileFacts;
use PHPdot\Filesystem\Exception\UnableToRetrieveMetadata;

interface FactsReader
{
    /**
     * The file's facts, read at once; null when there is no such file.
     *
     * @throws UnableToRetrieveMetadata When the storage cannot answer.
     */
    public function facts(string $path): null|FileFacts;
}
