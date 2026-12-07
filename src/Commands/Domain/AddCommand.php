<?php

namespace Pantheon\Terminus\Commands\Domain;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class AddCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/environments/{env}/domains.
 *
 * @package Pantheon\Terminus\Commands\Domain
 */
class AddCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Associates a domain with the environment.
     *
     * @interact
     *
     * @command domain:add
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param string $domain Domain e.g. `example.com`
     *
     * @usage <site>.<env> <domain_name> Associates <domain_name> with <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function add($site_env, $domain)
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        try {
            // Body only: the spec also lists `domain` as a query parameter, but body verbs take the body.
            $this->publicApi->post(
                Client::path('/sites/%s/environments/%s/domains', $siteEnv->siteId, $siteEnv->envName),
                [
                    'siteId' => $siteEnv->siteId,
                    'environment' => $siteEnv->envName,
                    'domain' => $domain,
                ]
            );
        } catch (PublicApiException $e) {
            throw new TerminusException(
                'Error trying to add {domain} to {site}.{env}: {error}',
                [
                    'domain' => $domain,
                    'site' => $siteEnv->siteName,
                    'env' => $siteEnv->envName,
                    'error' => $e->getMessage(),
                ],
                $e->getCode()
            );
        }

        $this->log()->notice(
            'Added {domain} to {site}.{env}',
            ['domain' => $domain, 'site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
        );
    }
}
