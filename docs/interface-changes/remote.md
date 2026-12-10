# `remote:*`

## `remote:drush`, `remote:wp`

- **Change:** The site and environment are now looked up on the Public API v1. An unknown or inaccessible site still fails with "Could not locate a site your user may access identified by …", but the text after the colon is now the v1 error, and v1 gives the same answer (403) whether the site doesn't exist or you can't access it.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8311

## `SSHBaseCommand` (plugins)

- **Change:** `Pantheon\Terminus\Commands\Remote\SSHBaseCommand` now implements `PublicApiAwareInterface` and resolves the site and environment on the Public API v1 in `prepareEnvironment()`, so plugin commands that extend it (e.g. `remote:composer` from terminus-composer-plugin) move to v1 with it. `validateEnvironment()` now takes the v1 Environment array instead of the legacy `Models\Environment`. The base class still mixes in `SiteAwareTrait` for plugins that call its helpers.
- **Kind:** plugin
- **Status:** landed in this PR
- **Ticket:** DEVX-8311
- **Upgrade:** Plugins that override or call `validateEnvironment()` must pass/accept the v1 Environment array (`id`, `developmentMode` `SFTP`|`GIT`, ...). `validateConnectionMode()` still takes the 4.x lowercase `sftp`/`git` value.
