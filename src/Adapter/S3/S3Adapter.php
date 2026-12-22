<?php

declare(strict_types=1);

/**
 * The S3-compatible adapter.
 *
 * Directories are implicit (synthesized from key prefixes); object visibility
 * is bucket-policy controlled in v1 (ACLs are not managed, since modern AWS and
 * R2 reject them). Not auto-bound to the container — it needs credentials, so
 * the app binds it explicitly to swap out the default LocalAdapter.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem\Adapter\S3;

use DateTimeInterface;
use Generator;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use League\MimeTypeDetection\MimeTypeDetector;
use PHPdot\Filesystem\Attributes\DirectoryAttributes;
use PHPdot\Filesystem\Attributes\FileAttributes;
use PHPdot\Filesystem\Attributes\FileFacts;
use PHPdot\Filesystem\Config;
use PHPdot\Filesystem\Contract\AdapterInterface;
use PHPdot\Filesystem\Contract\ChecksumProvider;
use PHPdot\Filesystem\Contract\FactsReader;
use PHPdot\Filesystem\Contract\MultipartCapable;
use PHPdot\Filesystem\Contract\PresignedUploadGenerator;
use PHPdot\Filesystem\Contract\PublicUrlGenerator;
use PHPdot\Filesystem\Contract\RangeCopier;
use PHPdot\Filesystem\Contract\RangeReader;
use PHPdot\Filesystem\Contract\TemporaryUrlGenerator;
use PHPdot\Filesystem\Exception\FilesystemException;
use PHPdot\Filesystem\Exception\S3RequestFailed;
use PHPdot\Filesystem\Exception\UnableToCheckExistence;
use PHPdot\Filesystem\Exception\UnableToCopyFile;
use PHPdot\Filesystem\Exception\UnableToDeleteFile;
use PHPdot\Filesystem\Exception\UnableToMoveFile;
use PHPdot\Filesystem\Exception\UnableToReadFile;
use PHPdot\Filesystem\Exception\UnableToRetrieveMetadata;
use PHPdot\Filesystem\Path\PathPrefixer;
use PHPdot\Filesystem\Upload\PresignedUpload;
use PHPdot\Filesystem\Write\RangeCopy;
use Psr\Http\Message\StreamInterface;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Throwable;

final class S3Adapter implements AdapterInterface, ChecksumProvider, FactsReader, MultipartCapable, PresignedUploadGenerator, PublicUrlGenerator, RangeCopier, RangeReader, TemporaryUrlGenerator
{
    private const HASH_BUFFER = 1048576;

    private readonly PathPrefixer $prefixer;
    private readonly MimeTypeDetector $mimeDetector;

    /**
     * __construct.
     *
     * @param S3Client $client
     * @param S3Config $config
     * @param string $defaultVisibility
     */
    public function __construct(
        private readonly S3Client $client,
        private readonly S3Config $config,
        private readonly string $defaultVisibility = 'private',
    ) {
        $this->prefixer = new PathPrefixer($config->prefix);
        $this->mimeDetector = new FinfoMimeTypeDetector();
    }

    public function fileExists(string $path): bool
    {
        try {
            $this->client->headObject($this->prefixer->prefixPath($path));

            return true;
        } catch (S3RequestFailed $exception) {
            if ($exception->status() === 404) {
                return false;
            }

            throw UnableToCheckExistence::forLocation($path, $exception);
        }
    }

    public function directoryExists(string $path): bool
    {
        foreach ($this->client->listObjectsV2($this->directoryPrefix($path), true) as $ignored) {
            return true;
        }

        return false;
    }

    public function write(string $path, StreamInterface $contents, Config $config): void
    {
        $headers = [];
        $mimeType = $config->getNullableString(Config::MIME_TYPE) ?? $this->mimeDetector->detectMimeTypeFromPath($path);
        if ($mimeType !== null) {
            $headers['Content-Type'] = $mimeType;
        }

        $headers['x-amz-checksum-sha256'] = $this->sha256Of($contents);

        $this->client->putObject($this->prefixer->prefixPath($path), $contents, $contents->getSize(), $headers);
    }

    /**
     * The base64 SHA-256 of a seekable stream, leaving it rewound for the
     * upload that follows — the value S3 verifies against the bytes it
     * receives and stores, so `checksum()` never downloads the object back.
     *
     * @param StreamInterface $contents A seekable stream (WriteContents rewinds before we see it)
     *
     * @return string
     */
    private function sha256Of(StreamInterface $contents): string
    {
        $context = hash_init('sha256');

        if ($contents->isSeekable()) {
            $contents->rewind();
        }

        while (!$contents->eof()) {
            $chunk = $contents->read(8192);

            if ($chunk === '') {
                break;
            }

            hash_update($context, $chunk);
        }

        if ($contents->isSeekable()) {
            $contents->rewind();
        }

        return base64_encode(hash_final($context, true));
    }

    public function read(string $path): string
    {
        try {
            return $this->client->getObject($this->prefixer->prefixPath($path))->getContents();
        } catch (S3RequestFailed $exception) {
            throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function readStream(string $path): StreamInterface
    {
        try {
            return $this->client->getObject($this->prefixer->prefixPath($path));
        } catch (S3RequestFailed $exception) {
            throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function readRange(string $path, int $offset, int $length): StreamInterface
    {
        try {
            return $this->client->getObjectRange($this->prefixer->prefixPath($path), $offset, $length);
        } catch (S3RequestFailed $exception) {
            throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function delete(string $path): void
    {
        try {
            $this->client->deleteObject($this->prefixer->prefixPath($path));
        } catch (S3RequestFailed $exception) {
            throw UnableToDeleteFile::atLocation($path, $exception->getMessage(), $exception);
        }
    }

    public function deleteDirectory(string $path): void
    {
        foreach ($this->client->listObjectsV2($this->directoryPrefix($path), true) as $entry) {
            if (!$entry['isPrefix']) {
                $this->client->deleteObject($entry['key']);
            }
        }
    }

    public function createDirectory(string $path, Config $config): void {}

    public function setVisibility(string $path, string $visibility): void {}

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, visibility: $this->defaultVisibility);
    }

    public function mimeType(string $path): FileAttributes
    {
        $metadata = $this->head($path, 'mimeType');
        $mimeType = $metadata['mimeType'] ?? $this->mimeDetector->detectMimeTypeFromPath($path);

        if ($mimeType === null) {
            throw UnableToRetrieveMetadata::mimeType($path, 'Unable to determine the mime type.');
        }

        return new FileAttributes($path, mimeType: $mimeType);
    }

    public function lastModified(string $path): FileAttributes
    {
        return new FileAttributes($path, lastModified: $this->head($path, 'lastModified')['lastModified']);
    }

    public function fileSize(string $path): FileAttributes
    {
        return new FileAttributes($path, fileSize: $this->head($path, 'fileSize')['size']);
    }

    /**
     * @return Generator<int,DirectoryAttributes|FileAttributes>
     */
    public function listContents(string $path, bool $deep): iterable
    {
        foreach ($this->client->listObjectsV2($this->directoryPrefix($path), $deep) as $entry) {
            $relativePath = $this->prefixer->stripPrefix($entry['key']);

            if ($entry['isPrefix']) {
                yield new DirectoryAttributes(rtrim($relativePath, '/'));

                continue;
            }

            yield new FileAttributes($relativePath, $entry['size'], null, $entry['lastModified']);
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->client->copyObject($this->prefixer->prefixPath($source), $this->prefixer->prefixPath($destination));
            $this->client->deleteObject($this->prefixer->prefixPath($source));
        } catch (S3RequestFailed $exception) {
            throw UnableToMoveFile::fromTo($source, $destination, $exception->getMessage(), $exception);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $this->client->copyObject($this->prefixer->prefixPath($source), $this->prefixer->prefixPath($destination));
        } catch (S3RequestFailed $exception) {
            throw UnableToCopyFile::fromTo($source, $destination, $exception->getMessage(), $exception);
        }
    }

    public function checksum(string $path, string $algo): string
    {
        if ($algo === 'sha256') {
            try {
                $head = $this->client->headObject($this->prefixer->prefixPath($path));
            } catch (S3RequestFailed $exception) {
                throw UnableToRetrieveMetadata::checksum($path, $exception->getMessage(), $exception);
            }

            if (is_string($head['checksumSha256'] ?? null)) {
                return $head['checksumSha256'];
            }
        }

        try {
            $stream = $this->client->getObject($this->prefixer->prefixPath($path));
        } catch (S3RequestFailed $exception) {
            throw UnableToRetrieveMetadata::checksum($path, $exception->getMessage(), $exception);
        }

        $context = hash_init($algo);
        while (!$stream->eof()) {
            $chunk = $stream->read(self::HASH_BUFFER);
            if ($chunk === '') {
                break;
            }
            hash_update($context, $chunk);
        }

        return hash_final($context);
    }

    public function storedChecksum(string $path): null|string
    {
        try {
            $head = $this->client->headObject($this->prefixer->prefixPath($path));
        } catch (S3RequestFailed $exception) {
            throw UnableToRetrieveMetadata::checksum($path, $exception->getMessage(), $exception);
        }

        return self::fingerprint($head);
    }

    /**
     * One HEAD with the checksum mode on answers every fact: 404 is no file, anything else unreadable is a failure.
     */
    public function facts(string $path): null|FileFacts
    {
        try {
            $head = $this->client->headObject($this->prefixer->prefixPath($path));
        } catch (S3RequestFailed $exception) {
            if ($exception->status() === 404) {
                return null;
            }

            throw UnableToRetrieveMetadata::facts($path, $exception->getMessage(), $exception);
        }

        $mimeType = $head['mimeType'] ?? $this->mimeDetector->detectMimeTypeFromPath($path);

        return new FileFacts($path, $head['size'], $mimeType, self::fingerprint($head), $head['lastModified']);
    }

    public function publicUrl(string $path, Config $config): string
    {
        $key = $this->prefixer->prefixPath($path);

        if ($this->config->publicUrl !== null) {
            return rtrim($this->config->publicUrl, '/') . '/' . ltrim($key, '/');
        }

        return $this->client->objectUrl($key);
    }

    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, Config $config): string
    {
        return $this->client->presign($this->prefixer->prefixPath($path), $expiresAt);
    }

    public function presignedUpload(string $path, DateTimeInterface $expiresAt, null|string $contentType, null|string $sha256Base64, null|int $size, Config $config): PresignedUpload
    {
        return $this->client->presignPut($this->prefixer->prefixPath($path), $expiresAt, $contentType, $sha256Base64, $size);
    }

    public function presignedPartUpload(string $path, string $uploadId, int $partNumber, DateTimeInterface $expiresAt, null|string $contentType, null|string $checksumBase64, string $checksumAlgorithm, null|int $size, Config $config): PresignedUpload
    {
        return $this->client->presignPartPut($this->prefixer->prefixPath($path), $uploadId, $partNumber, $expiresAt, $contentType, $checksumBase64, $checksumAlgorithm, $size);
    }

    public function listParts(string $path, string $uploadId): array
    {
        return $this->client->listParts($this->prefixer->prefixPath($path), $uploadId);
    }

    public function createMultipart(string $path, Config $config): string
    {
        $headers = [];
        $mimeType = $config->getNullableString(Config::MIME_TYPE) ?? $this->mimeDetector->detectMimeTypeFromPath($path);
        if ($mimeType !== null) {
            $headers['Content-Type'] = $mimeType;
        }

        $algorithm = $config->getNullableString(Config::CHECKSUM_ALGORITHM);
        if ($algorithm !== null) {
            $headers['x-amz-checksum-algorithm'] = $algorithm;
        }

        return $this->client->createMultipartUpload($this->prefixer->prefixPath($path), $headers);
    }

    public function uploadPart(string $path, string $uploadId, int $partNumber, StreamInterface $chunk, int $length): string
    {
        return $this->client->uploadPart($this->prefixer->prefixPath($path), $uploadId, $partNumber, $chunk, $length);
    }

    public function completeMultipart(string $path, string $uploadId, array $parts): void
    {
        $this->client->completeMultipartUpload($this->prefixer->prefixPath($path), $uploadId, $parts);
    }

    public function abortMultipart(string $path, string $uploadId): void
    {
        $this->client->abortMultipartUpload($this->prefixer->prefixPath($path), $uploadId);
    }

    public function copyRanges(string $source, array $copies, int $atOnce = 16): array
    {
        $queue = $copies;
        $made = [];
        $sourceKey = $this->prefixer->prefixPath($source);

        /**
         * One hand takes the next stretch until none is left. Under coroutines a few hands work at once, each over the
         * transport's own connection for its coroutine, kept open from one stretch to the next.
         */
        $hand = function () use (&$queue, &$made, $sourceKey): void {
            while (($copy = array_shift($queue)) !== null) {
                $facts = $this->copyRange($sourceKey, $copy);

                if ($facts !== null) {
                    $made[$copy->destination] = $facts;
                }
            }
        };

        if (!extension_loaded('swoole') || Coroutine::getCid() < 0) {
            $hand();

            return $made;
        }

        $group = new WaitGroup();
        $thrown = null;

        for ($n = 0; $n < min($atOnce, count($copies)); $n++) {
            $group->add();
            Coroutine::create(static function () use ($hand, $group, &$thrown, &$queue): void {
                /**
                 * An error no stretch expects stops the other hands and reaches the caller, as it would outside
                 * coroutines; left in its coroutine it would end the whole worker.
                 */
                try {
                    $hand();
                } catch (Throwable $error) {
                    $thrown ??= $error;
                    $queue = [];
                } finally {
                    $group->done();
                }
            });
        }

        $group->wait();

        if ($thrown !== null) {
            throw $thrown;
        }

        return $made;
    }

    /**
     * One stretch made an object: an upload opened at the destination, its one part copied from the source by the
     * storage, then completed. Its fingerprint is the one the storage reports on completing; only a storage that
     * reports none is asked again with a HEAD. Any failure lets the upload go, so nothing half-made stays.
     */
    private function copyRange(string $sourceKey, RangeCopy $copy): null|FileFacts
    {
        $key = $this->prefixer->prefixPath($copy->destination);

        try {
            $uploadId = $this->createMultipart($copy->destination, $copy->config);
        } catch (FilesystemException) {
            return null;
        }

        try {
            $part = $this->client->uploadPartCopy($key, $uploadId, 1, $sourceKey, $copy->offset, $copy->offset + $copy->length - 1);
            $done = $this->client->completeMultipartUpload($key, $uploadId, [1 => ['etag' => $part['etag'], 'checksumCrc64' => $part['checksumCrc64']]]);
        } catch (FilesystemException) {
            try {
                $this->client->abortMultipartUpload($key, $uploadId);
            } catch (FilesystemException) {
                /**
                 * The storage lets an unfinished upload go by itself after its own time; nothing more to do here.
                 */
            }

            return null;
        }

        if ($done['checksumCrc64'] !== null) {
            return new FileFacts($copy->destination, $copy->length, $copy->config->getNullableString(Config::MIME_TYPE), 'crc64nvme:' . $done['checksumCrc64'], null);
        }

        try {
            $facts = $this->facts($copy->destination);

            if ($facts !== null && $facts->size === $copy->length) {
                return $facts;
            }

            $this->client->deleteObject($key);
        } catch (FilesystemException) {
            /**
             * An object made but not known for sure is the caller's to overwrite: it is reported as not made.
             */
        }

        return null;
    }

    /**
     * The fingerprint a HEAD carries, prefixed with its algorithm: SHA-256 when the object was written with one,
     * else the CRC-64/NVME every S3-compatible store keeps; null when it carries neither.
     *
     * @param array{checksumSha256: null|string, checksumCrc64: null|string} $head
     */
    private static function fingerprint(array $head): null|string
    {
        if ($head['checksumSha256'] !== null) {
            return 'sha256:' . $head['checksumSha256'];
        }

        return $head['checksumCrc64'] === null ? null : 'crc64nvme:' . $head['checksumCrc64'];
    }

    /**
     * Fetch an object's metadata via a HEAD request.
     *
     * @param 'fileSize'|'lastModified'|'mimeType' $type
     * @param string $path
     *
     * @return array{size: int, lastModified: ?int, mimeType: ?string, etag: string}
     */
    private function head(string $path, string $type): array
    {
        try {
            return $this->client->headObject($this->prefixer->prefixPath($path));
        } catch (S3RequestFailed $exception) {
            throw match ($type) {
                'fileSize' => UnableToRetrieveMetadata::fileSize($path, $exception->getMessage(), $exception),
                'lastModified' => UnableToRetrieveMetadata::lastModified($path, $exception->getMessage(), $exception),
                'mimeType' => UnableToRetrieveMetadata::mimeType($path, $exception->getMessage(), $exception),
            };
        }
    }

    /**
     * Directory prefix.
     *
     * @param string $path
     *
     * @return string
     */
    private function directoryPrefix(string $path): string
    {
        $prefix = $this->prefixer->prefixPath($path);

        return $prefix === '' ? '' : rtrim($prefix, '/') . '/';
    }
}
