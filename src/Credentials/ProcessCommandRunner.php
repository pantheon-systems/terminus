<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Runs secret backend commands with Symfony Process.
 */
final class ProcessCommandRunner implements CommandRunnerInterface
{
    /**
     * @param float $timeoutSeconds A locked keychain can block on an unlock prompt; give the user time to answer it,
     *   but don't hang forever when nobody is there (SSH, CI).
     */
    public function __construct(private readonly float $timeoutSeconds = 60.0)
    {
    }

    public function run(array $command, ?string $input = null): CommandResult
    {
        $process = new Process($command, null, null, $input, $this->timeoutSeconds);
        try {
            $process->run();
        } catch (ProcessException $e) {
            throw new SecretBackendException(
                sprintf('could not run %s: %s', $command[0] ?? 'command', $e->getMessage()),
                0,
                $e
            );
        }

        return new CommandResult(
            $process->getExitCode() ?? -1,
            $process->getOutput(),
            $process->getErrorOutput()
        );
    }
}
