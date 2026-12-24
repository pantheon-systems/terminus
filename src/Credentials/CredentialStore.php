<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

use Pantheon\Terminus\DataStore\DataStoreInterface;
use Pantheon\Terminus\Exceptions\TerminusException;

/**
 * A credential data store backed by an OS secret store, with the credential files as a fallback or for cleanup.
 *
 * Fallback mode (credential_store "auto", a FallbackState is given):
 * - reads try the secret store first, then the files;
 * - if the secret store fails, the rest of the run uses the files (FallbackState warns once);
 * - changes made while the secret store was failing are finished the next time it works: a value written to the
 *   files instead is marked as pending, and the next read moves it into the secret store (it is newer) and deletes
 *   the file; a removal that couldn't reach the secret store is recorded in PENDING_DELETES and done later.
 *
 * Strict mode (credential_store names a backend, no FallbackState): credentials are never read from or written to
 * the files, and a secret store failure is an error.
 *
 * In both modes, plaintext copies don't outlive the secret store's: after a successful save, the file copy of the
 * same key is deleted, and a removal also removes the file copy.
 */
final class CredentialStore implements DataStoreInterface, ClearableStoreInterface
{
    use IteratesKeysTrait;

    /** Property marking a file copy that is newer than the secret store's. */
    public const PENDING_MARKER = 'terminus_pending_secure_store';

    /** File-store key listing keys still to remove from the secret store. Not an email, so never read as a token. */
    public const PENDING_DELETES = 'terminus-pending-deletes';

    /** Entry in PENDING_DELETES meaning "remove everything" (a logout while the secret store failed). */
    private const ALL_KEYS = '*';

    private bool $pendingDeletesDone = false;

    public function __construct(
        private readonly SecretStore $secure,
        private readonly DataStoreInterface $files,
        private readonly ?FallbackState $state
    ) {
    }

    public function get($key)
    {
        if ($this->isStrict()) {
            return $this->trySecure(fn (SecretStore $store) => $store->get($key), fn () => null);
        }

        $fileValue = $this->files->get($key);
        if ($this->isPending($fileValue)) {
            $value = $this->withoutMarker($fileValue);
            $promoted = $this->trySecure(function (SecretStore $store) use ($key, $value) {
                $store->set($key, $value);
                return true;
            }, fn () => false);
            if ($promoted) {
                $this->files->remove($key);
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

        if (!$saved) {
            // Only reachable in fallback mode: in strict mode trySecure() throws.
            $this->files->set($key, $this->withMarker($data));
            return;
        }
        if ($this->files->has($key)) {
            $this->files->remove($key);
        }
    }

    public function has($key)
    {
        if ($this->trySecure(fn (SecretStore $store) => $store->has($key), fn () => false)) {
            return true;
        }
        return !$this->isStrict() && $this->files->has($key);
    }

    public function remove($key)
    {
        $removed = $this->trySecure(function (SecretStore $store) use ($key) {
            $store->remove($key);
            return true;
        }, fn () => false);
        $this->files->remove($key);
        if (!$removed) {
            $this->addPendingDelete((string) $key);
        }
    }

    /**
     * Removes everything: the whole secret (even entries that can't be listed right now) and every file copy.
     */
    public function removeAll(): void
    {
        $removed = $this->trySecure(function (SecretStore $store) {
            $store->removeAll();
            return true;
        }, fn () => false);
        foreach ($this->fileKeys() as $key) {
            $this->files->remove($key);
        }
        if (!$removed) {
            $this->addPendingDelete(self::ALL_KEYS);
        }
    }

    public function keys()
    {
        $keys = $this->trySecure(fn (SecretStore $store) => $store->keys(), fn () => []);
        if (!$this->isStrict()) {
            $keys = array_merge($keys, $this->fileKeys());
        }
        return array_values(array_unique($keys));
    }

    private function isStrict(): bool
    {
        return $this->state === null;
    }

    /**
     * @return string[]
     */
    private function fileKeys(): array
    {
        return array_values(array_diff($this->files->keys(), [self::PENDING_DELETES]));
    }

    /**
     * Runs $operation against the secret store, or $fallback once the secret store has failed in this run.
     *
     * @throws TerminusException In strict mode, if the secret store fails.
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
            if ($this->state === null) {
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
     * Removes from the secret store what an earlier run could only remove from the files.
     *
     * @throws SecretBackendException
     */
    private function finishPendingDeletes(): void
    {
        if ($this->pendingDeletesDone) {
            return;
        }
        $pending = $this->pendingDeletes();
        if (in_array(self::ALL_KEYS, $pending, true)) {
            $this->secure->removeAll();
        } else {
            foreach ($pending as $key) {
                $this->secure->remove($key);
            }
        }
        if ($pending !== []) {
            $this->files->remove(self::PENDING_DELETES);
        }
        $this->pendingDeletesDone = true;
    }

    /**
     * @return string[]
     */
    private function pendingDeletes(): array
    {
        $value = $this->files->get(self::PENDING_DELETES);
        $keys = $value instanceof \stdClass && isset($value->keys) && is_array($value->keys) ? $value->keys : [];
        return array_values(array_filter($keys, 'is_string'));
    }

    private function addPendingDelete(string $key): void
    {
        $keys = $this->pendingDeletes();
        if (!in_array($key, $keys, true)) {
            $keys[] = $key;
        }
        $this->files->set(self::PENDING_DELETES, ['keys' => $keys]);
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
