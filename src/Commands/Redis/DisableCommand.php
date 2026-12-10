<?php

namespace Pantheon\Terminus\Commands\Redis;

use Pantheon\Terminus\Commands\SiteAddonTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class DisableCommand.
 *
 * Uses the Public API v1: PUT /sites/{siteId}/addons/CACHESERVER?enable=false.
 *
 * @package Pantheon\Terminus\Commands\Redis
 */
class DisableCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use SiteAddonTrait;

    /**
     * Disables Redis add-on for a site.
     *
     * @interact
     *
     * @command redis:disable
     *
     * @param string $site_id Site name
     *
     * @usage <site> Disables Redis add-on for <site>.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function disable($site_id)
    {
        $siteId = (new SiteEnvResolver($this->publicApi))->resolveSiteId($site_id);
        $this->setSiteAddon($siteId, 'CACHESERVER', false);
    }
}
