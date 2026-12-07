<?php

namespace Pantheon\Terminus\Commands\Multidev;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\StructuredListTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class ListCommand.
 *
 * Uses the Public API v1: GET /sites/{siteId}/environments, keeping the multidevs.
 *
 * @package Pantheon\Terminus\Commands\Multidev
 */
class ListCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use StructuredListTrait;

    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Lists a site Multidev environments.
     *
     * @filter-output
     * @interact
     *
     * @command multidev:list
     * @aliases multidevs
     *
     * @field-labels
     *     id: Name
     *     created: Created
     *     domain: Domain
     *     onserverdev: OnServer Dev?
     *     locked: Locked?
     *     initialized: Initialized?
     * @return RowsOfFields
     *
     * @param string $site_name Site name
     *
     * @usage <site> Lists <site>'s Multidev environments.
     */
    public function listMultidevs($site_name)
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId($site_name);
        $siteName = SiteEnvResolver::isUuid($site_name)
            ? (string) ($resolver->getSite($siteId)['machineName'] ?? $site_name)
            : $site_name;

        $rows = [];
        foreach ($resolver->getEnvironments($siteId) as $id => $environment) {
            $id = (string) $id;
            if (in_array($id, ['dev', 'test', 'live'], true)) {
                continue;
            }
            // Output contract (same field names and values as 4.x).
            // Keyed by environment ID, as 4.x's collection serialize() was (JSON prints an object).
            $rows[$id] = [
                'id' => $id,
                // 4.x printed the unix timestamp; v1 sends ISO 8601, so convert it back.
                'created' => self::toTimestamp($environment['createdAt'] ?? null),
                'domain' => sprintf('%s-%s.%s', $id, $siteName, $environment['dnsZone'] ?? ''),
                // 4.x printed the raw on_server_development attribute, which is null (absent) unless set.
                'onserverdev' => ($environment['developmentMode'] ?? null) === 'SFTP' ? true : null,
                'locked' => (bool) ($environment['isLocked'] ?? false),
                // 4.x always reported multidevs as initialized (only test and live can be uninitialized).
                'initialized' => true,
            ];
        }

        if (count($rows) === 0) {
            $this->log()->warning('You have no multidev environments.');
        }

        $table = new RowsOfFields($rows);
        $table = $this->addBooleanRenderer($table);
        return $this->addDatetimeRenderer($table, ['created']);
    }

    /**
     * Converts a v1 Time value (ISO 8601) to the unix timestamp 4.x printed.
     *
     * @param mixed $time
     */
    private static function toTimestamp($time): ?int
    {
        if (is_int($time) || (is_string($time) && is_numeric($time))) {
            return (int) $time;
        }
        if (!is_string($time) || $time === '') {
            return null;
        }
        $timestamp = strtotime($time);
        return $timestamp === false ? null : $timestamp;
    }
}
