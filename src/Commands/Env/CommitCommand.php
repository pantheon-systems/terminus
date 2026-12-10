<?php

namespace Pantheon\Terminus\Commands\Env;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class CommitCommand.
 *
 * Uses the Public API v1: the environment's diffstat and development mode from
 * GET /sites/{siteId}/environments, then POST /sites/{siteId}/environments/{env}/commits.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
class CommitCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiEnvTrait;

    /**
     * Commits code changes on a development environment.
     * Note: The environment connection mode must be set to SFTP.
     *
     * @interact
     *
     * @command env:commit
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param array $options
     * @option string $message Commit message
     * @option boolean $force Force a commit even if there doesn't seem to be anything to commit. This can lead to an empty commit.
     *
     * @usage <site>.<env> Commits code changes to <site>'s <env> environment with the default message.
     * @usage <site>.<env> --message=<message> Commits code changes to <site>'s <env> environment with the message <message>.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function commit($site_env, $options = ['message' => 'Terminus commit.', 'force' => false])
    {
        [$siteEnv, $site] = $this->resolveUnfrozenSiteEnv($site_env);
        $environment = $siteEnv->environment;

        if (empty($options['force'])) {
            // 4.x read GET .../on-server-development/diffstat, which fails for eVCS sites; v1 has the same
            // data as Environment.diffstat.
            self::requireNotEvcsForDiffstat($site);
            $change_count = count((array) ($environment['diffstat'] ?? []));
            if ($change_count === 0) {
                $this->log()->warning('There is no code to commit.');
                return;
            }
        }

        // v1 developmentMode is SFTP|GIT; 4.x compared connection_mode with 'sftp'.
        if (strtolower((string) ($environment['developmentMode'] ?? '')) !== 'sftp') {
            $this->log()->warning('You can only commit code in an environment that is set to sftp mode.');
            return;
        }

        // Committer from local git config, as Environment::commitChanges() did.
        $local = $this->getContainer()->get(LocalMachineHelper::class);
        $git_email_result = $local->exec('git config user.email');
        $git_user_result = $local->exec('git config user.name');

        $payload = $this->publicApi->post(
            Client::path('/sites/%s/environments/%s/commits', $siteEnv->siteId, $siteEnv->envName),
            [
                'siteId' => $siteEnv->siteId,
                'environment' => $siteEnv->envName,
                'message' => $options['message'],
                'committerName' => $git_user_result['output'],
                'committerEmail' => $git_email_result['output'],
            ]
        );
        $this->waitForPublicApiWorkflow($siteEnv->siteId, $payload);
        $this->log()->notice('Your code was committed.');
    }
}
