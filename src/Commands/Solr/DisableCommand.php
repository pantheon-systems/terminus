<?php

namespace Pantheon\Terminus\Commands\Solr;

use Pantheon\Terminus\Commands\SiteAddonTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class DisableCommand.
 *
 * Uses the Public API v1: PUT /sites/{siteId}/addons/INDEXSERVER?enable=false.
 *
 * @package Pantheon\Terminus\Commands\Solr
 */
class DisableCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use SiteAddonTrait;

    /**
     * Disables Solr add-on for a site.
     *
     * @interact
     *
     * @command solr:disable
     *
     * @param string $site_id Site name
     *
     * @usage <site> Disables Solr add-on for <site>.
     *
     * @deprecated Use 'search:disable --flavor=solr' instead. This command will be removed in a future version.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function disable($site_id)
    {
        $this->log()->warning(
            'The "solr:disable" command is deprecated. ' .
            'Please use "search:disable --flavor=solr" instead. ' .
            'This command will be removed in a future version of Terminus.'
        );

        $siteId = (new SiteEnvResolver($this->publicApi))->resolveSiteId($site_id);
        $this->setSiteAddon($siteId, 'INDEXSERVER', false);
    }
}
