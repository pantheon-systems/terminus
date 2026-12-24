<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use Psr\Log\AbstractLogger;

/**
 * Keeps log records so tests can check warnings.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array{level: mixed, message: string, context: array}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * @return array<int, array{level: mixed, message: string, context: array}>
     */
    public function warnings(): array
    {
        return array_values(array_filter($this->records, fn ($r) => $r['level'] === 'warning'));
    }
}
