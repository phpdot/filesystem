<?php

declare(strict_types=1);

/**
 * The adapter config/filesystem.php names (local, s3 over phpdot/http-client, memory) and the file ledger the package
 * ships by name; a project with its own ledger binds FileRepositoryInterface itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem;

use PHPdot\Container\Definition\ScopedDefinition;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Filesystem\Adapter\InMemoryAdapter;
use PHPdot\Filesystem\Adapter\LocalAdapter;
use PHPdot\Filesystem\Adapter\S3\S3Adapter;
use PHPdot\Filesystem\Adapter\S3\S3Client;
use PHPdot\Filesystem\Adapter\S3\S3Config;
use PHPdot\Filesystem\Adapter\S3\SignatureV4;
use PHPdot\Filesystem\Contract\AdapterInterface;
use PHPdot\Filesystem\Contract\FileRepositoryInterface;
use PHPdot\Filesystem\Exception\InvalidConfigurationValue;
use PHPdot\Filesystem\ManagedFiles\LocalFileRepository;
use PHPdot\Filesystem\ManagedFiles\NullFileRepository;
use PHPdot\HttpClient\HttpClient;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

#[Definitions]
final class FilesystemDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $filesystem = $config->dto('filesystem', FilesystemConfig::class);

        return [
            AdapterInterface::class => self::adapter($filesystem),
            FileRepositoryInterface::class => $filesystem->ledger === 'null'
                ? singleton(NullFileRepository::class)
                : singleton(static fn(): FileRepositoryInterface => new LocalFileRepository($filesystem)),
        ];
    }

    /**
     * @throws InvalidConfigurationValue When the s3 driver is chosen without phpdot/http-client
     */
    private static function adapter(FilesystemConfig $filesystem): ScopedDefinition
    {
        if ($filesystem->driver === 'memory') {
            return singleton(static fn(ContainerInterface $c): AdapterInterface => new InMemoryAdapter(self::get($c, StreamFactoryInterface::class), $filesystem->visibility));
        }

        if ($filesystem->driver === 'local' || !$filesystem->s3 instanceof S3Config) {
            return singleton(static fn(ContainerInterface $c): AdapterInterface => new LocalAdapter($filesystem, self::get($c, StreamFactoryInterface::class)));
        }

        if (!class_exists(HttpClient::class)) {
            throw InvalidConfigurationValue::because('the s3 driver needs phpdot/http-client; install it or choose another driver.');
        }

        $s3 = $filesystem->s3;

        return singleton(static fn(ContainerInterface $c): AdapterInterface => new S3Adapter(
            new S3Client(
                self::get($c, ClientInterface::class),
                self::get($c, RequestFactoryInterface::class),
                self::get($c, StreamFactoryInterface::class),
                new SignatureV4(),
                $s3,
            ),
            $s3,
            $filesystem->visibility,
        ));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function get(ContainerInterface $container, string $type): object
    {
        $entry = $container->get($type);

        return $entry instanceof $type
            ? $entry
            : throw InvalidConfigurationValue::because("the container entry {$type} is not one.");
    }
}
