<?php

declare(strict_types=1);

/**
 * The package config DTO, hydrated by phpdot/config from `config/filesystem.php`: the adapter by name (local, s3 with
 * its nested `s3` block, memory), the file ledger by name, and the resumable-upload core.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem;

use PHPdot\Container\Attribute\Config;
use PHPdot\Filesystem\Adapter\S3\S3Config;
use PHPdot\Filesystem\Exception\InvalidConfigurationValue;

#[Config('filesystem')]
final readonly class FilesystemConfig
{
    /**
     * The adapters a project chooses by name.
     */
    public const array DRIVERS = ['local', 's3', 'memory'];

    /**
     * The file ledgers the package ships, by name; a project with its own binds FileRepositoryInterface itself.
     */
    public const array LEDGERS = ['local', 'null'];

    /**
     * __construct.
     *
     * @param string $root
     * @param ?string $publicUrl
     * @param string $visibility
     * @param int $chunkSize
     * @param int $sessionTtl
     * @param string $sessionDirectory
     * @param int $temporaryUrlTtl
     * @param string $defaultPathPattern
     * @param int $draftTtl
     * @param int $softDeleteRetention
     * @param string $quarantinePrefix
     * @param string $fileRecordsDirectory
     * @param string $driver The adapter: local, s3 or memory
     * @param S3Config|null $s3 The s3 driver's bucket and credentials
     * @param string $ledger The file ledger the package binds: local or null
     */
    public function __construct(
        public string $root = '{path.base}/storage',
        public null|string $publicUrl = null,
        public string $visibility = 'private',
        public int $chunkSize = 8388608,
        public int $sessionTtl = 86400,
        public string $sessionDirectory = '{path.base}/storage/.uploads',
        public int $temporaryUrlTtl = 3600,
        public string $defaultPathPattern = '{date}/{uuid}{ext}',
        public int $draftTtl = 86400,
        public int $softDeleteRetention = 2592000,
        public string $quarantinePrefix = '.quarantine',
        public string $fileRecordsDirectory = '{path.base}/storage/.files',
        public string $driver = 'local',
        public null|S3Config $s3 = null,
        public string $ledger = 'local',
    ) {
        if (!in_array($driver, self::DRIVERS, true)) {
            throw InvalidConfigurationValue::because("the driver '{$driver}' is not one of " . implode(', ', self::DRIVERS) . '.');
        }

        if ($driver === 's3' && $s3 === null) {
            throw InvalidConfigurationValue::because("the s3 driver needs the 's3' block (bucket, region, key, secret, ...).");
        }

        if (!in_array($ledger, self::LEDGERS, true)) {
            throw InvalidConfigurationValue::because("the ledger '{$ledger}' is not one of " . implode(', ', self::LEDGERS) . '; a project with its own ledger binds FileRepositoryInterface.');
        }
    }
}
