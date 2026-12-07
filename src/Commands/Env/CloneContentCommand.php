<?php

namespace Pantheon\Terminus\Commands\Env;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnv;

/**
 * Class CloneContentCommand
 *
 * Uses the Public API v1: the site (framework) and the environments (initialization, DNS zone) from
 * GET /sites/{siteId} and GET /sites/{siteId}/environments, then
 * POST /sites/{siteId}/environments/{target}/files/clone and .../database/clone.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
class CloneContentCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use PublicApiEnvTrait;

    /**
     * @var SiteEnv The site and source environment.
     */
    private $source;

    /**
     * @var array The v1 Site.
     */
    private $site;

    /**
     * @var array The target v1 Environment.
     */
    private $target_env;

    /**
     * Clones database/files from one environment to another environment.
     * WordPress sites will search the database for the default domain and
     * replace it with the target environment's domain unless you specify
     * a different search/replace string with --from-url and --to-url.
     *
     * IMPORTANT NOTE: if you have a WordPress Multisite installation, you
     * will need an entry in your pantheon.yml in order to search all the
     * sites in your install.  See https://docs.pantheon.io/guides/multisite/search-replace.
     *
     * @interact
     *
     * @command env:clone-content
     *
     * @param string $site_env Origin site & environment in the format
     *     `site-name.env`
     * @param string $target_env Target environment
     * @param array $options
     *
     * @option bool $cc Whether or not to clear caches
     * @option bool $db-only Only clone database
     * @option bool $files-only Only clone files
     * @option bool $updatedb Update the Drupal database
     * @option string $from-url URL to search for (WordPress only)
     * @option string $to-url URL to replace (WordPress only)
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     *
     * @usage <site>.<env> <target_env> Clones database and files from <site>'s
     *     <env> environment to <target_env> environment.
     * @usage <site>.<env> <target_env> --cc Clones from <site>'s <env>
     *     environment to <target_env> environment and clears the cache.
     * @usage <site>.<env> <target_env> --db-only Clones only the database from
     *     <site>'s <env> environment to <target_env> environment.
     * @usage <site>.<env> <target_env> --files-only Clones only files from
     *     <site>'s <env> environment to <target_env> environment.
     * @usage <site>.<env> <target_env> --updatedb Clones from <site>'s <env>
     *     environment to <target_env> environment and updates the Drupal
     *     database (if applicable).
     * @usage <site>.<env> <target_env> --from-url=www.example.com
     *     --to-url=mulitidevenv.example.com (WordPress only) Clones from
     *     <site>'s <env> environment to <target_env> environment and replaces
     *     www.example.com with mulitidevenv.example.com in the database.
     */
    public function cloneContent(
        $site_env,
        $target_env,
        array $options = [
            'cc' => false,
            'db-only' => false,
            'files-only' => false,
            'updatedb' => false,
            'from-url' => '',
            'to-url' => '',
        ]
    ) {
        if (!empty($options['db-only']) && !empty($options['files-only'])) {
            throw new TerminusException(
                'You cannot specify both --db-only and --files-only'
            );
        }

        [$this->source, $this->site, $environments] = $this->resolveUnfrozenSiteEnv($site_env);
        $this->target_env = self::findEnvironment($environments, (string) $target_env);

        if ($this->source->envName === $target_env) {
            $this->log()->notice(
                'The clone has been skipped because the source and target environments are the same.'
            );
            return;
        }

        $this->checkForInitialization($this->source->environment, 'from');
        $this->checkForInitialization($this->target_env, 'into');
        if (
            !$this->confirm(
                'Are you sure you want to clone content from {from} to {to} on {site}?',
                [
                    'from' => $this->source->envName,
                    'site' => $this->source->siteName,
                    'to' => $this->targetName(),
                ]
            )
        ) {
            return;
        }

        if (empty($options['db-only'])) {
            $this->cloneFiles();
        }

        if (empty($options['files-only'])) {
            $this->cloneDatabase($options);
        }
    }

    /**
     * Checks to see whether the indicated environment is initialized and stops
     * the process if it isn't
     *
     * @param array $env The v1 Environment.
     * @param string $direction "into" or "from" are recommended.
     *
     * @throws TerminusException Thrown if the passed-in environment is not
     *     initialized
     */
    private function checkForInitialization(array $env, $direction = '')
    {
        if (!self::isInitialized($env)) {
            throw new TerminusException(
                "{site}'s {env} environment cannot be cloned {direction} because it has not been initialized. "
                . 'Please run `env:deploy {site}.{env}` to initialize it.',
                ['direction' => $direction, 'env' => $env['id'] ?? '', 'site' => $this->source->siteName]
            );
        }
    }

    /**
     * Emits the cloning notice and runs the database cloning
     *
     * @param array $options Options to be sent to the API
     *    boolean cc Whether or not to clear caches
     *    boolean updatedb Update the Drupal database
     */
    private function cloneDatabase(array $options)
    {
        $body = $this->cloneBody() + [
            'clearCache' => (bool) $options['cc'],
            'updateDb' => (bool) $options['updatedb'],
        ];
        // Only add wp_replace_siteurl for WordPress sites (Environment::cloneDatabase()).
        if (in_array(self::siteFramework($this->site), ['WORDPRESS', 'WORDPRESS_NETWORK'], true)) {
            if (!empty($options['from-url']) && !empty($options['to-url'])) {
                $from_url = $options['from-url'];
                $to_url = $options['to-url'];
            } else {
                // Automatically detect environment URLs for search-replace
                $from_url = 'https://' . self::environmentDomain($this->source->siteName, $this->source->environment);
                $to_url = 'https://' . self::environmentDomain($this->source->siteName, $this->target_env);
            }
            $body['wpReplaceSiteURL'] = ['fromUrl' => $from_url, 'toUrl' => $to_url];
        }
        $this->emitNotice('database');
        $this->runClone('database', $body);
    }

    /**
     * Emits the cloning notice and runs the files cloning
     */
    private function cloneFiles()
    {
        $this->emitNotice('files');
        $this->runClone('files', $this->cloneBody());
    }

    /**
     * Emits the cloning notice
     *
     * @param string $element
     */
    private function emitNotice($element)
    {
        $this->log()->notice(
            "Cloning {$element} from {source} environment to {target} environment",
            [
                'source' => $this->source->envName,
                'target' => $this->targetName(),
            ]
        );
    }

    /**
     * Starts the clone workflow, waits for it and logs its message.
     *
     * @param string $element "files" or "database".
     * @param array $body
     */
    private function runClone(string $element, array $body)
    {
        $payload = $this->publicApi->post(
            Client::path(
                '/sites/%s/environments/%s/%s/clone',
                $this->source->siteId,
                $this->targetName(),
                $element
            ),
            $body
        );
        $this->logWorkflowMessage($this->waitForPublicApiWorkflow($this->source->siteId, $payload));
    }

    private function cloneBody(): array
    {
        return [
            'siteId' => $this->source->siteId,
            'environment' => $this->targetName(),
            'fromEnvironment' => $this->source->envName,
        ];
    }

    private function targetName(): string
    {
        return (string) ($this->target_env['id'] ?? '');
    }
}
