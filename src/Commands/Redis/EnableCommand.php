<?php

namespace Pantheon\Terminus\Commands\Redis;

use Pantheon\Terminus\Commands\SiteAddonTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class EnableCommand.
 *
 * Uses the Public API v1: PUT /sites/{siteId}/addons/CACHESERVER?enable=true.
 *
 * @package Pantheon\Terminus\Commands\Redis
 */
class EnableCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use SiteAddonTrait;

    /**
     * Enables Redis add-on for a site.
     *
     * @interact
     *
     * @command redis:enable
     *
     * @param string $site_id Site name
     *
     * @usage <site> Enables Redis add-on for <site>.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function enable($site_id)
    {
        $siteId = (new SiteEnvResolver($this->publicApi))->resolveSiteId($site_id);
        $this->setSiteAddon($siteId, 'CACHESERVER', true);
    }
}
