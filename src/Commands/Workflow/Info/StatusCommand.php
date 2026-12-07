<?php

namespace Pantheon\Terminus\Commands\Workflow\Info;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Pantheon\Terminus\Commands\StructuredListTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Commands\Workflow\PublicApiWorkflowTrait;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\Pager;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;

/**
 * Class StatusCommand
 *
 * Uses the Public API v1: GET /sites/{siteId}/workflows/{workflowId}, or the newest entry of
 * GET /sites/{siteId}/workflows when no --id is given.
 *
 * @package Pantheon\Terminus\Commands\Workflow\Info
 */
class StatusCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiWorkflowTrait;
    use StructuredListTrait;

    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Displays the status of a workflow.
     *
     * @interact
     *
     * @command workflow:info:status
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
     * @return PropertyList
     *
     * @param string $site_id Site name
     * @option string $id Workflow UUID
     *
     * @usage <site> <workflow> Displays the status of <site>'s workflow <workflow>.
     * @usage <site> Displays the status of <site>'s  most recently created workflow.
     */
    public function status($site_id, $options = ['id' => null,])
    {
        [$siteId, $siteName] = $this->resolveWorkflowSite($site_id);

        if (!empty($options['id'])) {
            try {
                $status = (array) $this->publicApi->get(
                    Client::path('/sites/%s/workflows/%s', $siteId, (string) $options['id'])
                );
            } catch (PublicApiException $e) {
                $code = (int) $e->getStatusCode();
                if ($code < 400 || $code >= 500) {
                    throw $e;
                }
                // Same message as 4.x.
                throw new TerminusNotFoundException(
                    'Could not find a {model} identified by {id}.',
                    ['model' => 'workflow', 'id' => $options['id']]
                );
            }
        } else {
            // v1 lists workflows newest first.
            $latest = Pager::nodes((array) $this->publicApi->get(
                Client::path('/sites/%s/workflows', $siteId),
                ['first' => 1]
            ));
            if (empty($latest)) {
                throw new TerminusException('No workflows have been run on {site}.', ['site' => $siteName]);
            }
            $status = $latest[0];
            $this->log()->notice('Showing latest workflow on {site}.', ['site' => $siteName]);
        }

        $list = new PropertyList(self::workflowRow($status));
        $list = $this->addBooleanRenderer($list);
        return $this->addDatetimeRenderer($list, ['started_at', 'finished_at']);
    }
}
