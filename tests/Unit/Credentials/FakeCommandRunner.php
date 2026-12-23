<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use Pantheon\Terminus\Credentials\CommandResult;
use Pantheon\Terminus\Credentials\CommandRunnerInterface;
use Pantheon\Terminus\Credentials\SecretBackendException;

/**
 * Records the commands a backend runs and answers with queued results.
 */
final class FakeCommandRunner implements CommandRunnerInterface
{
    /** @var array<int, array{command: string[], input: ?string}> */
    public array $calls = [];

    /** @var array<int, CommandResult|SecretBackendException> */
    private array $results = [];

    public function willReturn(CommandResult|SecretBackendException ...$results): self
    {
        array_push($this->results, ...$results);
        return $this;
    }

    public function run(array $command, ?string $input = null): CommandResult
    {
        $this->calls[] = ['command' => $command, 'input' => $input];
        // Unless told otherwise: deletes find nothing (exit 44, so leftover-part cleanup stops), the rest succeed.
        $default = new CommandResult(($command[1] ?? '') === 'delete-generic-password' ? 44 : 0);
        $result = array_shift($this->results) ?? $default;
        if ($result instanceof SecretBackendException) {
            throw $result;
        }
        return $result;
    }
}
