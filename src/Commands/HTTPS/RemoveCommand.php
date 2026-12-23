<?php

namespace Pantheon\Terminus\Commands\HTTPS;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Commands\WorkflowProcessingTrait;
use Pantheon\Terminus\Site\SiteAwareInterface;
use Pantheon\Terminus\Site\SiteAwareTrait;

/**
 * Class RemoveCommand.
 *
 * @package Pantheon\Terminus\Commands\HTTPS
 */
class RemoveCommand extends TerminusCommand implements SiteAwareInterface
{
    use SiteAwareTrait;
    use WorkflowProcessingTrait;

    /**
     * Disables HTTPS and removes the SSL certificate from the environment.
     *
     * @authorize
     * @interact
     *
     * @command https:remove
     * @aliases https:disable https:rm
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @usage <site>.<env> Disables HTTPS and removes the SSL certificate from <site>'s <env> environment.
     *
     * @deprecated This only applies to legacy environments that still have a custom HTTPS certificate installed.
     *   This command will be removed in Terminus 5.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function remove($site_env)
    {
        $this->log()->warning(
            'The "https:remove" command is deprecated. ' .
            'It only applies to legacy environments with a custom HTTPS certificate installed. ' .
            'See https://pantheon.io/docs/https. ' .
            'This command will be removed in Terminus 5.'
        );

        // Launch a workflow to remove the cert, bindings will be converged as part of this
        $workflow = $this->getEnv($site_env)->disableHttpsCertificate();

        // Wait for the workflow to complete.
        $this->processWorkflow($workflow);
        $this->log()->notice($workflow->getMessage());
    }
}
