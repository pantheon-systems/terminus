<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

use Consolidation\Config\ConfigInterface;
use Pantheon\Terminus\DataStore\DataStoreInterface;
use Pantheon\Terminus\DataStore\FileStore;
use Pantheon\Terminus\Exceptions\TerminusException;
use Psr\Log\LoggerInterface;

/**
 * Builds the session and saved-token stores from the credential_store setting (TERMINUS_CREDENTIAL_STORE):
 *
 * - "auto" (default): the OS secret store when there is one for this OS and it works, with 0600 files as the
 *   fallback. No secret store for this OS (Linux, until Secret Service support lands) means files, silently.
 * - "file": files only; Terminus never touches an OS secret store.
 * - a backend name ("keychain"): that backend only; if it fails, the command fails.
 *
 * Adding a backend (e.g. Linux Secret Service) means adding it to the $backends map in create() and naming it as
 * the platform default for its OS.
 */
final class CredentialStoreFactory
{
    public const AUTO = 'auto';
    public const FILE = 'file';
    public const KEYCHAIN = 'keychain';

    /** Directories holding credential files are private to the user. */
    private const DIRECTORY_MODE = 0700;

    private bool $resolved = false;
    private ?SecretBackendInterface $backend = null;
    private bool $strict = false;
    private ?FallbackState $state = null;

    /**
     * @param array<string, SecretBackendInterface> $backends Backends by credential_store name.
     * @param string|null $platformBackend The backend "auto" uses on this OS, or null for none.
     */
    public function __construct(
        private readonly string $mode,
        private readonly string $sessionDirectory,
        private readonly string $tokensDirectory,
        private readonly LoggerInterface $logger,
        private readonly array $backends,
        private readonly ?string $platformBackend
    ) {
    }

    public static function create(ConfigInterface $config, LoggerInterface $logger): self
    {
        return new self(
            (string) ($config->get('credential_store') ?? self::AUTO),
            (string) $config->get('cache_dir'),
            (string) $config->get('tokens_dir'),
            $logger,
            [self::KEYCHAIN => new MacKeychainBackend(new ProcessCommandRunner())],
            PHP_OS_FAMILY === 'Darwin' ? self::KEYCHAIN : null
        );
    }

    /**
     * The store for the session (key "session"). Its file fallback is the cache directory.
     */
    public function sessionStore(): DataStoreInterface
    {
        return new LazyStore(fn () => $this->build('session', $this->sessionDirectory));
    }

    /**
     * The store for saved tokens (keyed by account email). Its file fallback is the tokens directory.
     */
    public function tokenStore(): DataStoreInterface
    {
        return new LazyStore(fn () => $this->build('tokens', $this->tokensDirectory));
    }

    private function build(string $secretName, string $directory): DataStoreInterface
    {
        $this->resolve();
        if ($this->backend === null) {
            return $this->fileStore($directory);
        }
        // In strict mode the files are only cleaned up, never read or written (see CredentialStore).
        return new CredentialStore(
            new SecretStore($this->backend, $secretName),
            $this->fileStore($directory),
            $this->strict ? null : $this->state
        );
    }

    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }
        $mode = strtolower(trim($this->mode));
        if ($mode === '' || $mode === self::AUTO) {
            $this->resolveAuto();
        } elseif ($mode !== self::FILE) {
            $this->resolveStrict($mode);
        }
        $this->resolved = true;
    }

    private function resolveAuto(): void
    {
        if ($this->platformBackend === null || !isset($this->backends[$this->platformBackend])) {
            return;
        }
        $backend = $this->backends[$this->platformBackend];
        if (!$backend->isAvailable()) {
            $this->logger->warning(
                'The {backend} is not available, so Terminus credentials are stored in files in {location}. Set'
                . ' TERMINUS_CREDENTIAL_STORE=file to hide this warning.',
                ['backend' => $backend->name(), 'location' => $this->fileLocation()]
            );
            return;
        }
        $this->backend = $backend;
        $this->state = new FallbackState($this->logger, $backend->name(), $this->fileLocation());
    }

    private function resolveStrict(string $mode): void
    {
        if (!isset($this->backends[$mode])) {
            throw new TerminusException(
                'Unknown credential store "{mode}" in TERMINUS_CREDENTIAL_STORE. Use one of: {modes}.',
                ['mode' => $mode, 'modes' => implode(', ', $this->modes())]
            );
        }
        $backend = $this->backends[$mode];
        if (!$backend->isAvailable()) {
            throw new TerminusException(
                'TERMINUS_CREDENTIAL_STORE is "{mode}", but the {backend} is not available on this system. Set it'
                . ' to "auto" or "file" instead.',
                ['mode' => $mode, 'backend' => $backend->name()]
            );
        }
        $this->backend = $backend;
        $this->strict = true;
    }

    /**
     * @return string[]
     */
    private function modes(): array
    {
        return array_merge([self::AUTO, self::FILE], array_keys($this->backends));
    }

    private function fileLocation(): string
    {
        if ($this->tokensDirectory === $this->sessionDirectory) {
            return $this->sessionDirectory;
        }
        return sprintf('%s (session) and %s (tokens)', $this->sessionDirectory, $this->tokensDirectory);
    }

    private function fileStore(string $directory): FileStore
    {
        return new FileStore($directory, self::DIRECTORY_MODE);
    }
}
