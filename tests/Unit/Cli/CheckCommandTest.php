<?php

declare(strict_types=1);

namespace PHPdot\Filesystem\Tests\Unit\Cli;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPdot\Filesystem\Adapter\InMemoryAdapter;
use PHPdot\Filesystem\Adapter\S3\S3Config;
use PHPdot\Filesystem\Cli\CheckCommand;
use PHPdot\Filesystem\Filesystem;
use PHPdot\Filesystem\FilesystemConfig;
use PHPdot\Filesystem\Tests\Unit\StubAdapter;
use PHPdot\Filesystem\Write\WriteContents;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class CheckCommandTest extends TestCase
{
    #[Test]
    public function aWorkingFilesystemPassesEveryStepAndKeepsNothing(): void
    {
        $factory = new Psr17Factory();
        $adapter = new InMemoryAdapter($factory);
        $tester = new CommandTester(new CheckCommand(new Filesystem($adapter, new WriteContents($factory)), new FilesystemConfig(driver: 'memory')));

        $exit = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Checking the memory filesystem.', $display);
        self::assertStringContainsString('Read it back, byte for byte.', $display);
        self::assertStringContainsString('Found it in a listing of ' . CheckCommand::FOLDER, $display);
        self::assertStringContainsString('write, read, list and delete all succeeded', $display);
        self::assertSame([], iterator_to_array($adapter->listContents(CheckCommand::FOLDER, true), false));
        self::assertFalse($adapter->directoryExists(CheckCommand::FOLDER));
    }

    #[Test]
    public function aFailedStepIsNamedWithWhatTheBackendAnswered(): void
    {
        $factory = new Psr17Factory();
        $adapter = new StubAdapter(new InMemoryAdapter($factory), new RuntimeException('AccessDenied: the key may not write this bucket'));
        $config = new FilesystemConfig(driver: 's3', s3: new S3Config(bucket: 'net5-files', region: 'auto', endpoint: 'https://account.r2.example'));
        $tester = new CommandTester(new CheckCommand(new Filesystem($adapter, new WriteContents($factory)), $config));

        $exit = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString("Checking the s3 bucket 'net5-files' (region auto, at https://account.r2.example).", $display);
        self::assertStringContainsString('The write step failed:', $display);
        self::assertStringContainsString('AccessDenied: the key may not write this bucket', $display);
        self::assertStringNotContainsString('✔', $display);
    }
}
