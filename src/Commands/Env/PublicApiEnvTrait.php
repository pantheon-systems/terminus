<?php

namespace Pantheon\Terminus\Commands\Env;

use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\Exceptions\TerminusUnsupportedSiteException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\SiteEnv;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Shared Public API v1 steps for the env:* commands: the v1 counterparts of
 * SiteAwareTrait::requireSiteIsNotFrozen() + getEnv(), WorkflowProcessingTrait::processWorkflow() +
 * Workflow::getMessage(), and the Environment model helpers the 4.x commands used
 * (domain(), isInitialized(), countDeployableCommits()).
 *
 * For commands that extend TerminusCommand and implement PublicApiAwareInterface.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
trait PublicApiEnvTrait
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Resolves `site.env`, failing first if the site is frozen, as requireSiteIsNotFrozen() then getEnv() did.
     *
     * Calls GET /sites/by-name/{name} (skipped for a UUID), GET /sites/{siteId} and
     * GET /sites/{siteId}/environments.
     *
     * @param string $site_env
     *
     * @return array{0: SiteEnv, 1: array, 2: array<string, array>} The resolved site.env, the v1 Site, and
     *   every environment of the site keyed by ID.
     * @throws TerminusException When the site is frozen or cannot be found.
     * @throws TerminusNotFoundException When the environment does not exist.
     */
    protected function resolveUnfrozenSiteEnv(string $site_env): array
    {
        [$site_name, $env_name] = SiteEnvResolver::parse($site_env);
        $resolver = new SiteEnvResolver($this->publicApi);
        $site_id = $resolver->resolveSiteId($site_name);
        $site = $resolver->getSite($site_id);
        if (!empty($site['isFrozen'])) {
            throw new TerminusException(
                'This site is frozen. Its test and live environments and many commands will be '
                . 'unavailable while it remains frozen.'
            );
        }
        $environments = $resolver->getEnvironments($site_id);
        $siteEnv = new SiteEnv(
            $site_id,
            (string) ($site['machineName'] ?? $site_name),
            $env_name,
            self::findEnvironment($environments, $env_name)
        );
        return [$siteEnv, $site, $environments];
    }

    /**
     * Picks an environment from the list, with the 4.x Environments collection's error.
     *
     * @param array<string, array> $environments
     * @param string $env_name
     *
     * @return array The v1 Environment.
     * @throws TerminusNotFoundException
     */
    protected static function findEnvironment(array $environments, string $env_name): array
    {
        if (!isset($environments[$env_name])) {
            throw new TerminusNotFoundException(
                'Could not find an environment identified by {id}.',
                ['id' => $env_name]
            );
        }
        return $environments[$env_name];
    }

    /**
     * Waits for the workflow a v1 mutation started, like processWorkflow() (without its progress bar).
     *
     * @param string $site_id
     * @param mixed $payload The WorkflowPayload the mutation returned.
     *
     * @return array The finished (flat) WorkflowStatus.
     * @throws TerminusException When the workflow fails.
     */
    protected function waitForPublicApiWorkflow(string $site_id, $payload): array
    {
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        return $waiter->wait($site_id, (array) $payload);
    }

    /**
     * Logs a succeeded workflow's message, as `$this->log()->notice($workflow->getMessage())` did in 4.x.
     *
     * @param array $status The finished WorkflowStatus.
     */
    protected function logWorkflowMessage(array $status): void
    {
        $message = $status['activeDescription'] ?? null;
        if (is_string($message) && $message !== '') {
            $this->log()->notice('{message}', ['message' => $message]);
        }
    }

    /**
     * The environment's platform domain, as Environment::domain() built it: {env}-{site}.{dns_zone}.
     *
     * @param string $site_name The site's machine name.
     * @param array $environment The v1 Environment.
     *
     * @return string
     */
    protected static function environmentDomain(string $site_name, array $environment): string
    {
        return sprintf('%s-%s.%s', $environment['id'] ?? '', $site_name, $environment['dnsZone'] ?? '');
    }

    /**
     * Environment::isInitialized(): only test and live can be uninitialized, and 4.x assumed an environment was
     * initialized when it couldn't tell.
     *
     * @param array $environment The v1 Environment.
     *
     * @return bool
     */
    protected static function isInitialized(array $environment): bool
    {
        if (!in_array($environment['id'] ?? '', ['test', 'live'], true)) {
            return true;
        }
        return ($environment['isInitialized'] ?? null) !== false;
    }

    /**
     * Whether the site is on an external VCS (eVCS). v1 has this only on the site's upstream
     * (Upstream.isEvcs, which is "upstream type is ICR", the same test the platform uses).
     *
     * @param array $site The v1 Site.
     *
     * @return bool
     */
    protected static function isEvcsSite(array $site): bool
    {
        return !empty($site['upstream']['isEvcs']);
    }

    /**
     * The legacy on-server-development/diffstat route answers 409 for eVCS sites, which 4.x reported as this
     * error. v1 has no such route (the diffstat is a field of the environment), so the check is made here.
     *
     * @param array $site The v1 Site.
     *
     * @throws TerminusUnsupportedSiteException
     */
    protected static function requireNotEvcsForDiffstat(array $site): void
    {
        if (self::isEvcsSite($site)) {
            throw new TerminusUnsupportedSiteException(
                'This action only works for sites on Pantheon Git repositories, not those on external version '
                . 'control systems.'
            );
        }
    }

    /**
     * The site's framework (DRUPAL, WORDPRESS, ...). v1 has it only on the site's upstream.
     *
     * @param array $site The v1 Site.
     *
     * @return string
     */
    protected static function siteFramework(array $site): string
    {
        return strtoupper((string) ($site['upstream']['framework'] ?? ''));
    }
}
