<?php

namespace Pantheon\Terminus\Commands\Local;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Commands\ValidatesKeepForTrait;
use Pantheon\Terminus\Commands\WorkflowProcessingTrait;
use Pantheon\Terminus\Exceptions\TerminusProcessException;
use Pantheon\Terminus\Friends\LocalCopiesTrait;
use Pantheon\Terminus\Helpers\Traits\CommandExecutorTrait;
use Pantheon\Terminus\Models\Site;
use Pantheon\Terminus\Request\RequestAwareInterface;
use Pantheon\Terminus\Request\RequestAwareTrait;
use Pantheon\Terminus\Site\SiteAwareInterface;
use Pantheon\Terminus\Site\SiteAwareTrait;

/**
 * Class GetLiveFilesCommand.
 *
 * @package Pantheon\Terminus\Commands\Local
 */
class GetLiveFilesCommand extends TerminusCommand implements
    SiteAwareInterface,
    RequestAwareInterface
{
    use SiteAwareTrait;
    use CommandExecutorTrait;
    use ValidatesKeepForTrait;
    use WorkflowProcessingTrait;
    use RequestAwareTrait;
    use LocalCopiesTrait;

    /**
     * Create new backup of your live site FILES folder and download to $HOME/pantheon-local-copies/files
     *
     * @authorize
     * @interact
     *
     * @command local:getLiveFiles
     * @aliases lf
     *
     * @param string|Site $site
     * @option bool $overwrite Overwrite existing file
     * @option integer $keep-for Retention period, in days, to retain the backup. It defaults to 30 days and can be at most 180 days.
     *
     * @usage <site> Create new backup of your live site and download to $HOME/pantheon-local-copies/files
     * @usage <site> --overwrite Same + overwrite existing file
     * @usage <site> --keep-for=<days> Same + retain the backup for <days> days
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function downloadLiveFilesBackup($site, $options = ['overwrite' => false, 'keep-for' => null])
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
            '===> Creating files backup for {site}',
            ['site' => $liveEnv->getName()]
        );
        $this->logger->notice('Depending on how large your "files" directory is, this could take a while.');
        $backupWorkflow = $backups->create(['element' => 'files', 'keep-for' => $keepFor]);
        $this->processWorkflow($backupWorkflow);
        if (!$backupWorkflow->isSuccessful()) {
            throw new TerminusProcessException('Backup workflow failed.');
        }
        $backups->fetch();
        $filesBackups = $backups->getBackupsByElement('files');
        $lastBackup = reset($filesBackups);
        $this->logger->notice(
            '===> Downloading files backup of {site} into {dir}.',
            ['site' => $liveEnv->getName(), 'dir' => $this->getLocalCopiesFilesDir()]
        );

        $filesBackupPath = sprintf(
            '%s%s%s-files.tgz',
            $this->getLocalCopiesFilesDir(),
            DIRECTORY_SEPARATOR,
            $site->getName()
        );
        $this->request()->download(
            $lastBackup->getArchiveURL(),
            $filesBackupPath,
            $options['overwrite']
        );
        $this->logger->notice('Files backup downloaded into: {path}', ['path' => $filesBackupPath]);

        return $filesBackupPath;
    }
}
