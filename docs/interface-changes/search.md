# `search:*`

## `search:enable`

- **Change:** Without `--flavor`, the flavor (Elasticsearch for WordPress, Solr otherwise) and the "Elasticsearch is not supported for Drupal sites" check now use the framework of the upstream the site was created from (v1 `Site.upstream.framework`), because v1 has no site-level framework. For almost every site the two are the same; a site whose framework no longer matches its upstream's could get a different default.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8311
- **Upgrade:** Pass `--flavor=solr` or `--flavor=elasticsearch` if the default is wrong for a site.

## `search:disable`

- **Change:** Without `--flavor`, the flavor now comes from the framework of the site's upstream (v1 `Site.upstream.framework`) instead of the site's own framework. Same caveat as `search:enable`.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8311
- **Upgrade:** Pass `--flavor` explicitly if the default is wrong for a site.
