<?php

declare(strict_types=1);

/**
 * Proves the configured filesystem works end to end: writes one small file, reads it back, finds it in a listing
 * and deletes it, saying plainly which step failed and what the backend answered.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem\Cli;

use PHPdot\Console\Command;
use PHPdot\Filesystem\Contract\FilesystemInterface;
use PHPdot\Filesystem\Contract\StorageAttributes;
use PHPdot\Filesystem\Exception\FilesystemCheckFailed;
use PHPdot\Filesystem\FilesystemConfig;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'filesystem:check',
    description: 'Write, read, list and delete one small file on the configured filesystem, and say which step failed.',
)]
final class CheckCommand extends Command
{
    /**
     * The folder the check writes in, so a file left behind by a failed delete is easy to find.
     */
    public const string FOLDER = 'phpdot-filesystem-check';

    /**
     * @param FilesystemInterface $filesystem The configured filesystem
     * @param FilesystemConfig $config Which driver and bucket it is, to say what is checked
     */
    public function __construct(
        private readonly FilesystemInterface $filesystem,
        private readonly FilesystemConfig $config,
    ) {
        parent::__construct();
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     *
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->info($output, 'Checking ' . $this->target() . '.');

        $path = self::FOLDER . '/' . bin2hex(random_bytes(8)) . '.txt';
        $contents = 'phpdot filesystem check ' . bin2hex(random_bytes(8));
        $written = false;
        $deleted = false;

        try {
            $this->step($output, 'write', "Wrote {$path}.", function () use ($path, $contents, &$written): void {
                $this->filesystem->write($path, $contents);
                $written = true;
            });
            $this->step($output, 'read', 'Read it back, byte for byte.', function () use ($path, $contents): void {
                $read = $this->filesystem->read($path);

                if ($read !== $contents) {
                    throw new RuntimeException(sprintf('it came back as %d bytes that differ from the %d written.', strlen($read), strlen($contents)));
                }
            });
            $this->step($output, 'list', 'Found it in a listing of ' . self::FOLDER . '.', function () use ($path): void {
                $paths = array_map(static fn(StorageAttributes $item): string => $item->path(), $this->filesystem->listContents(self::FOLDER)->toArray());

                if (!in_array($path, $paths, true)) {
                    throw new RuntimeException('the listing of ' . self::FOLDER . ' did not include it (' . count($paths) . ' item(s) listed).');
                }
            });
            $this->step($output, 'delete', 'Deleted it, and it is gone.', function () use ($path, &$deleted): void {
                $this->filesystem->delete($path);
                $deleted = true;

                if ($this->filesystem->fileExists($path)) {
                    throw new RuntimeException('the delete answered, yet the file still exists.');
                }

                if ($this->filesystem->listContents(self::FOLDER)->toArray() === []) {
                    $this->filesystem->deleteDirectory(self::FOLDER);
                }
            });
        } catch (FilesystemCheckFailed $failed) {
            $this->error($output, $failed->getMessage());

            if ($written && !$deleted) {
                $this->leaveNothingBehind($output, $path);
            }

            return self::FAILURE;
        }

        $this->success($output, 'The filesystem works: write, read, list and delete all succeeded.');

        return self::SUCCESS;
    }

    /**
     * @param callable(): void $run
     *
     * @throws FilesystemCheckFailed When the step throws, naming the step and the backend's answer
     */
    private function step(OutputInterface $output, string $name, string $done, callable $run): void
    {
        try {
            $run();
        } catch (Throwable $e) {
            throw new FilesystemCheckFailed(sprintf('The %s step failed: %s', $name, $e->getMessage()), previous: $e);
        }

        $output->writeln('  <info>✔</info> ' . $done);
    }

    private function leaveNothingBehind(OutputInterface $output, string $path): void
    {
        try {
            $this->filesystem->delete($path);
            $output->writeln("  The test file {$path} was removed.");
        } catch (Throwable) {
            $this->warning($output, "The test file {$path} could not be removed; delete it by hand.");
        }
    }

    private function target(): string
    {
        if ($this->config->driver !== 's3' || $this->config->s3 === null) {
            return "the {$this->config->driver} filesystem";
        }

        $s3 = $this->config->s3;
        $where = $s3->endpoint ?? 'AWS';

        return "the s3 bucket '{$s3->bucket}' (region {$s3->region}, at {$where})";
    }
}
