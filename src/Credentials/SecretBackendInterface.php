<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

/**
 * An OS secret store (macOS Keychain, and later Linux Secret Service) that holds named secrets for Terminus.
 *
 * Implementations throw SecretBackendException when the store can't be used (locked, missing, denied, timed out),
 * so callers can fall back to files or report the error.
 */
interface SecretBackendInterface
{
    /**
     * A human-readable name for messages, e.g. "macOS Keychain".
     */
    public function name(): string;

    /**
     * Whether this backend can be used on this machine at all (right OS, tool installed).
     */
    public function isAvailable(): bool;

    /**
     * Returns the secret, or null if no secret with this key exists.
     *
     * @throws SecretBackendException
     */
    public function read(string $key): ?string;

    /**
     * Creates or replaces the secret.
     *
     * @throws SecretBackendException
     */
    public function write(string $key, string $secret): void;

    /**
     * Deletes the secret. Deleting a secret that doesn't exist is not an error.
     *
     * @throws SecretBackendException
     */
    public function delete(string $key): void;
}
