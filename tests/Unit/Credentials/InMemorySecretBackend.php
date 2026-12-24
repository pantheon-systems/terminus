<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use Pantheon\Terminus\Credentials\SecretBackendException;
use Pantheon\Terminus\Credentials\SecretBackendInterface;

/**
 * A secret backend held in memory, which can be told to fail.
 */
final class InMemorySecretBackend implements SecretBackendInterface
{
    /** @var array<string, string> */
    public array $secrets = [];
    public bool $available = true;
    public bool $failReads = false;
    public bool $failWrites = false;
    public int $reads = 0;
    public int $writes = 0;

    public function name(): string
    {
        return 'test secret store';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function read(string $key): ?string
    {
        $this->reads++;
        if ($this->failReads) {
            throw new SecretBackendException('the store is locked');
        }
        return $this->secrets[$key] ?? null;
    }

    public function write(string $key, string $secret): void
    {
        $this->writes++;
        if ($this->failWrites) {
            throw new SecretBackendException('writing was denied');
        }
        $this->secrets[$key] = $secret;
    }

    public function delete(string $key): void
    {
        if ($this->failWrites) {
            throw new SecretBackendException('writing was denied');
        }
        unset($this->secrets[$key]);
    }
}
