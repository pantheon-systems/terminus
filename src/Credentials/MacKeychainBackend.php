<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

/**
 * Stores secrets as generic passwords in the macOS Keychain, through /usr/bin/security.
 *
 * Why the security CLI and not FFI: FFI is often disabled, and items that `security` creates trust `security` to
 * read them back, so there is no access prompt whichever PHP binary or PHAR runs Terminus.
 *
 * Writes go through `security -i` on stdin, with the secret hex-encoded (-X), so the secret never appears in the
 * process list and needs no quoting. `security -i` reads at most about 4 KB per line: a longer line is cut, and the
 * rest runs as another command (and a cut-off keychain argument means the default keychain is used). So every line
 * is kept well under that limit, and a secret too large for one line is split across several items:
 *
 * - `<key>` holds the secret itself, or, when it's split, CHUNK_MARKER, the number of parts, ":" and the first part;
 * - `<key>.chunk1`, `<key>.chunk2`, ... hold the remaining parts.
 */
final class MacKeychainBackend implements SecretBackendInterface
{
    public const DEFAULT_SERVICE = 'pantheon-terminus';
    public const DEFAULT_BINARY = '/usr/bin/security';

    /** Prefix of a `<key>` item whose secret is split across several items. */
    public const CHUNK_MARKER = 'terminus-chunked:v1:';

    /** Bytes of secret per item: 1500 bytes are 3000 hex digits, leaving room for the other arguments. */
    private const CHUNK_BYTES = 1500;

    /** Longest `security -i` line Terminus writes; `security` itself cuts lines at about 4 KB. */
    private const MAX_LINE_BYTES = 3800;

    /** More parts than this means the item is corrupt, not a real secret. */
    private const MAX_CHUNKS = 200;

    /** errSecItemNotFound, as returned by the security CLI. */
    private const EXIT_NOT_FOUND = 44;

    /**
     * @param string|null $keychain A keychain file to use instead of the default one (tests use a throwaway one).
     *   `security -i` silently falls back to the default keychain when this file is missing, so isAvailable()
     *   requires it to exist.
     */
    public function __construct(
        private readonly CommandRunnerInterface $runner,
        private readonly string $service = self::DEFAULT_SERVICE,
        private readonly ?string $keychain = null,
        private readonly string $binary = self::DEFAULT_BINARY,
        private readonly string $osFamily = PHP_OS_FAMILY
    ) {
    }

    public function name(): string
    {
        return 'macOS Keychain';
    }

    public function isAvailable(): bool
    {
        return $this->osFamily === 'Darwin'
            && is_file($this->binary)
            && is_executable($this->binary)
            && ($this->keychain === null || is_file($this->keychain));
    }

    public function read(string $key): ?string
    {
        $value = $this->readItem($key);
        if ($value === null || !str_starts_with($value, self::CHUNK_MARKER)) {
            return $value;
        }

        $header = substr($value, strlen(self::CHUNK_MARKER));
        $separator = strpos($header, ':');
        $count = $separator === false ? 0 : (int) substr($header, 0, $separator);
        if ($count < 2 || $count > self::MAX_CHUNKS) {
            throw new SecretBackendException(sprintf('the "%s" item in the %s is corrupt', $key, $this->name()));
        }
        $secret = substr($header, $separator + 1);
        for ($index = 1; $index < $count; $index++) {
            $part = $this->readItem($this->chunkKey($key, $index));
            if ($part === null) {
                throw new SecretBackendException(
                    sprintf('part %d of the "%s" item in the %s is missing', $index, $key, $this->name())
                );
            }
            $secret .= $part;
        }
        return $secret;
    }

    public function write(string $key, string $secret): void
    {
        $parts = $this->split($secret);
        $lines = [];
        // The parts first and `<key>` last, so `<key>` only points at parts that are already written.
        foreach (array_slice($parts, 1, null, true) as $index => $part) {
            $lines[] = $this->addLine($this->chunkKey($key, $index), $part);
        }
        $lines[] = $this->addLine($key, $parts[0]);

        $result = $this->runner->run([$this->binary, '-i'], implode('', $lines));
        // In interactive mode a failed command doesn't always change the exit code, but it always prints to stderr.
        if ($result->exitCode !== 0 || trim($result->stderr) !== '') {
            throw $this->failure('save', $key, $result);
        }
        $this->deleteChunksFrom($key, count($parts));
    }

    public function delete(string $key): void
    {
        $this->deleteItem($key);
        $this->deleteChunksFrom($key, 1);
    }

    /**
     * @return array<int, string> The secret as one item, or as a marked first part and the remaining parts.
     */
    private function split(string $secret): array
    {
        if (strlen($secret) <= self::CHUNK_BYTES && !str_starts_with($secret, self::CHUNK_MARKER)) {
            return [$secret];
        }
        $parts = str_split($secret, self::CHUNK_BYTES);
        if (count($parts) > self::MAX_CHUNKS) {
            throw new SecretBackendException(sprintf('the secret is too large for the %s', $this->name()));
        }
        if (count($parts) === 1) {
            // A short secret that happens to start with the marker still needs the header.
            $parts[] = '';
        }
        $parts[0] = self::CHUNK_MARKER . count($parts) . ':' . $parts[0];
        return $parts;
    }

    private function addLine(string $key, string $secret): string
    {
        $arguments = array_merge(
            ['add-generic-password', '-U', '-s', $this->service, '-a', $key, '-X', bin2hex($secret)],
            $this->keychainArgument()
        );
        $line = implode(' ', array_map([$this, 'quote'], $arguments)) . "\n";
        if (strlen($line) > self::MAX_LINE_BYTES) {
            // Never send a line `security -i` would cut: the cut-off part would run as a separate command.
            throw new SecretBackendException(
                sprintf('the command to save the "%s" item would be too long for security -i', $key)
            );
        }
        return $line;
    }

    private function readItem(string $key): ?string
    {
        $result = $this->runner->run(array_merge(
            [$this->binary, 'find-generic-password', '-s', $this->service, '-a', $key, '-w'],
            $this->keychainArgument()
        ));
        if ($result->exitCode === self::EXIT_NOT_FOUND) {
            return null;
        }
        if ($result->exitCode !== 0) {
            throw $this->failure('read', $key, $result);
        }
        // -w prints the secret followed by a newline.
        return substr($result->stdout, -1) === "\n" ? substr($result->stdout, 0, -1) : $result->stdout;
    }

    /**
     * @return bool Whether the item existed.
     */
    private function deleteItem(string $key): bool
    {
        $result = $this->runner->run(array_merge(
            [$this->binary, 'delete-generic-password', '-s', $this->service, '-a', $key],
            $this->keychainArgument()
        ));
        if ($result->exitCode === self::EXIT_NOT_FOUND) {
            return false;
        }
        if ($result->exitCode !== 0) {
            throw $this->failure('delete', $key, $result);
        }
        return true;
    }

    /**
     * Deletes `<key>.chunk<from>`, `<key>.chunk<from+1>`, ... up to the first one that doesn't exist: the parts left
     * over from an earlier, larger secret.
     */
    private function deleteChunksFrom(string $key, int $from): void
    {
        for ($index = max(1, $from); $index <= self::MAX_CHUNKS; $index++) {
            if (!$this->deleteItem($this->chunkKey($key, $index))) {
                return;
            }
        }
    }

    private function chunkKey(string $key, int $index): string
    {
        return sprintf('%s.chunk%d', $key, $index);
    }

    /**
     * @return string[]
     */
    private function keychainArgument(): array
    {
        return $this->keychain === null ? [] : [$this->keychain];
    }

    /**
     * Quotes an argument for `security -i`, which splits its input line on spaces and honours double quotes.
     */
    private function quote(string $argument): string
    {
        if (preg_match('/["\\\\\r\n]/', $argument)) {
            throw new SecretBackendException(
                sprintf('the keychain argument "%s" contains characters that cannot be passed safely', $argument)
            );
        }
        return '"' . $argument . '"';
    }

    private function failure(string $operation, string $key, CommandResult $result): SecretBackendException
    {
        return new SecretBackendException(sprintf(
            'could not %s the "%s" item for service "%s" in the %s: %s',
            $operation,
            $key,
            $this->service,
            $this->name(),
            $this->describe($result)
        ));
    }

    /**
     * The first line of the command's error output, without anything that could be part of a secret.
     *
     * `security -i` echoes the command it rejects, and that command holds the hex-encoded secret, so any run of hex
     * digits is removed. Then the message is safe to show and log.
     */
    private function describe(CommandResult $result): string
    {
        $detail = trim((string) strtok(trim($result->stderr), "\n"));
        $detail = (string) preg_replace('/[0-9a-fA-F]{8,}/', '[redacted]', $detail);
        if ($detail === '') {
            return sprintf('exit code %d', $result->exitCode);
        }
        return sprintf('%s (exit code %d)', $detail, $result->exitCode);
    }
}
