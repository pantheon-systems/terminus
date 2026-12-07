<?php

namespace Pantheon\Terminus\Commands\Env;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class DiffStatCommand.
 *
 * Uses the Public API v1: the environment's diffstat (Environment.diffstat) from
 * GET /sites/{siteId}/environments.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
class DiffStatCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiEnvTrait;

    /**
     * v1 FileStatus → the git --name-status letter 4.x printed.
     */
    private const STATUS_LETTERS = [
        'ADDED' => 'A',
        'MODIFIED' => 'M',
        'DELETED' => 'D',
        'RENAMED' => 'R',
        'UNCHANGED' => 'U',
    ];

    /**
     * Displays the diff of uncommitted code changes on a development environment.
     *
     * @interact
     *
     * @command env:diffstat
     *
     * @param string $site_env Site & development environment in the format `site-name.env`
     *
     * @return \Consolidation\OutputFormatters\StructuredData\RowsOfFields
     *
     * @field-labels
     *     file: File
     *     status: Status
     *     deletions: Deletions
     *     additions: Additions
     * @usage <site>.<env> Displays a diff of uncommitted code changes on <site>'s <env> environment.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function diffstat($site_env)
    {
        [$siteEnv, $site] = $this->resolveUnfrozenSiteEnv($site_env);
        // 4.x read GET .../on-server-development/diffstat, which fails for eVCS sites.
        self::requireNotEvcsForDiffstat($site);

        $diff = (array) ($siteEnv->environment['diffstat'] ?? []);
        $data = [];
        if (empty($diff)) {
            $this->log()->notice('No changes on server.');
        } else {
            foreach ($diff as $file) {
                $data[] = self::row((array) $file);
            }
        }
        return new RowsOfFields($data);
    }

    /**
     * Maps a v1 SftpFile to the 4.x row: the git status letter, and counts as strings ("-" when git reports
     * none, e.g. for binary files).
     *
     * @param array $file
     *
     * @return array
     */
    private static function row(array $file): array
    {
        $status = strtoupper((string) ($file['status'] ?? ''));
        return [
            'file' => $file['path'] ?? null,
            'status' => self::STATUS_LETTERS[$status] ?? $status,
            'deletions' => isset($file['deletions']) ? (string) $file['deletions'] : '-',
            'additions' => isset($file['additions']) ? (string) $file['additions'] : '-',
        ];
    }
}
