<?php

namespace Pantheon\Terminus\Commands\Solr;

use Pantheon\Terminus\Commands\SiteAddonTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class EnableCommand.
 *
 * Uses the Public API v1: PUT /sites/{siteId}/addons/INDEXSERVER?enable=true.
 *
 * @package Pantheon\Terminus\Commands\Solr
 */
class EnableCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use SiteAddonTrait;

    /**
     * Enables Solr add-on for a site.
     *
     * @interact
     *
     * @command solr:enable
     *
     * @param string $site_id Site name
     *
     * @usage <site> Enables Solr add-on for <site>.
     *
     * @deprecated Use 'search:enable --flavor=solr' instead. This command will be removed in a future version.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function enable($site_id)
    {
        $this->log()->warning(
            'The "solr:enable" command is deprecated. ' .
            'Please use "search:enable --flavor=solr" instead. ' .
            'This command will be removed in a future version of Terminus.'
        );

        $siteId = (new SiteEnvResolver($this->publicApi))->resolveSiteId($site_id);
        $this->setSiteAddon($siteId, 'INDEXSERVER', true);
    }
}
