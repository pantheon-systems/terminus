<?php

namespace Pantheon\Terminus\Commands\Secret\Site;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class DeleteCommand.
 *
 * Delete secret by name.
 *
 * Uses the Public API v1: DELETE /sites/{siteId}/secrets/{name}, or
 * DELETE /secrets/{name}/overrides/{env}?siteId={siteId} for an environment override.
 *
 * @package Pantheon\Terminus\Commands\Secret\Site
 */
class DeleteCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Delete given secret for a specific site.
     *
     * @command secret:site:delete
     * @aliases secret-delete, secret:delete
     *
     * @option boolean $debug Accepted for compatibility; use -vvv to see the API requests
     *
     * @param string $siteenv <site_name>, site UUID, or <site.env> for environment-specific secrets
     * @param string $name The secret name
     * @param array $options
     *
     * @usage <site[.env]> <name> Delete given secret.
     * @usage <site[.env]> <name> --debug Delete given secret (debug mode).
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function deleteSecret($siteenv, string $name, array $options = ['debug' => false])
    {
        if (strpos($siteenv, '.') !== false) {
            list($site_id, $env_name) = explode('.', $siteenv);
        } else {
            $site_id = $siteenv;
            $env_name = null;
        }

        $siteId = (new SiteEnvResolver($this->publicApi))->resolveSiteId($site_id);
        try {
            if ($env_name) {
                $this->publicApi->delete(
                    Client::path('/secrets/%s/overrides/%s', $name, $env_name),
                    ['siteId' => $siteId]
                );
            } else {
                $this->publicApi->delete(Client::path('/sites/%s/secrets/%s', $siteId, $name));
            }
        } catch (PublicApiException $e) {
            $this->log()->error('An error happened when trying to delete the secret.');
            throw $e;
        }
        $success_message = 'Secret successfully deleted.';
        if ($env_name) {
            $success_message = 'Secret environment override deleted if it existed.';
        }
        $this->log()->notice($success_message);
    }
}
