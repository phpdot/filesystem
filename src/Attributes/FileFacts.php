<?php

declare(strict_types=1);

/**
 * What the storage holds about one file, read together: its size, its media type, the fingerprint the storage keeps
 * and when it was last written. One answer, so a caller deciding on several facts never asks the storage again for
 * the next one, and never sees facts of two different writes.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem\Attributes;

final readonly class FileFacts
{
    /**
     * @param string $path The file's path, as the caller named it
     * @param int $size Its length in bytes
     * @param null|string $mimeType The media type the storage holds or detects; null when it names none
     * @param null|string $checksum The fingerprint the storage itself keeps, prefixed with its algorithm
     *                              ("sha256:<hex>", "crc64nvme:<base64>"); null when it keeps none
     * @param null|int $lastModified When it was last written, as a Unix timestamp; null when unknown
     */
    public function __construct(
        public string $path,
        public int $size,
        public null|string $mimeType,
        public null|string $checksum,
        public null|int $lastModified,
    ) {}
}
