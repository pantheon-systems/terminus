<?php

namespace Pantheon\Terminus\Commands\Backup;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnv;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class RestoreCommand
 *
 * Uses the Public API v1: GET /sites/{siteId}/environments/{env}/backups, then
 * POST /sites/{siteId}/backups/restore once per element.
 *
 * @package Pantheon\Terminus\Commands\Backup
 */
class RestoreCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiBackupsTrait;

    /**
     * v1 RestoreBackupType for each backup element.
     */
    private const RESTORE_TYPES = [
        'code' => 'RESTORE_CODE_BACKUP',
        'files' => 'RESTORE_FILES_BACKUP',
        'database' => 'RESTORE_DATABASE_BACKUP',
    ];

    /**
     * Restores a specific backup or the latest backup.
     *
     * @interact
     *
     * @command backup:restore
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @option string $file [filename.tgz] Name of backup file on the platform
     * @option string $element [all|code|files|database|db] Backup element
     * @throws TerminusException
     *
     * @usage <site>.<env> Restores the most recent backup of any type to <site>'s <env> environment.
     * @usage <site>.<env> --file=<backup> Restores backup with the <backup> file name to <site>'s <env> environment. Use terminus backup:list to identify available backups.
     * @usage <site>.<env> --element=<element> Restores the most recent <element> backup to <site>'s <env> environment.
     */
    public function restoreBackup($site_env, array $options = ['file' => null, 'element' => 'all',])
    {
        $element = $options['element'] ?? 'all';
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        // Same check as SingleBackupCommand::validateElement() with "all" allowed.
        $supported = ['code', 'files', 'database', 'db', 'all'];
        if (!in_array($element, $supported)) {
            throw new TerminusException(
                sprintf('Element should be one of the following items: %s', implode(', ', $supported))
            );
        }

        if (!empty($options['file']) && $element !== 'all') {
            throw new TerminusException('You cannot specify a file and an element at the same time.');
        }

        $elements = $element === 'all' ? ['code', 'files', 'database'] : [self::backupElement($element)];
        $backups = $this->findBackups($this->getBackupRows($siteEnv->siteId, $siteEnv->envName), $elements, $options);

        if (!$backups) {
            throw new TerminusNotFoundException(
                'No backups available. Create one with `terminus backup:create {site}.{env}`',
                ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
            );
        }

        if (
            !$this->confirm(
                'Are you sure you want to restore to {env} on {site}?',
                ['site' => $siteEnv->siteName, 'env' => $siteEnv->envName]
            )
        ) {
            return;
        }

        $this->restoreBackups($siteEnv, $backups);
    }

    /**
     * Picks the backup to restore for each element, as 4.x did: the --file match if given, else the
     * newest finished backup of that element. Elements with no backup are skipped.
     *
     * @param array[] $rows All backup rows (see PublicApiBackupsTrait::getBackupRows()).
     * @param string[] $elements code, files and/or database.
     * @param array $options Command options (file).
     *
     * @return array<string, array> Backup rows keyed by element.
     */
    private function findBackups(array $rows, array $elements, array $options): array
    {
        $file = $options['file'] ?? null;
        $backups = [];
        foreach ($elements as $element) {
            if (!empty($file)) {
                // Backups::getBackupByFileName() matched the catalog key or the file name.
                $matches = array_filter($rows, fn (array $row) => $row['id'] === $file || $row['file'] === $file);
            } else {
                $matches = self::filterBackupsByElement(self::filterFinishedBackups($rows), $element);
            }
            $backup = reset($matches);
            if ($backup !== false && $backup['type'] === $element) {
                $backups[$element] = $backup;
            }
        }
        return $backups;
    }

    /**
     * Restores each backup in turn and waits for its workflow.
     *
     * @param SiteEnv $siteEnv
     * @param array<string, array> $backups Backup rows keyed by element.
     *
     * @throws TerminusException
     */
    private function restoreBackups(SiteEnv $siteEnv, array $backups): void
    {
        $waiter = $this->getWorkflowWaiter();
        foreach ($backups as $type => $backup) {
            $payload = $this->publicApi->post(
                Client::path('/sites/%s/backups/restore', $siteEnv->siteId),
                [
                    'siteId' => $siteEnv->siteId,
                    'environment' => $siteEnv->envName,
                    'type' => self::RESTORE_TYPES[$type],
                    // The same storage key 4.x sent: {site}/{env}/{folder}/{file name}.
                    'key' => sprintf(
                        '%s/%s/%s/%s',
                        $siteEnv->siteId,
                        $siteEnv->envName,
                        $backup['folder'],
                        $backup['file']
                    ),
                ]
            );
            try {
                $waiter->wait($siteEnv->siteId, (array) $payload);
            } catch (TerminusException $e) {
                if (strpos($e->getMessage(), 'Successfully queued restore_site') !== false) {
                    throw new TerminusException('There was an error while restoring your backup.');
                }
                throw $e;
            }
            $this->log()->notice(
                'Restored the {type} backup to {env}.',
                ['env' => $siteEnv->envName, 'type' => $type]
            );
        }
    }
}
