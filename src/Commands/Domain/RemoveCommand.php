<?php

namespace Pantheon\Terminus\Commands\Domain;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusProcessException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class RemoveCommand.
 *
 * Uses the Public API v1: DELETE /sites/{siteId}/environments/{env}/domains/{domain}.
 *
 * @package Pantheon\Terminus\Commands\Domain
 */
class RemoveCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Disassociates a domain from the environment.
     *
     * @interact
     *
     * @command domain:remove
     * @aliases domain:rm
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param string $domain Domain e.g. `example.com`
     *
     * @usage <site>.<env> <domain_name> Disassociates <domain_name> from <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function remove($site_env, $domain)
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        // 4.x read the domain list first and failed with "Could not find a domain identified by ..."
        // for an unknown domain. v1 has no domain reads (DEVX-8142), so the DELETE reports that itself.
        try {
            $this->publicApi->delete(Client::path(
                '/sites/%s/environments/%s/domains/%s',
                $siteEnv->siteId,
                $siteEnv->envName,
                (string) $domain
            ));
        } catch (PublicApiException $e) {
            throw new TerminusProcessException(
                'Domain remove failed. {site}.{env} => {domain}: {error}',
                [
                    'site' => $siteEnv->siteName,
                    'env' => $siteEnv->envName,
                    'domain' => $domain,
                    'error' => $e->getMessage(),
                ],
                $e->getCode()
            );
        }

        $this->log()->notice(
            'Removed {domain} from {site}.{env}',
            ['domain' => $domain, 'site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
        );
    }
}
