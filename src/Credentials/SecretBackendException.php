<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

/**
 * Thrown when an OS secret store can't be read or written.
 */
class SecretBackendException extends \RuntimeException
{
}
