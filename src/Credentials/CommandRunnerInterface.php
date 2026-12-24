<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

/**
 * Runs an external command for a secret backend. Tests replace it with a fake.
 */
interface CommandRunnerInterface
{
    /**
     * @param string[] $command The command and its arguments, run without a shell.
     * @param string|null $input Written to the command's stdin, so secrets never appear in the process list.
     *
     * @throws SecretBackendException If the command can't be started or times out.
     */
    public function run(array $command, ?string $input = null): CommandResult;
}
