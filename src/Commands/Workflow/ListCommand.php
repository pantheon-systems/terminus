<?php

namespace Pantheon\Terminus\Commands\Workflow;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\StructuredListTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\Pager;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class ListCommand
 *
 * Uses the Public API v1: GET /sites/{siteId}/workflows.
 *
 * @package Pantheon\Terminus\Commands\Workflow
 */
class ListCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiWorkflowTrait;
    use StructuredListTrait;

    /**
     * The 4.x list showed the most recent 100 workflows unless --all was given.
     */
    public const DEFAULT_LIMIT = 100;

    /**
     * v1 returns at most 200 workflows per request, however `first`/`after` are set, so --all
     * walks back through history with the `start` workflow ID (inclusive) instead.
     */
    public const ALL_BATCH_SIZE = 200;

    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Displays the list of the workflows for a site.
     *
     * @interact
     *
     * @command workflow:list
     * @aliases workflows
     *
     * @option bool $all Return all of the available workflows, not just the most recent 100
     *
     * @field-labels
     *     id: Workflow ID
     *     env: Environment
     *     workflow: Workflow
     *     user: User
     *     status: Status
     *     started_at: Started At
     *     finished_at: Finished At
     *     time: Time Elapsed
     * @return RowsOfFields
     *
     * @param string $site_id Site name
     *
     * @usage <site> Displays the list of the workflows for <site>.
     */
    public function wfList($site_id, $options = [
        'all' => false,
    ])
    {
        [$siteId, $siteName] = $this->resolveWorkflowSite($site_id);
        $path = Client::path('/sites/%s/workflows', $siteId);

        $statuses = !empty($options['all'])
            ? $this->fetchAll($path)
            : Pager::nodes((array) $this->publicApi->get($path, ['first' => self::DEFAULT_LIMIT]));

        $now = time();
        // Keyed by workflow ID, as 4.x's collection serialize() was (JSON prints an object).
        $rows = [];
        foreach ($statuses as $status) {
            $row = self::workflowRow($status, $now);
            $rows[$row['id']] = $row;
        }
        if (count($rows) === 0) {
            $this->log()->warning('No workflows have been run on {site}.', ['site' => $siteName]);
        }

        $table = new RowsOfFields($rows);
        $table = $this->addBooleanRenderer($table);
        return $this->addDatetimeRenderer($table, ['started_at', 'finished_at']);
    }

    /**
     * Every workflow, newest first: repeats the list from the oldest workflow seen so far until
     * a batch brings nothing new.
     *
     * @return array[]
     * @throws \Pantheon\Terminus\PublicApi\PublicApiException
     */
    private function fetchAll(string $path): array
    {
        $statuses = [];
        $start = null;
        for ($page = 0; $page < Pager::MAX_PAGES; $page++) {
            $query = ['first' => self::ALL_BATCH_SIZE];
            if ($start !== null) {
                $query['start'] = $start;
            }
            $added = 0;
            foreach (Pager::nodes((array) $this->publicApi->get($path, $query)) as $status) {
                $id = (string) ($status['id'] ?? '');
                if ($id === '' || isset($statuses[$id])) {
                    continue;
                }
                $statuses[$id] = $status;
                $start = $id;
                $added++;
            }
            if ($added === 0) {
                break;
            }
        }
        return array_values($statuses);
    }
}
