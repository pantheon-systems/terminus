<?php

namespace Pantheon\Terminus\Commands\Search;

use Pantheon\Terminus\Commands\SiteAddonTrait;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;

/**
 * Class EnableCommand.
 *
 * Uses the Public API v1: GET /sites/{siteId} (for the framework), then
 * PUT /sites/{siteId}/addons/{INDEXSERVER|ELASTICSEARCH}?enable=true.
 *
 * @package Pantheon\Terminus\Commands\Search
 */
class EnableCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use SiteAddonTrait;
    use SearchFlavorTrait;

    /**
     * Enables search indexing add-on for a site.
     *
     * @interact
     *
     * @command search:enable
     *
     * @param string $site_id Site name
     * @param array $options
     * @option string $flavor [solr|elasticsearch] Search engine flavor to enable. Defaults to 'solr' for Drupal sites and 'elasticsearch' for WordPress sites.
     *
     * @usage <site> Enables search indexing for <site> (auto-detects flavor).
     * @usage <site> --flavor=solr Enables Solr indexing for <site>.
     * @usage <site> --flavor=elasticsearch Enables Elasticsearch for <site>.
     *
     * @throws TerminusException
     */
    public function enable($site_id, array $options = ['flavor' => null])
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        $siteId = $resolver->resolveSiteId($site_id);
        $framework = self::siteFramework($resolver->getSite($siteId));

        // Determine flavor
        $flavor = $this->determineFlavor($options['flavor'], $framework);

        // Validate flavor for framework
        $this->validateFlavorForFramework($flavor, $framework);

        // Enable the appropriate search engine
        if ($flavor === 'elasticsearch') {
            $this->log()->notice('Enabling Elasticsearch for {site}...', ['site' => $site_id]);
            $this->setSiteAddon($siteId, 'ELASTICSEARCH', true);
        } else {
            $this->log()->notice('Enabling Solr for {site}...', ['site' => $site_id]);
            $this->setSiteAddon($siteId, 'INDEXSERVER', true);
        }

        // Provide documentation link for successful Elasticsearch enablement
        // (setSiteAddon() throws unless the workflow succeeded).
        if ($flavor === 'elasticsearch') {
            $this->log()->notice(
                'Read the documentation to complete the Elasticsearch configuration for your site: ' .
                'https://docs.pantheon.io/pantheon-search'
            );
        }
    }

    /**
     * Validates that the flavor is compatible with the framework
     *
     * @param string $flavor The search flavor
     * @param \Pantheon\Terminus\Helpers\Utility\SiteFramework $framework The site framework
     * @throws TerminusException
     */
    private function validateFlavorForFramework($flavor, $framework)
    {
        // Block Drupal sites from using Elasticsearch
        if (
            $flavor === 'elasticsearch' &&
            ($framework->isDrupal7Framework() || $framework->isDrupal8Framework())
        ) {
            throw new TerminusException(
                'Elasticsearch is not supported for Drupal sites. Please use Solr instead.'
            );
        }

        // WordPress sites: Let the API workflow validate Elasticsearch entitlement
        // The workflow will fail with an appropriate error if not entitled
    }
}
