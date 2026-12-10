<?php

namespace Pantheon\Terminus\Commands\Env;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class DeployCommand.
 *
 * Uses the Public API v1: the environments' initialization and code logs from
 * GET /sites/{siteId}/environments, then POST /sites/{siteId}/environments/{env}/deployments, or
 * POST /sites/{siteId}/environments to create (initialize) the environment on its first deploy.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
class DeployCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiEnvTrait;

    /**
     * Deploys code to the Test or Live environment.
     * Notes:
     *   - Deploying the Test environment will deploy code from the Dev environment.
     *   - Deploying the Live environment will deploy code from the Test environment.
     *
     * @interact
     *
     * @command env:deploy
     * @aliases deploy
     *
     * @param string $site_env Site & environment in the format `site-name.env` (only Test or Live environment)
     * @option string $sync-content Clone database/files from Live environment when deploying Test environment
     * @option string $cc Clear caches after deploy.
     * @option string $updatedb Run update.php after deploy (Drupal only)
     * @option string $note Custom deploy log message
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     *
     * @usage <site>.test Deploy code from <site>'s Dev environment to the Test environment.
     * @usage <site>.live Deploy code from <site>'s Test environment to the Live environment.
     * @usage <site>.test --sync-content Deploy code from <site>'s Dev environment to the Test environment and clone content from the Live environment to the Test environment.
     * @usage <site>.live --updatedb Deploy code from <site>'s Test environment to the Live environment and run Drupal's update.php.
     * @usage <site>.live --note=<message> Deploy code from <site>'s Test environment to the Live environment with the deploy log message <message>.
     */
    public function deploy(
        $site_env,
        $options = ['sync-content' => false, 'note' => 'Deploy from Terminus', 'cc' => false, 'updatedb' => false,]
    ) {
        [$siteEnv, , $environments] = $this->resolveUnfrozenSiteEnv($site_env);
        $env_name = $siteEnv->envName;

        if ($env_name != 'test' && $env_name != 'live') {
            throw new TerminusException('This command should only be used to deploy to test or live environments.');
        }

        $annotation = $options['note'];
        // The parent environment: dev for test, test for live (Environment::getParentEnvironment()).
        $from_env = $env_name === 'test' ? 'dev' : 'test';
        if (self::isInitialized($siteEnv->environment)) {
            $parent = self::findEnvironment($environments, $from_env);
            if (self::countDeployableCommits($siteEnv->environment, $parent) === 0) {
                $this->log()->notice('There is nothing to deploy.');
                return;
            }

            // Same workflow params as 4.x's `deploy` workflow. deployCode, converge, withBuild and getScreenshot
            // are left out, as 4.x left them out, so the platform applies the same defaults.
            $body = [
                'siteId' => $siteEnv->siteId,
                'environment' => $env_name,
                'updateDb' => (bool) $options['updatedb'],
                'annotation' => $annotation,
                'clearCache' => (bool) $options['cc'],
            ];
            if ($env_name === 'test' && isset($options['sync-content']) && $options['sync-content']) {
                $live_env = 'live';
                if (!self::isInitialized(self::findEnvironment($environments, $live_env))) {
                    throw new TerminusException(
                        "{site}'s {env} environment cannot be cloned because it has not been initialized.",
                        ['site' => $siteEnv->siteName, 'env' => $live_env,]
                    );
                }
                $body['cloneFiles'] = $body['cloneDatabase'] = ['fromEnvironment' => $live_env,];
            }
            $payload = $this->publicApi->post(
                Client::path('/sites/%s/environments/%s/deployments', $siteEnv->siteId, $env_name),
                $body
            );
        } else {
            // First deploy: create the environment, cloning content from its parent
            // (Environment::initializeBindings()). v1 rejects an empty annotation.
            $payload = $this->publicApi->post(
                Client::path('/sites/%s/environments', $siteEnv->siteId),
                [
                    'siteId' => $siteEnv->siteId,
                    'environment' => $env_name,
                    'annotation' => (string) $annotation !== '' ? $annotation : "Create the {$env_name} environment",
                    'cloneDatabaseFrom' => $from_env,
                    'cloneFilesFrom' => $from_env,
                ]
            );
        }
        $this->logWorkflowMessage($this->waitForPublicApiWorkflow($siteEnv->siteId, $payload));
    }

    /**
     * Environment::countDeployableCommits() on v1 commit logs: walks the parent environment's log (newest first)
     * until it reaches a commit that is also in the target environment's log.
     *
     * @param array $environment The target v1 Environment.
     * @param array $parent The parent v1 Environment.
     *
     * @return int
     * @throws TerminusException When either code log is missing, rather than guessing there is nothing to deploy.
     */
    private static function countDeployableCommits(array $environment, array $parent): int
    {
        $env_commits = self::commitShas($environment);
        $number_of_commits = 0;
        foreach (self::commitShas($parent) as $sha) {
            if (in_array($sha, $env_commits, true)) {
                // No need to continue checking commits.
                break;
            }
            $number_of_commits++;
        }
        return $number_of_commits;
    }

    /**
     * @param array $environment A v1 Environment.
     *
     * @return string[] The environment's commit SHAs, newest first.
     * @throws TerminusException
     */
    private static function commitShas(array $environment): array
    {
        if (!isset($environment['commitLog']) || !is_array($environment['commitLog'])) {
            throw new TerminusException(
                'Could not read the code log of the {env} environment.',
                ['env' => $environment['id'] ?? '']
            );
        }
        return array_map(fn ($commit) => (string) ($commit['sha'] ?? ''), $environment['commitLog']);
    }
}
