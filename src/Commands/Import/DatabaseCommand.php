<?php

namespace Pantheon\Terminus\Commands\Import;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnv;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class DatabaseCommand.
 *
 * Uses the Public API v1: GET /sites/{siteId} (frozen check), then
 * POST /sites/{siteId}/environments/{env}/imports/by-url with type DATABASE.
 *
 * @package Pantheon\Terminus\Commands\Import
 */
class DatabaseCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiImportTrait;

    /**
     * Imports a database archive to the environment.
     * This command drops the existing database and imports the target into a new database.
     * Use with caution to avoid accidental database deletion.
     *
     * @interact
     *
     * @command import:database
     * @aliases import:db
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param string $url Publicly accessible URL of the database archive
     * @usage <site>.<env> <archive_url> Imports the database archive at <archive_url> to <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function import($site_env, $url)
    {
        $siteEnv = $this->resolveUnfrozenSiteEnv($site_env);

        if (
            !$this->confirm(
                'Are you sure you overwrite the database for {env} on {site}?',
                ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
            )
        ) {
            return;
        }

        $this->importFromUrl($siteEnv, 'DATABASE', $url);
        $this->log()->notice(
            'Imported database to {site}.{env}.',
            ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
        );
    }

    /**
     * Resolves `site.env`, refusing a frozen site before looking up the environment, in the order
     * SiteAwareTrait::requireSiteIsNotFrozen() and getEnv() ran in 4.x.
     *
     * @throws TerminusException
     */
    private function resolveUnfrozenSiteEnv(string $site_env): SiteEnv
    {
        [$site, $envName] = SiteEnvResolver::parse($site_env);
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId($site);
        $siteData = $resolver->getSite($siteId);
        if (!empty($siteData['isFrozen'])) {
            throw new TerminusException(
                'This site is frozen. Its test and live environments and many commands will be '
                . 'unavailable while it remains frozen.'
            );
        }
        $siteName = SiteEnvResolver::isUuid($site) ? (string) ($siteData['machineName'] ?? $site) : $site;
        return new SiteEnv($siteId, $siteName, $envName, $resolver->getEnvironment($siteId, $envName));
    }
}
