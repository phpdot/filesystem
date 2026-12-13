<?php

declare(strict_types=1);

/**
 * One step of filesystem:check failed; the message names the step and what the backend answered.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Filesystem\Exception;

use RuntimeException;

final class FilesystemCheckFailed extends RuntimeException implements FilesystemException
{
    public function errorCode(): string
    {
        return 'filesystem.check_failed';
    }
}
