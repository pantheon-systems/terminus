<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Config;

use Consolidation\Config\ConfigInterface;

/**
 * Implements ConfigAwareInterface for classes that receive the Terminus
 * configuration from the container.
 */
trait ConfigAwareTrait
{
    /**
     * @var \Consolidation\Config\ConfigInterface
     */
    protected $config;

    /**
     * @param \Consolidation\Config\ConfigInterface $config
     *
     * @return $this
     */
    public function setConfig(ConfigInterface $config)
    {
        $this->config = $config;

        return $this;
    }

    /**
     * Returns the Terminus configuration. Typed as TerminusConfig to help IDE
     * completion.
     *
     * @return TerminusConfig
     */
    public function getConfig(): TerminusConfig
    {
        return $this->config;
    }
}
