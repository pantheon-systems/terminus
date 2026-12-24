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

## Version 5.0.0: plugin compatibility

- **Change:** Terminus reports its version as 5.x (`5.0.0-dev` until release) in `--version`, `self:info` and the User-Agent. A plugin's `extra.terminus.compatible-version` must now allow 5.x: a plugin that allows only 4.x (e.g. `^4`) is skipped at startup with "Could not load plugin ... because it is not compatible with this version of Terminus", and `self:plugin:search` no longer lists it. `self:plugin:install` still installs it. A constraint that also allows 3.x (e.g. `^3 || ^4`) still loads, through the `plugins_fallback_compatibility` setting (3.6.1).
- **Kind:** plugin
- **Status:** landed in #2985
- **Ticket:** DEVX-8134
- **Upgrade:** Plugin authors: add `^5` to `compatible-version` once the plugin works with Terminus 5 (see "Typed method signatures" above).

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
