# Cross-cutting changes

## Log in with a personal access token (PAT)

- **Change:** `auth:login` accepts a personal access token. Machine tokens are rejected. Terminus exchanges the PAT for a session for the commands that still use the legacy API, and uses the PAT directly for Public API v1.
- **Kind:** auth
- **Status:** planned
- **Ticket:** DEVX-7938 (closed as a duplicate of the server-side DEVX-7716; the Terminus-side change still needs a ticket)
- **Upgrade:** Create a PAT in the dashboard and log in with it. Replace `TERMINUS_MACHINE_TOKEN` and `--machine-token` in CI with the PAT.

## `machine-token:*` replaced by PAT list/revoke

- **Change:** The `machine-token:list` and `machine-token:delete*` commands are replaced by commands that list and revoke PATs.
- **Kind:** renamed
- **Status:** planned (waiting on Public API v1 PAT list/revoke, DEVX-8145)
- **Ticket:** DEVX-8141

## `auth:logout` revokes the token on the server

- **Change:** `auth:logout` revokes the saved PAT server-side as well as deleting it locally.
- **Kind:** behavior
- **Status:** planned (waiting on DEVX-8145)
- **Ticket:** DEVX-8141

## Typed method signatures (plugins)

- **Change:** Terminus classes now declare parameter, property and return types (`declare(strict_types=1)` throughout). A plugin class that extends a Terminus class and overrides a method without matching types fails with "Declaration of X::m() must be compatible with ...".
- **Kind:** plugin
- **Status:** landed in #2770
- **Ticket:** DEVX-6509
- **Upgrade:** Plugin authors: add matching types to overridden methods. Which Terminus classes are supported extension points is still to be decided (see the plugin upgrade guide, DEVX-8135).

## `--curl-debug` global option

- **Change:** New global option that prints verbose HTTP request and response details.
- **Kind:** added
- **Status:** landed in #2746
- **Ticket:** none

## Graceful shutdown on Ctrl-C

- **Change:** Terminus handles SIGINT/SIGTERM and cleans up before exiting, instead of stopping immediately.
- **Kind:** behavior
- **Status:** landed in #2731
- **Ticket:** none

## Workflow failure messages (ported commands)

- **Change:** When a workflow started by a command on Public API v1 fails, the error reads `<description> failed (result: <result>, workflow <id>): <reasons>` instead of only the workflow's failure reason. Applies to `lock:*`, `redis:*`, `solr:*` and `search:*`, and to each command as it is ported.
- **Kind:** behavior
- **Status:** landed in #2949 (`lock:*`) and #2966 (`redis:*`, `solr:*`, `search:*`)
- **Ticket:** DEVX-8311
- **Upgrade:** Scripts that match on the old failure text should match on the reason at the end of the message instead.

## No automatic retry of writes after a server error (ported commands)

- **Change:** When a command on Public API v1 changes something (enable, disable, lock, unlock) and the API answers with a 500, 502, 503 or 504, Terminus reports the error instead of retrying. 4.x retried, which could start the same workflow twice. Reads, rate limits (429) and connection failures are still retried.
- **Kind:** behavior
- **Status:** landed in #2949 (POST) and #2978 (PUT, DELETE)
- **Ticket:** DEVX-8311
- **Upgrade:** If a command fails with a 5xx, check the site's workflows (`workflow:list`) before running it again.

## Robo removed (plugins)

- **Change:** Terminus no longer depends on `consolidation/robo`. Robo classes (`Robo\Tasks`, `Robo\LoadAllTasks`, `Robo\Common\IO`, `Robo\Contract\*`, `Robo\Config\Config`, `Robo\Result` and so on) are no longer available to plugins, and command classes no longer get a Robo task builder. Terminus has its own replacements: `Pantheon\Terminus\Config\ConfigAwareInterface`, `Pantheon\Terminus\IO\IOAwareInterface` and `Pantheon\Terminus\IO\IOAwareTrait`. `TerminusConfig` now extends `Consolidation\Config\Util\ConfigOverlay` instead of `Robo\Config\Config`.
- **Kind:** plugin
- **Status:** landed in #2986
- **Ticket:** DEVX-8196
- **Upgrade:** Plugin authors: switch to the Terminus interfaces and traits above. Plugins that use Robo tasks (Terminus Build Tools) need to require `consolidation/robo` themselves and set up their own task builder, or replace the tasks with plain PHP.

## `-D`/`--define` global option removed

- **Change:** The `-D`/`--define` option, which overrode a configuration value for one run, is gone. Passing it fails with "The "-D" option does not exist." `self:config:dump` no longer lists an `options` row.
- **Kind:** option
- **Status:** landed in #2986
- **Ticket:** DEVX-8196
- **Upgrade:** Set a top-level key with its `TERMINUS_*` environment variable instead, for example `TERMINUS_CACHE_DIR=/tmp/x terminus ...`. Nested keys, such as command option defaults under `command.*`, can't be set from the environment; put them in `~/.terminus/config.yml`.
