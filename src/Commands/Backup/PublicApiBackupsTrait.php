<?php

namespace Pantheon\Terminus\Commands\Backup;

use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Reads an environment's backup catalog from the Public API v1 and shapes it the way the 4.x
 * Backups collection and Backup model did.
 *
 * v1 GET /sites/{siteId}/environments/{env}/backups returns one Backup per backup set, with a
 * code/database/files BackupDownload each. 4.x worked on the flat catalog (one entry per element,
 * keyed "{folder}_{element}", where folder is "{timestamp}_{backup|automated}"), so this flattens
 * the sets back into one row per element.
 *
 * For commands that extend TerminusCommand and implement PublicApiAwareInterface
 * (backup:list, backup:restore).
 *
 * @package Pantheon\Terminus\Commands\Backup
 */
trait PublicApiBackupsTrait
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Returns the environment's backups, one row per element, newest first.
     *
     * Each row has: id ("{folder}_{element}", the 4.x catalog key), file, size (bytes), timestamp,
     * ttl (seconds), folder and type (code, database or files). The order is the 4.x catalog
     * order: catalog key, descending.
     *
     * @return array[]
     * @throws \Pantheon\Terminus\PublicApi\PublicApiException
     */
    protected function getBackupRows(string $siteId, string $envName): array
    {
        $sets = $this->publicApi->get(Client::path('/sites/%s/environments/%s/backups', $siteId, $envName));
        $rows = [];
        foreach (is_array($sets) ? $sets : [] as $set) {
            foreach (['code', 'database', 'files'] as $type) {
                $download = $set[$type] ?? null;
                if (!is_array($download) || empty($download['name'])) {
                    continue;
                }
                $folder = (string) ($download['folder'] ?? '');
                $rows[] = [
                    'id' => $folder . '_' . $type,
                    'file' => (string) $download['name'],
                    'size' => (int) ($download['size'] ?? 0),
                    'timestamp' => isset($download['timestamp']) ? (int) $download['timestamp'] : null,
                    'ttl' => (int) ($download['ttl'] ?? 0),
                    'folder' => $folder,
                    'type' => $type,
                ];
            }
        }
        usort($rows, fn (array $a, array $b) => strcmp($b['id'], $a['id']));
        return $rows;
    }

    /**
     * Keeps only finished backups, as Backup::backupIsFinished() did: a non-zero size and a time.
     *
     * @param array[] $rows
     * @return array[]
     */
    protected static function filterFinishedBackups(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            fn (array $row) => $row['size'] != 0 && $row['timestamp'] !== null
        ));
    }

    /**
     * Keeps only backups of one element (code, database or files).
     *
     * @param array[] $rows
     * @return array[]
     */
    protected static function filterBackupsByElement(array $rows, string $element): array
    {
        return array_values(array_filter($rows, fn (array $row) => $row['type'] === $element));
    }

    /**
     * Returns the API element name for an --element value, as BackupCommand::getElement() does:
     * "db" becomes "database", and "all" means no filter (null).
     */
    protected static function backupElement(?string $element): ?string
    {
        if ($element === 'db') {
            return 'database';
        }
        if ($element === 'all') {
            return null;
        }
        return $element;
    }

    /**
     * Formats a row like Backup::serialize(): file, size, date, expiry, initiator, url and type.
     */
    protected static function serializeBackupRow(array $row): array
    {
        $date = $row['timestamp'] ?? 'Pending';
        return [
            'file' => $row['file'],
            'size' => self::backupSizeInMb($row['size']),
            'date' => $date,
            'expiry' => is_numeric($date) ? $date + $row['ttl'] : null,
            'initiator' => self::backupInitiator($row['folder']),
            'url' => null,
            'type' => $row['type'],
        ];
    }

    /**
     * Same as Backup::getSizeInMb(): "12.3MB", "0.1MB" for anything smaller, or "0".
     */
    protected static function backupSizeInMb(int $bytes): string
    {
        $size = $bytes / 1048576;
        if ($size > 0.1) {
            return sprintf('%.1fMB', $size);
        }
        return $size > 0 ? '0.1MB' : '0';
    }

    /**
     * Same as Backup::getInitiator(): "automated" if the folder ends in "_automated", else "manual".
     */
    protected static function backupInitiator(string $folder): string
    {
        preg_match('/.*_(.*)/', $folder, $match);
        return (isset($match[1]) && $match[1] === 'automated') ? 'automated' : 'manual';
    }

    protected function getWorkflowWaiter(): WorkflowWaiter
    {
        return new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
    }
}
