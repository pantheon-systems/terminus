<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

use Psr\Log\LoggerInterface;

/**
 * Shared by the session and token stores of one Terminus run: once the secret backend fails, both use files for
 * the rest of the run, and the user is warned once.
 */
final class FallbackState
{
    private bool $degraded = false;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $backendName,
        private readonly string $fileLocation
    ) {
    }

    public function isDegraded(): bool
    {
        return $this->degraded;
    }

    public function degrade(string $reason): void
    {
        if ($this->degraded) {
            return;
        }
        $this->degraded = true;
        $this->logger->warning(
            'Could not use the {backend} for Terminus credentials ({reason}). Using files in {location} for this'
            . ' command instead. Set TERMINUS_CREDENTIAL_STORE=file to always use files and hide this warning.',
            ['backend' => $this->backendName, 'reason' => $reason, 'location' => $this->fileLocation]
        );
    }
}
