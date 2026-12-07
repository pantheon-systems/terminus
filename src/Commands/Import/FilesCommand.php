<?php

namespace Pantheon\Terminus\Commands\Import;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class FilesCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/environments/{env}/imports/by-url with type FILES.
 *
 * @package Pantheon\Terminus\Commands\Import
 */
class FilesCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiImportTrait;

    /**
     * Imports a file archive to the environment.
     *
     * @interact
     *
     * @command import:files
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param string $url Publicly accessible URL of the file archive
     * @usage <site>.<env> <archive_url> Imports the files in the archive at <archive_url> to <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function import($site_env, $url)
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        if (
            !$this->confirm(
                'Are you sure you overwrite the files for {env} on {site}?',
                ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
            )
        ) {
            return;
        }

        $this->importFromUrl($siteEnv, 'FILES', $url);
        $this->log()->notice(
            'Imported files to {site}.{env}.',
            ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
        );
    }
}
