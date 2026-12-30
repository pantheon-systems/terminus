<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Config;

/**
 * Marks a class that should receive the Terminus configuration from the
 * container. See Terminus::configureContainer().
 */
interface ConfigAwareInterface extends \Consolidation\Config\ConfigAwareInterface
{
}
