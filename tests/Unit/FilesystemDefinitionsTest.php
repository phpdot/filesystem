<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem\Tests\Unit;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPdot\Config\Configuration;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Filesystem\Adapter\InMemoryAdapter;
use PHPdot\Filesystem\Adapter\LocalAdapter;
use PHPdot\Filesystem\Adapter\S3\S3Adapter;
use PHPdot\Filesystem\Contract\AdapterInterface;
use PHPdot\Filesystem\Contract\FileRepositoryInterface;
use PHPdot\Filesystem\Exception\InvalidConfigurationValue;
use PHPdot\Filesystem\FilesystemDefinitions;
use PHPdot\Filesystem\ManagedFiles\Files;
use PHPdot\Filesystem\ManagedFiles\LocalFileRepository;
use PHPdot\Filesystem\ManagedFiles\NullFileRepository;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ReflectionClass;

final class FilesystemDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_filesystem_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function theLocalDriverAndTheLocalLedgerAreTheDefaults(): void
    {
        $container = $this->container([]);

        self::assertInstanceOf(LocalAdapter::class, $container->get(AdapterInterface::class));
        self::assertInstanceOf(LocalFileRepository::class, $container->get(FileRepositoryInterface::class));
    }

    #[Test]
    public function theMemoryDriverAndTheNullLedgerAreChosenByName(): void
    {
        $container = $this->container(['driver' => 'memory', 'ledger' => 'null']);

        self::assertInstanceOf(InMemoryAdapter::class, $container->get(AdapterInterface::class));
        self::assertInstanceOf(NullFileRepository::class, $container->get(FileRepositoryInterface::class));
    }

    #[Test]
    public function theS3DriverReadsItsNestedBlock(): void
    {
        $container = $this->container(['driver' => 's3', 's3' => ['bucket' => 'files', 'region' => 'eu-west-1', 'key' => 'k', 'secret' => 's']]);

        self::assertInstanceOf(S3Adapter::class, $container->get(AdapterInterface::class));
    }

    #[Test]
    public function theS3DriverWithoutItsBlockStopsTheBoot(): void
    {
        $this->expectException(InvalidConfigurationValue::class);
        $this->expectExceptionMessage("the s3 driver needs the 's3' block");

        $this->container(['driver' => 's3']);
    }

    #[Test]
    public function aDriverNotOfferedStopsTheBoot(): void
    {
        $this->expectException(InvalidConfigurationValue::class);
        $this->expectExceptionMessage('local, s3, memory');

        $this->container(['driver' => 'ftp']);
    }

    #[Test]
    public function aLedgerNotShippedSendsTheProjectToBindItsOwn(): void
    {
        $this->expectException(InvalidConfigurationValue::class);
        $this->expectExceptionMessage('binds FileRepositoryInterface');

        $this->container(['ledger' => 'database']);
    }

    #[Test]
    public function theManagedFilesLiveAsLongAsTheRequestSoADatabaseLedgerCanSitUnderThem(): void
    {
        self::assertNotEmpty(new ReflectionClass(Files::class)->getAttributes(Scoped::class));
    }

    /**
     * @param array<string, mixed> $filesystem
     */
    private function container(array $filesystem): ContainerInterface
    {
        $filesystem += ['root' => $this->dir . '/storage', 'fileRecordsDirectory' => $this->dir . '/files'];
        file_put_contents($this->dir . '/filesystem.php', '<?php return ' . var_export($filesystem, true) . ';');
        $psr17 = new Psr17Factory();
        $client = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Psr17Factory()->createResponse();
            }
        };

        return new ContainerBuilder()
            ->addDefinitions([
                ...FilesystemDefinitions::definitions(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest()),
                StreamFactoryInterface::class => $psr17,
                RequestFactoryInterface::class => $psr17,
                ClientInterface::class => $client,
            ])
            ->build();
    }
}
