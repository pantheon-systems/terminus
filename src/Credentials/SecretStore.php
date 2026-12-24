<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

use Pantheon\Terminus\DataStore\DataStoreInterface;

/**
 * A data store kept as one secret in an OS secret backend: a JSON object mapping each key to its value.
 *
 * One secret per store (one for saved tokens, keyed by email; one for the session) because secret backends can't
 * cheaply list their items, and it keeps a command to one backend read per store.
 *
 * Values come back the way FileStore returns them: decoded as objects, with an `id` property set to the key.
 *
 * Known limitation: writes replace the whole secret, so two Terminus processes saving different keys at the same
 * moment (e.g. two concurrent auth:login runs) can lose one of the saves. Only login and session refreshes write.
 */
final class SecretStore implements DataStoreInterface, ClearableStoreInterface
{
    use IteratesKeysTrait;

    /** @var array<string, mixed>|null Decoded entries, loaded on first use. */
    private ?array $entries = null;

    public function __construct(
        private readonly SecretBackendInterface $backend,
        private readonly string $secretName
    ) {
    }

    public function backend(): SecretBackendInterface
    {
        return $this->backend;
    }

    public function get($key)
    {
        $entries = $this->load();
        if (!array_key_exists((string) $key, $entries)) {
            return null;
        }
        // Hand out a copy, so callers can't change the cached entry.
        $value = $this->normalize($entries[(string) $key]);
        if ($value instanceof \stdClass) {
            $value->id = $key;
        }
        return $value;
    }

    public function set($key, $data)
    {
        $entries = $this->load();
        $entries[(string) $key] = $this->normalize($data);
        $this->persist($entries);
    }

    public function has($key)
    {
        return array_key_exists((string) $key, $this->load());
    }

    public function remove($key)
    {
        $entries = $this->load();
        if (!array_key_exists((string) $key, $entries)) {
            return;
        }
        unset($entries[(string) $key]);
        $this->persist($entries);
    }

    public function keys()
    {
        return array_map('strval', array_keys($this->load()));
    }

    /**
     * Deletes the whole secret without reading it first, so it works even if the secret can't be decoded.
     */
    public function removeAll(): void
    {
        $this->persist([]);
    }

    /**
     * @return array<string, mixed>
     */
    private function load(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }
        $raw = $this->backend->read($this->secretName);
        if ($raw === null || $raw === '') {
            return $this->entries = [];
        }
        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SecretBackendException(
                sprintf('the "%s" item in the %s is not valid JSON', $this->secretName, $this->backend->name()),
                0,
                $e
            );
        }
        if (!$decoded instanceof \stdClass) {
            throw new SecretBackendException(
                sprintf('the "%s" item in the %s is not a JSON object', $this->secretName, $this->backend->name())
            );
        }
        return $this->entries = get_object_vars($decoded);
    }

    /**
     * @param array<string, mixed> $entries
     */
    private function persist(array $entries): void
    {
        if ($entries === []) {
            $this->backend->delete($this->secretName);
        } else {
            // Default flags escape non-ASCII, so the secret is plain ASCII and `security -w` prints it as is.
            $this->backend->write($this->secretName, json_encode((object) $entries, JSON_THROW_ON_ERROR));
        }
        $this->entries = $entries;
    }

    /**
     * Round-trips a value through JSON, matching what FileStore stores and returns.
     */
    private function normalize(mixed $value): mixed
    {
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    }
}
