<?php

namespace Pantheon\Terminus\Commands\Dashboard;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class ViewCommand.
 *
 * Uses the Public API v1: the site from GET /sites/by-name/{name} (or GET /sites/{siteId} for a UUID) and,
 * for <site>.<env>, the environment from GET /sites/{siteId}/environments. With no argument it makes no
 * API call.
 *
 * @package Pantheon\Terminus\Commands\Dashboard
 */
class ViewCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Displays the URL for the Pantheon Dashboard or opens the Dashboard in a browser.
     *
     * @interact
     *
     * @command dashboard:view
     * @aliases dashboard
     *
     * @option boolean $print Print URL only
     *
     * @param string|null $site_env Site & environment in the format `site-name.env`
     * @param array $options
     *
     * @return string|null
     *
     * @usage Opens browser to your current workspace on the Pantheon Dashboard.
     * @usage --print Prints the URL for your current workspace on the Pantheon Dashboard.
     * @usage <site> Opens browser to <site> on the Pantheon Dashboard.
     * @usage <site>.<env> Opens browser to <site>'s <env> environment on the Pantheon Dashboard.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function view($site_env = null, array $options = ['print' => false])
    {
        if ($options['print']) {
            return $this->getDashboardUrl($site_env);
        }
        $this->getContainer()
            ->get(LocalMachineHelper::class)
            ->openUrl($this->getDashboardUrl($site_env));

        return null;
    }

    /**
     * Returns the dashboard URL.
     *
     * @param string|null $site_env
     *
     * @return string
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    private function getDashboardUrl(?string $site_env): string
    {
        if (null === $site_env) {
            return $this->session()->getUser()->dashboardUrl();
        }

        $resolver = new SiteEnvResolver($this->publicApi);
        $parts = explode('.', $site_env);
        $site_id = $resolver->resolveSiteId($parts[0]);
        if (SiteEnvResolver::isUuid($parts[0])) {
            // A UUID is not checked by resolveSiteId(); 4.x loaded the site, so a bad ID still fails here.
            $resolver->getSite($site_id);
        }
        // Same URLs as Site::dashboardUrl() and Environment::dashboardUrl().
        $config = $this->getConfig();
        $url = "{$config->get('dashboard_protocol')}://{$config->get('dashboard_host')}/site-redirect/{$site_id}/";
        if (count($parts) > 1) {
            $env = $resolver->getEnvironment($site_id, $parts[1]);
            $url .= "environment/{$env['id']}/";
        }
        return $url;
    }
}
