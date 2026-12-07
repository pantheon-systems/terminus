<?php

namespace Pantheon\Terminus\Commands\Connection;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class SetCommand.
 *
 * Uses the Public API v1: POST /sites/{siteId}/environments/{env}/development-mode/git or
 * /development-mode/on-server. The uncommitted-changes check reads Environment.developmentMode
 * and Environment.diffstat from GET /sites/{siteId}/environments.
 *
 * @package Pantheon\Terminus\Commands\Connection
 */
class SetCommand extends TerminusCommand implements PublicApiAwareInterface
{
    public const COMMIT_ADVICE = 'If you wish to save these changes, use `terminus env:commit {site_env}`.';
    public const UNCOMMITTED_CHANGE_WARNING =
        'This environment has uncommitted changes. Switching the connection mode will discard this work.';

    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Sets Git or SFTP connection mode on a development environment (excludes Test and Live).
     *
     * @interact
     *
     * @command connection:set
     *
     * @param string $site_env Site & development environment (excludes Test and Live) in the format `site-name.env`
     * @param string $mode [git|sftp] Connection mode
     *
     * @throws TerminusException
     *
     * @usage <site>.<env> <mode> Sets the connection mode of <site>'s <env> environment to <mode>.
     */
    public function connectionSet($site_env, $mode)
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);
        $envName = $siteEnv->envName;
        if (in_array($envName, ['test', 'live',])) {
            throw new TerminusException(
                'Connection mode cannot be set on the {env} environment',
                ['env' => $envName]
            );
        }
        if (self::hasUncommittedChanges($siteEnv->environment)) {
            $this->log()->warning(
                self::UNCOMMITTED_CHANGE_WARNING . ' ' . self::COMMIT_ADVICE,
                compact('site_env')
            );
            if (
                !$this->confirm(
                    'Are you sure you want to change the connection mode of {env}?',
                    ['env' => $envName]
                )
            ) {
                return;
            }
        }

        try {
            $mode = strtolower($mode ?? '');
            $route = self::modeRoute($siteEnv->environment, $mode);
        } catch (TerminusException $e) {
            $message = $e->getMessage();
            if (strpos($message, $mode) !== false) {
                $this->log()->notice($message);
                return;
            }
            throw $e;
        }

        // Outside the try above, so an API error that mentions the mode is not mistaken for "already set".
        $payload = $this->publicApi->post(
            Client::path(
                '/sites/%s/environments/%s/development-mode/%s',
                $siteEnv->siteId,
                $envName,
                $route
            ),
            ['siteId' => $siteEnv->siteId, 'environment' => $envName]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        try {
            $status = $waiter->wait($siteEnv->siteId, (array) $payload);
        } catch (TerminusException $e) {
            if (strpos($e->getMessage(), 'build_status is building') !== false) {
                throw new TerminusException(
                    'Cannot switch to SFTP mode because the most recent Integrated Composer build ' .
                    'is either still running or encountered errrors.' .
                    'Please check your latest commit in the dashboard.'
                );
            }
            throw $e;
        }
        $this->log()->notice((string) ($status['activeDescription'] ?? ''));
    }

    /**
     * 4.x connection_mode: `sftp` when the environment is in on-server development, else `git`.
     */
    private static function connectionMode(array $environment): string
    {
        return ($environment['developmentMode'] ?? null) === 'SFTP' ? 'sftp' : 'git';
    }

    /**
     * Same rule as 4.x Environment::hasUncommittedChanges(): SFTP mode with a non-empty diffstat.
     */
    private static function hasUncommittedChanges(array $environment): bool
    {
        return self::connectionMode($environment) === 'sftp'
            && count((array) ($environment['diffstat'] ?? [])) !== 0;
    }

    /**
     * Returns the v1 development-mode route for the requested mode, with the same checks and
     * messages as 4.x Environment::changeConnectionMode().
     *
     * @throws TerminusException
     */
    private static function modeRoute(array $environment, string $mode): string
    {
        if ($mode === self::connectionMode($environment)) {
            throw new TerminusException(
                'The connection mode is already set to {mode}.',
                compact('mode')
            );
        }
        switch ($mode) {
            case 'git':
                return 'git';
            case 'sftp':
                return 'on-server';
            default:
                throw new TerminusException(
                    'You must specify the mode as either sftp or git.'
                );
        }
    }
}
