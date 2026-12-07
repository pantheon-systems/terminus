<?php

namespace Pantheon\Terminus\Commands\Workflow;

use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Shared by the workflow commands that use the Public API v1: site lookup, and turning a v1
 * WorkflowStatus into the row 4.x printed (Workflow::serialize()).
 *
 * Requires the using class to have a `$publicApi` Client property.
 */
trait PublicApiWorkflowTrait
{
    /**
     * Resolves a site name or UUID to [site ID, site name].
     *
     * @return string[]
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    protected function resolveWorkflowSite(string $site): array
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId($site);
        $siteName = SiteEnvResolver::isUuid($site)
            ? (string) ($resolver->getSite($siteId)['machineName'] ?? $site)
            : $site;
        return [$siteId, $siteName];
    }

    /**
     * Builds the 4.x workflow row from a v1 WorkflowStatus.
     *
     * - status: 4.x lowercase words (running, succeeded, failed, stalled) rather than v1's
     *   phase/result enums.
     * - started_at: v1 has no start time, so this is the creation time.
     * - started_at, finished_at: unix timestamps as in 4.x (v1 sends ISO 8601).
     * - time: finishedAt - createdAt, or now - createdAt while running (4.x used total_time).
     */
    protected static function workflowRow(array $status, ?int $now = null): array
    {
        $now = $now ?? time();
        $createdAt = self::toTimestamp($status['createdAt'] ?? null);
        $finishedAt = self::toTimestamp($status['finishedAt'] ?? null);
        $result = $status['result'] ?? null;
        $finished = ($status['phase'] ?? null) === 'FINISHED'
            || in_array($result, ['SUCCEEDED', 'FAILED', 'ABORTED', 'UNAUTHORIZED'], true);

        if (!$finished) {
            $state = $createdAt !== null && ($now - $createdAt) > 24 * 3600 ? 'stalled' : 'running';
        } else {
            $state = $result === 'SUCCEEDED' ? 'succeeded' : 'failed';
        }

        $elapsed = ($finished && $finishedAt !== null ? $finishedAt : $now) - ($createdAt ?? $now);
        $userEmail = $status['userEmail'] ?? null;

        return [
            'id' => (string) ($status['id'] ?? ''),
            'env' => $status['environment'] ?? null,
            'workflow' => $status['description'] ?? null,
            'user' => is_string($userEmail) && $userEmail !== '' ? $userEmail : 'Pantheon',
            'status' => $state,
            'time' => sprintf('%ds', $elapsed),
            'finished_at' => $finishedAt,
            'started_at' => $createdAt,
        ];
    }

    /**
     * Converts a v1 Time value (ISO 8601) to a unix timestamp.
     *
     * @param mixed $time
     */
    protected static function toTimestamp($time): ?int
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
