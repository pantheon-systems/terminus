<?php

namespace Pantheon\Terminus\Commands\Search;

use Pantheon\Terminus\Commands\SiteAddonTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class DisableCommand.
 *
 * Uses the Public API v1: GET /sites/{siteId} (for the framework), then
 * PUT /sites/{siteId}/addons/{INDEXSERVER|ELASTICSEARCH}?enable=false.
 *
 * @package Pantheon\Terminus\Commands\Search
 */
class DisableCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use SiteAddonTrait;
    use SearchFlavorTrait;

    /**
     * Disables search indexing add-on for a site.
     *
     * @interact
     *
     * @command search:disable
     *
     * @param string $site_id Site name
     * @param array $options
     * @option string $flavor [solr|elasticsearch] Search engine flavor to disable. Defaults to 'solr' for Drupal sites and 'elasticsearch' for WordPress sites.
     *
     * @usage <site> Disables search indexing for <site> (auto-detects flavor).
     * @usage <site> --flavor=solr Disables Solr indexing for <site>.
     * @usage <site> --flavor=elasticsearch Disables Elasticsearch for <site>.
     *
     * @throws TerminusException
     */
    public function disable($site_id, array $options = ['flavor' => null])
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId($site_id);
        $framework = self::siteFramework($resolver->getSite($siteId));

        // Determine flavor
        $flavor = $this->determineFlavor($options['flavor'], $framework);

        // Disable the appropriate search engine
        if ($flavor === 'elasticsearch') {
            $this->log()->notice('Disabling Elasticsearch for {site}...', ['site' => $site_id]);
            $this->setSiteAddon($siteId, 'ELASTICSEARCH', false);
        } else {
            $this->log()->notice('Disabling Solr for {site}...', ['site' => $site_id]);
            $this->setSiteAddon($siteId, 'INDEXSERVER', false);
        }
    }
}
