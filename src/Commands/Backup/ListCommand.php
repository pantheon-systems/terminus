<?php

namespace Pantheon\Terminus\Commands\Backup;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\StructuredListTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class ListCommand.
 *
 * Uses the Public API v1: GET /sites/{siteId}/environments/{env}/backups.
 *
 * @package Pantheon\Terminus\Commands\Backup
 */
class ListCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiBackupsTrait;
    use StructuredListTrait;

    /**
     * Lists backups for a specific site and environment.
     *
     * @filter-output
     * @interact
     *
     * @command backup:list
     * @aliases backups
     *
     * @field-labels
     *     file: Filename
     *     size: Size
     *     date: Date
     *     expiry: Expiry
     *     initiator: Initiator
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param array $options
     * @return RowsOfFields
     *
     * @option string $element [all|code|files|database|db] Backup element filter
     *
     * @usage <site>.<env> Lists all backups made of <site>'s <env> environment.
     * @usage <site>.<env> --element=<element> Lists all <element> backups made of <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function listBackups($site_env, array $options = ['element' => 'all',])
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        $rows = self::filterFinishedBackups($this->getBackupRows($siteEnv->siteId, $siteEnv->envName));
        $element = self::backupElement($options['element'] ?? 'all');
        if ($element !== null) {
            $rows = self::filterBackupsByElement($rows, $element);
        }

        // Same shape and rendering as StructuredListTrait::getRowsOfFields() gave the Backups
        // collection: rows keyed by the 4.x catalog key, e.g. "1659226642_backup_files".
        $data = [];
        foreach ($rows as $row) {
            $data[$row['id']] = self::serializeBackupRow($row);
        }
        if (count($data) === 0) {
            $this->log()->warning('You have no backups.');
        }
        $table = new RowsOfFields($data);
        $table = $this->addBooleanRenderer($table);
        return $this->addDatetimeRenderer($table, ['date', 'expiry']);
    }
}
