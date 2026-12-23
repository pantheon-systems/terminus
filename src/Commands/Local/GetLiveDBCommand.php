<?php

namespace Pantheon\Terminus\Commands\Local;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Commands\ValidatesKeepForTrait;
use Pantheon\Terminus\Commands\WorkflowProcessingTrait;
use Pantheon\Terminus\Exceptions\TerminusProcessException;
use Pantheon\Terminus\Friends\LocalCopiesTrait;
use Pantheon\Terminus\Models\Site;
use Pantheon\Terminus\Request\RequestAwareInterface;
use Pantheon\Terminus\Request\RequestAwareTrait;
use Pantheon\Terminus\Site\SiteAwareInterface;
use Pantheon\Terminus\Site\SiteAwareTrait;

/**
 * Class GetLiveDBCommand.
 *
 * @package Pantheon\Terminus\Commands\Local
 */
class GetLiveDBCommand extends TerminusCommand implements
    SiteAwareInterface,
    RequestAwareInterface
{
    use SiteAwareTrait;
    use ValidatesKeepForTrait;
    use WorkflowProcessingTrait;
    use RequestAwareTrait;
    use LocalCopiesTrait;

    /**
     * Create new backup of your live site db and download to $HOME/pantheon-local-copies/db
     *
     * @authorize
     * @interact
     *
     * @command local:getLiveDB
     * @aliases ldb
     *
     * @param string|Site $site Site
     * @option bool $overwrite Overwrite existing file
     * @option integer $keep-for Retention period, in days, to retain the backup. It defaults to 30 days and can be at most 180 days.
     *
     * @usage <site> Create new backup of your live site and download to $HOME/pantheon-local-copies/db
     * @usage <site> --overwrite Same + overwrite existing file
     * @usage <site> --keep-for=<days> Same + retain the backup for <days> days
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function downloadLiveDbBackup($site, $options = ['overwrite' => false, 'keep-for' => null])
    {
        $keepFor = $this->validateKeepFor($options['keep-for'] ?? null);
        if (!$site instanceof Site) {
            $site = $this->getSiteById($site);
        }

        /** @var \Pantheon\Terminus\Models\Environment $liveEnv */
        $liveEnv = $site
            ->getEnvironments()
            ->get('live');

        $backups = $liveEnv->getBackups();
        $this->logger->notice(
            '===> Creating database backup for {site}',
            ['site' => $liveEnv->getName()]
        );
        $backupWorkflow = $backups->create(['element' => 'database', 'keep-for' => $keepFor]);
        $this->processWorkflow($backupWorkflow);
        if (!$backupWorkflow->isSuccessful()) {
            throw new TerminusProcessException('Backup workflow failed.');
        }
        $backups->fetch();
        $dbBackups = $backups->getBackupsByElement('database');
        $latestBackup = reset($dbBackups);
        $this->logger->notice(
            '===> Downloading db backup file of {site} into {dir}.',
            ['site' => $liveEnv->getName(), 'dir' => $this->getLocalCopiesDbDir()]
        );

        $dbBackupPath = sprintf(
            '%s%s%s-db.tgz',
            $this->getLocalCopiesDbDir(),
            DIRECTORY_SEPARATOR,
            $site->getName()
        );
        $this->request()->download(
            $latestBackup->getArchiveURL(),
            $dbBackupPath,
            $options['overwrite']
        );
        $this->logger->notice('Database backup downloaded into: {path}', ['path' => $dbBackupPath]);

        return $dbBackupPath;
    }
}
