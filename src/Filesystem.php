<?php

declare(strict_types=1);

/**
 * The one concrete operator the developer uses.
 *
 * Normalizes paths, collapses the write-input union to a stream, wires progress
 * and PSR-14 events, and unwraps adapter {@see Attributes\FileAttributes} to
 * scalars. Optional capabilities (checksum, URLs) are probed with `instanceof`
 * and gracefully degraded.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Filesystem\Attributes\FileFacts;
use PHPdot\Filesystem\Contract\AdapterInterface;
use PHPdot\Filesystem\Contract\ChecksumProvider;
use PHPdot\Filesystem\Contract\FactsReader;
use PHPdot\Filesystem\Contract\FilesystemInterface;
use PHPdot\Filesystem\Contract\PathNormalizer;
use PHPdot\Filesystem\Contract\PresignedUploadGenerator;
use PHPdot\Filesystem\Contract\PublicUrlGenerator;
use PHPdot\Filesystem\Contract\RangeReader;
use PHPdot\Filesystem\Contract\TemporaryUrlGenerator;
use PHPdot\Filesystem\Event\UploadCompleted;
use PHPdot\Filesystem\Event\UploadFailed;
use PHPdot\Filesystem\Event\UploadProgressed;
use PHPdot\Filesystem\Exception\UnableToGeneratePublicUrl;
use PHPdot\Filesystem\Exception\UnableToGenerateTemporaryUrl;
use PHPdot\Filesystem\Exception\UnableToPresignUpload;
use PHPdot\Filesystem\Exception\UnableToReadFile;
use PHPdot\Filesystem\Exception\UnableToRetrieveMetadata;
use PHPdot\Filesystem\Path\WhitespacePathNormalizer;
use PHPdot\Filesystem\Stream\LimitedStream;
use PHPdot\Filesystem\Stream\ProgressStream;
use PHPdot\Filesystem\Upload\PresignedUpload;
use PHPdot\Filesystem\Write\WriteContents;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

#[Singleton]
#[Binds(FilesystemInterface::class)]
final class Filesystem implements FilesystemInterface
{
    private const HASH_BUFFER = 1048576;

    private readonly PathNormalizer $normalizer;

    /**
     * __construct.
     *
     * @param AdapterInterface $adapter
     * @param WriteContents $writeContents
     * @param ?PathNormalizer $normalizer
     * @param ?EventDispatcherInterface $events
     * @param FilesystemConfig $config
     */
    public function __construct(
        private readonly AdapterInterface $adapter,
        private readonly WriteContents $writeContents,
        null|PathNormalizer $normalizer = null,
        private readonly null|EventDispatcherInterface $events = null,
        private readonly FilesystemConfig $config = new FilesystemConfig(),
    ) {
        $this->normalizer = $normalizer ?? new WhitespacePathNormalizer();
    }

    public function fileExists(string $path): bool
    {
        return $this->adapter->fileExists($this->normalizer->normalizePath($path));
    }

    public function directoryExists(string $path): bool
    {
        return $this->adapter->directoryExists($this->normalizer->normalizePath($path));
    }

    public function has(string $path): bool
    {
        $normalized = $this->normalizer->normalizePath($path);

        return $this->adapter->fileExists($normalized) || $this->adapter->directoryExists($normalized);
    }

    public function read(string $path): string
    {
        return $this->adapter->read($this->normalizer->normalizePath($path));
    }

    public function readStream(string $path): StreamInterface
    {
        return $this->adapter->readStream($this->normalizer->normalizePath($path));
    }

    /**
     * A ranged read from an adapter that offers one; from any other, its stream from the start, skipped to the offset
     * a buffer at a time.
     */
    public function readRange(string $path, int $offset, int $length): StreamInterface
    {
        if ($offset < 0 || $length < 0) {
            throw UnableToReadFile::fromLocation($path, 'A range needs a non-negative offset and length.');
        }

        $normalized = $this->normalizer->normalizePath($path);

        if ($this->adapter instanceof RangeReader) {
            return $this->adapter->readRange($normalized, $offset, $length);
        }

        $stream = $this->adapter->readStream($normalized);

        if ($stream->isSeekable()) {
            $stream->seek(min($offset, $stream->getSize() ?? $offset));
        } else {
            for ($skipped = 0; $skipped < $offset && !$stream->eof(); $skipped += strlen($chunk)) {
                $chunk = $stream->read(min(self::HASH_BUFFER, $offset - $skipped));

                if ($chunk === '') {
                    break;
                }
            }
        }

        return new LimitedStream($stream, $length);
    }

    public function listContents(string $path, bool $deep = false): DirectoryListing
    {
        return new DirectoryListing($this->adapter->listContents($this->normalizer->normalizePath($path), $deep));
    }

    public function fileSize(string $path): int
    {
        $normalized = $this->normalizer->normalizePath($path);
        $size = $this->adapter->fileSize($normalized)->fileSize();

        if ($size === null) {
            throw UnableToRetrieveMetadata::fileSize($path, 'The adapter returned no size.');
        }

        return $size;
    }

    public function lastModified(string $path): int
    {
        $normalized = $this->normalizer->normalizePath($path);
        $lastModified = $this->adapter->lastModified($normalized)->lastModified();

        if ($lastModified === null) {
            throw UnableToRetrieveMetadata::lastModified($path, 'The adapter returned no timestamp.');
        }

        return $lastModified;
    }

    public function mimeType(string $path): string
    {
        $normalized = $this->normalizer->normalizePath($path);
        $mimeType = $this->adapter->mimeType($normalized)->mimeType();

        if ($mimeType === null) {
            throw UnableToRetrieveMetadata::mimeType($path, 'The adapter returned no mime type.');
        }

        return $mimeType;
    }

    public function checksum(string $path, string $algo = 'sha256'): string
    {
        $normalized = $this->normalizer->normalizePath($path);

        if ($this->adapter instanceof ChecksumProvider) {
            return $this->adapter->checksum($normalized, $algo);
        }

        $stream = $this->adapter->readStream($normalized);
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

    /**
     * The fingerprint the storage itself holds for the object, prefixed with
     * its algorithm ("sha256:<hex>", "crc64nvme:<base64>"), read from metadata
     * alone — never by reading the bytes, so it costs one HEAD. Null when the
     * storage holds nothing or the adapter keeps no fingerprints.
     *
     * @param string $path
     *
     * @return null|string
     */
    public function storedChecksum(string $path): null|string
    {
        $normalized = $this->normalizer->normalizePath($path);

        if ($this->adapter instanceof ChecksumProvider) {
            return $this->adapter->storedChecksum($normalized);
        }

        return null;
    }

    /**
     * The file's facts in one request from an adapter that reads them together; from any other, each fact asked on
     * its own (a media type or a last write the adapter cannot tell is null, never a failure).
     *
     * @param string $path
     *
     * @return null|FileFacts
     */
    public function facts(string $path): null|FileFacts
    {
        $normalized = $this->normalizer->normalizePath($path);

        if ($this->adapter instanceof FactsReader) {
            $facts = $this->adapter->facts($normalized);

            return $facts === null ? null : new FileFacts($path, $facts->size, $facts->mimeType, $facts->checksum, $facts->lastModified);
        }

        if (!$this->adapter->fileExists($normalized)) {
            return null;
        }

        $size = $this->adapter->fileSize($normalized)->fileSize() ?? throw UnableToRetrieveMetadata::facts($path, 'The adapter returned no size.');

        try {
            $mimeType = $this->adapter->mimeType($normalized)->mimeType();
        } catch (UnableToRetrieveMetadata) {
            $mimeType = null;
        }

        try {
            $lastModified = $this->adapter->lastModified($normalized)->lastModified();
        } catch (UnableToRetrieveMetadata) {
            $lastModified = null;
        }

        $checksum = $this->adapter instanceof ChecksumProvider ? $this->adapter->storedChecksum($normalized) : null;

        return new FileFacts($path, $size, $mimeType, $checksum, $lastModified);
    }

    public function visibility(string $path): Visibility
    {
        $normalized = $this->normalizer->normalizePath($path);
        $visibility = $this->adapter->visibility($normalized)->visibility();

        if ($visibility === null) {
            throw UnableToRetrieveMetadata::visibility($path, 'The adapter returned no visibility.');
        }

        return Visibility::parse($visibility);
    }

    public function write(string $path, string|StreamInterface|UploadedFileInterface $contents, array $config = []): void
    {
        $normalized = $this->normalizer->normalizePath($path);
        $options = new Config($config);

        $stream = $this->writeContents->normalize($contents);
        $total = $stream->getSize();
        $stream = $this->wrapWithProgress($stream, $normalized, $options, $total);

        try {
            $this->adapter->write($normalized, $stream, $options);
        } catch (Throwable $throwable) {
            $this->events?->dispatch(new UploadFailed($normalized, $throwable));

            throw $throwable;
        }

        $bytesWritten = $stream instanceof ProgressStream ? $stream->bytesSeen() : ($total ?? 0);
        $this->events?->dispatch(new UploadCompleted($normalized, $bytesWritten));
    }

    public function setVisibility(string $path, Visibility $visibility): void
    {
        $this->adapter->setVisibility($this->normalizer->normalizePath($path), $visibility->value);
    }

    public function delete(string $path): void
    {
        $this->adapter->delete($this->normalizer->normalizePath($path));
    }

    public function deleteDirectory(string $path): void
    {
        $this->adapter->deleteDirectory($this->normalizer->normalizePath($path));
    }

    public function createDirectory(string $path, array $config = []): void
    {
        $this->adapter->createDirectory($this->normalizer->normalizePath($path), new Config($config));
    }

    public function move(string $source, string $destination, array $config = []): void
    {
        $this->adapter->move(
            $this->normalizer->normalizePath($source),
            $this->normalizer->normalizePath($destination),
            new Config($config),
        );
    }

    public function copy(string $source, string $destination, array $config = []): void
    {
        $this->adapter->copy(
            $this->normalizer->normalizePath($source),
            $this->normalizer->normalizePath($destination),
            new Config($config),
        );
    }

    public function publicUrl(string $path, array $config = []): string
    {
        $normalized = $this->normalizer->normalizePath($path);

        if (!$this->adapter instanceof PublicUrlGenerator) {
            throw UnableToGeneratePublicUrl::noGeneratorConfigured($normalized);
        }

        return $this->adapter->publicUrl($normalized, new Config($config));
    }

    public function temporaryUrl(string $path, DateTimeInterface $expiresAt, array $config = []): string
    {
        $normalized = $this->normalizer->normalizePath($path);

        if (!$this->adapter instanceof TemporaryUrlGenerator) {
            throw UnableToGenerateTemporaryUrl::notSupported($normalized);
        }

        return $this->adapter->temporaryUrl($normalized, $expiresAt, new Config($config));
    }

    /**
     * Grant a direct PUT for one object: a URL the client uploads with, straight
     * to the bucket, until the expiry. Pinning a content type makes it part of
     * the signature — the grant names it in its headers, and a client sending
     * anything else is rejected by the bucket. Declaring a size pins the body
     * the same way: the bucket refuses a body of any other length. Without a
     * declared size the grant accepts any size; completion stays the check.
     *
     * @param string $path
     * @param DateTimeInterface $expiresAt
     * @param null|string $contentType
     * @param null|int $size
     * @param array<string, mixed> $config
     *
     * @return PresignedUpload
     */
    public function presignedUpload(string $path, DateTimeInterface $expiresAt, null|string $contentType = null, null|string $sha256Base64 = null, null|int $size = null, array $config = []): PresignedUpload
    {
        $normalized = $this->normalizer->normalizePath($path);

        if (!$this->adapter instanceof PresignedUploadGenerator) {
            throw UnableToPresignUpload::notSupported($normalized);
        }

        return $this->adapter->presignedUpload($normalized, $expiresAt, $contentType, $sha256Base64, $size, new Config($config));
    }

    /**
     * Grant a direct PUT for one part of a multipart upload — the resumable
     * direct lane. Create the upload (and its session) first, then mint one
     * grant per part; the client uploads parts straight to the bucket and holds
     * no ETags, because completion is built from the storage's own part list.
     * Every part but the last must clear the storage's minimum part size —
     * 5 MiB on S3 — or completion fails EntityTooSmall. Declaring the part's
     * size pins its body: the bucket refuses a body of any other length.
     *
     * @param string $path
     * @param string $uploadId
     * @param int $partNumber
     * @param DateTimeInterface $expiresAt
     * @param null|string $contentType
     * @param null|string $checksumBase64
     * @param string $checksumAlgorithm
     * @param null|int $size
     * @param array<string, mixed> $config
     *
     * @return PresignedUpload
     */
    public function presignedPartUpload(string $path, string $uploadId, int $partNumber, DateTimeInterface $expiresAt, null|string $contentType = null, null|string $checksumBase64 = null, string $checksumAlgorithm = 'SHA256', null|int $size = null, array $config = []): PresignedUpload
    {
        $normalized = $this->normalizer->normalizePath($path);

        if (!$this->adapter instanceof PresignedUploadGenerator) {
            throw UnableToPresignUpload::notSupported($normalized);
        }

        return $this->adapter->presignedPartUpload($normalized, $uploadId, $partNumber, $expiresAt, $contentType, $checksumBase64, $checksumAlgorithm, $size, new Config($config));
    }
    public function url(string $path, array $config = []): string
    {
        if ($this->supportsPublicUrls() && $this->visibility($path)->isPublic()) {
            return $this->publicUrl($path, $config);
        }

        if ($this->supportsTemporaryUrls()) {
            return $this->temporaryUrl($path, $this->urlExpiry($config), $config);
        }

        return $this->publicUrl($path, $config);
    }

    public function supportsPublicUrls(): bool
    {
        return $this->adapter instanceof PublicUrlGenerator;
    }

    public function supportsTemporaryUrls(): bool
    {
        return $this->adapter instanceof TemporaryUrlGenerator;
    }

    /**
     * Resolve the effective expiry timestamp for a temporary URL.
     *
     * @param array<string,mixed> $config
     *
     * @return DateTimeInterface
     */
    private function urlExpiry(array $config): DateTimeInterface
    {
        $expires = $config[Config::EXPIRES_AT] ?? null;
        if ($expires instanceof DateTimeInterface) {
            return $expires;
        }

        return $this->now()->add(new DateInterval('PT' . $this->config->temporaryUrlTtl . 'S'));
    }

    /**
     * Now.
     *
     * @return DateTimeImmutable
     */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Wrap with progress.
     *
     * @param StreamInterface $stream
     * @param string $path
     * @param Config $options
     * @param ?int $total
     *
     * @return StreamInterface
     */
    private function wrapWithProgress(StreamInterface $stream, string $path, Config $options, null|int $total): StreamInterface
    {
        $onProgress = $options->getCallable(Config::PROGRESS);
        $events = $this->events;

        if ($onProgress === null && $events === null) {
            return $stream;
        }

        $callback = static function (int $soFar, null|int $totalBytes) use ($onProgress, $events, $path): void {
            if ($onProgress !== null) {
                $onProgress($soFar, $totalBytes);
            }

            $events?->dispatch(new UploadProgressed($path, $soFar, $totalBytes));
        };

        return new ProgressStream($stream, Closure::fromCallable($callback), $total);
    }
}
