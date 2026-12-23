<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

use Pantheon\Terminus\DataStore\DataStoreInterface;
use Pantheon\Terminus\Exceptions\TerminusException;

/**
 * A credential data store backed by an OS secret store, with or without a file fallback.
 *
 * With a fallback (credential_store "auto"):
 * - reads try the secret store first, then the files;
 * - if the secret store fails, the rest of the run uses the files (FallbackState warns once);
 * - after a successful write to the secret store, a file copy of the same key is deleted, so a plaintext copy left
 *   by an earlier fallback doesn't stay on disk.
 *
 * Changes made while the secret store was failing are finished the next time it works:
 * - a value written to the files instead is marked as pending; the next read moves it into the secret store
 *   (it is newer than whatever the secret store holds) and deletes the file;
 * - a key removed from the files only is recorded in PENDING_DELETES; the first secret store operation of a later
 *   run removes it from the secret store too, so a logout during a failure doesn't leave the credential behind.
 *
 * Without a fallback (credential_store names a backend), a secret store failure is an error.
 */
final class CredentialStore implements DataStoreInterface
{
    use IteratesKeysTrait;

    /** Property marking a file copy that is newer than the secret store's. */
    public const PENDING_MARKER = 'terminus_pending_secure_store';

    /** File-store key listing keys still to remove from the secret store. Not an email, so never read as a token. */
    public const PENDING_DELETES = 'terminus-pending-deletes';

    private bool $pendingDeletesDone = false;

    public function __construct(
        private readonly SecretStore $secure,
        private readonly ?DataStoreInterface $fallback,
        private readonly ?FallbackState $state
    ) {
    }

    public function get($key)
    {
        $fileValue = $this->fallback?->get($key);
        if ($this->isPending($fileValue)) {
            $value = $this->withoutMarker($fileValue);
            $promoted = $this->trySecure(function (SecretStore $store) use ($key, $value) {
                $store->set($key, $value);
                return true;
            }, fn () => false);
            if ($promoted) {
                $this->fallback->remove($key);
            }
            return $value;
        }

        $value = $this->trySecure(fn (SecretStore $store) => $store->get($key), fn () => null);
        return $value ?? $fileValue;
    }

    public function set($key, $data)
    {
        $saved = $this->trySecure(function (SecretStore $store) use ($key, $data) {
            $store->set($key, $data);
            return true;
        }, fn () => false);

        if ($this->fallback === null) {
            return;
        }
        if (!$saved) {
            $this->fallback->set($key, $this->withMarker($data));
            return;
        }
        if ($this->fallback->has($key)) {
            $this->fallback->remove($key);
        }
    }

    public function has($key)
    {
        if ($this->trySecure(fn (SecretStore $store) => $store->has($key), fn () => false)) {
            return true;
        }
        return $this->fallback !== null && $this->fallback->has($key);
    }

    public function remove($key)
    {
        $removed = $this->trySecure(function (SecretStore $store) use ($key) {
            $store->remove($key);
            return true;
        }, fn () => false);
        if ($this->fallback === null) {
            return;
        }
        $this->fallback->remove($key);
        if (!$removed) {
            $this->addPendingDelete((string) $key);
        }
    }

    public function keys()
    {
        $keys = $this->trySecure(fn (SecretStore $store) => $store->keys(), fn () => []);
        if ($this->fallback !== null) {
            $keys = array_merge($keys, array_diff($this->fallback->keys(), [self::PENDING_DELETES]));
        }
        return array_values(array_unique($keys));
    }

    /**
     * Runs $operation against the secret store, or $fallback once the secret store has failed in this run.
     *
     * @throws TerminusException If the secret store fails and there is no file fallback.
     */
    private function trySecure(callable $operation, callable $fallback): mixed
    {
        if ($this->state !== null && $this->state->isDegraded()) {
            return $fallback();
        }
        try {
            $this->finishPendingDeletes();
            return $operation($this->secure);
        } catch (SecretBackendException $e) {
            if ($this->fallback === null || $this->state === null) {
                throw new TerminusException(
                    'Could not use the {backend} for Terminus credentials: {reason}. Fix the {backend}, or set'
                    . ' TERMINUS_CREDENTIAL_STORE=auto (falls back to files) or TERMINUS_CREDENTIAL_STORE=file.',
                    ['backend' => $this->secure->backend()->name(), 'reason' => $e->getMessage()]
                );
            }
            $this->state->degrade($e->getMessage());
            return $fallback();
        }
    }

    /**
     * Removes from the secret store the keys an earlier run could only remove from the files.
     *
     * @throws SecretBackendException
     */
    private function finishPendingDeletes(): void
    {
        if ($this->pendingDeletesDone || $this->fallback === null) {
            return;
        }
        $pending = $this->pendingDeletes();
        foreach ($pending as $key) {
            $this->secure->remove($key);
        }
        if ($pending !== []) {
            $this->fallback->remove(self::PENDING_DELETES);
        }
        $this->pendingDeletesDone = true;
    }

    /**
     * @return string[]
     */
    private function pendingDeletes(): array
    {
        $value = $this->fallback?->get(self::PENDING_DELETES);
        $keys = $value instanceof \stdClass && isset($value->keys) && is_array($value->keys) ? $value->keys : [];
        return array_values(array_filter($keys, 'is_string'));
    }

    private function addPendingDelete(string $key): void
    {
        $keys = $this->pendingDeletes();
        if (!in_array($key, $keys, true)) {
            $keys[] = $key;
        }
        $this->fallback?->set(self::PENDING_DELETES, ['keys' => $keys]);
    }

    private function isPending(mixed $value): bool
    {
        return $value instanceof \stdClass && !empty($value->{self::PENDING_MARKER});
    }

    private function withMarker(mixed $data): mixed
    {
        $copy = json_decode(json_encode($data, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        if ($copy instanceof \stdClass) {
            $copy->{self::PENDING_MARKER} = true;
            return $copy;
        }
        return $data;
    }

    private function withoutMarker(\stdClass $value): \stdClass
    {
        $copy = clone $value;
        unset($copy->{self::PENDING_MARKER});
        return $copy;
    }
}
