<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

/**
 * The outcome of a command run by a CommandRunnerInterface.
 */
final readonly class CommandResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout = '',
        public string $stderr = ''
    ) {
    }
}
