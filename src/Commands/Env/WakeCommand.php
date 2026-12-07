<?php

namespace Pantheon\Terminus\Commands\Env;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\Request\RequestAwareInterface;
use Pantheon\Terminus\Request\RequestAwareTrait;

/**
 * Class WakeCommand.
 *
 * Uses the Public API v1 for its lookups: the site from GET /sites/{siteId} (Node.js check) and the
 * environment's DNS zone from GET /sites/{siteId}/environments. The health check itself is an HTTP GET to the
 * environment's platform domain, not an API call, sent with the shared HTTP client as in 4.x.
 *
 * @package Pantheon\Terminus\Commands\Env
 */
class WakeCommand extends TerminusCommand implements PublicApiAwareInterface, RequestAwareInterface
{
    use PublicApiEnvTrait;
    use RequestAwareTrait;

    /**
     * Wakes the environment by pinging it.
     * Note: Development environments and Sandbox sites will automatically sleep after a period of inactivity.
     *
     * @interact
     *
     * @command env:wake
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     *
     * @option int $retry Number of times to retry if the environment is not awake
     * @option int $delay Number of seconds to wait between retries
     *
     * @throws TerminusException
     *
     * @usage <site>.<env> Wakes <site>'s <env> environment by pinging it.
     */
    public function wake($site_env, $options = [
        'retry' => 3,
        'delay' => 3,
    ])
    {
        [$siteEnv, $site] = $this->resolveUnfrozenSiteEnv($site_env);

        $wakeStatus = $this->pingEnvironment(
            $siteEnv->siteName,
            $siteEnv->environment,
            self::siteFramework($site) === 'NODEJS',
            (int) $options['retry'],
            (int) $options['delay']
        );

        // @TODO: Move the exceptions up the chain to the `wake` function. (One env is ported over).
        if (empty($wakeStatus['success'])) {
            $this->log()->error('{target} could not be reached, domain returned {status_code}.', [
                'status_code' => $wakeStatus['response']['status_code'],
            ]);
            throw new TerminusException('Could not reach {target}', $wakeStatus);
        }
        $this->log()->notice('OK >> {target} responded', $wakeStatus);
    }

    /**
     * Pings the environment's health check with retries, as Environment::wake() did in 4.x.
     *
     * 4.x picked the environment's "platform" domain from GET .../domains. v1 has no domains read
     * (Site.domains is stripped from REST), so the platform domain is built the way Environment::domain()
     * builds it: {env}-{site}.{dns_zone}.
     *
     * @param string $site_name The site's machine name.
     * @param array $environment The v1 Environment.
     * @param bool $is_nodejs Node.js sites use a different health check path.
     * @param int $maxRetries
     * @param int $delay Seconds between attempts.
     *
     * @return array
     * @throws TerminusException
     */
    private function pingEnvironment(
        string $site_name,
        array $environment,
        bool $is_nodejs,
        int $maxRetries,
        int $delay
    ): array {
        if (empty($environment['id']) || empty($environment['dnsZone'])) {
            throw new TerminusException('No valid domains found for health check.');
        }
        $domain = self::environmentDomain($site_name, $environment);
        $attempt = 0;
        $success = false;
        $lastError = null;

        $wakeUrl = "https://{$domain}/pantheon_healthcheck";
        if ($is_nodejs) {
            // For Node.js sites, we use a different check.
            $wakeUrl = "https://{$domain}/pantheon-platform/readycheck";
        }

        while ($attempt < $maxRetries && !$success) {
            $lastError = null;
            $attempt++;
            try {
                // Without refresh handling: a 401 from the site must not trigger a Pantheon API session refresh.
                $response = $this->request()->requestWithoutRefreshHandling($wakeUrl);
                $success = ($response['status_code'] === 200);
                if ($success) {
                    return [
                        'success' => true,
                        'response' => $response,
                        'target' => $domain,
                    ];
                }
            } catch (\Exception $e) {
                $lastError = $e;
                $success = false;
            }

            if (!$success) {
                sleep($delay); // Delay before retrying
            }
        }

        if ($lastError) {
            throw new TerminusException(
                'Failed to wake the site after ' . $maxRetries . ' attempts. Last error: ' . $lastError->getMessage()
            );
        }

        throw new TerminusException('Failed to wake the site after ' . $maxRetries . ' attempts.');
    }
}
