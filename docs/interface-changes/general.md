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

## Credentials stored in the macOS Keychain

- **Change:** On macOS, `auth:login` saves the token and the session in the macOS Keychain (service `pantheon-terminus`) instead of plaintext files in `~/.terminus/cache`. If the Keychain can't be used, Terminus warns and falls back to 0600 files for that command; a login or logout made then is copied to the Keychain the next time it works. Other operating systems keep using 0600 files (Linux Secret Service is DEVX-8318). Several accounts can still be saved and selected with `auth:login --email`.
- **Kind:** auth
- **Status:** landed in #2984
- **Ticket:** DEVX-8131
- **Upgrade:** Nothing to do. To keep using files only, set `TERMINUS_CREDENTIAL_STORE=file`.

## `TERMINUS_CREDENTIAL_STORE` setting

- **Change:** New setting that chooses where credentials are kept: `auto` (default; the OS secret store with a file fallback), `file` (0600 files only) or `keychain` (the macOS Keychain only; the command fails if it can't be used, and leftover plaintext copies of a saved or removed credential are deleted).
- **Kind:** added
- **Status:** landed in #2984
- **Ticket:** DEVX-8131

## `TERMINUS_TOKEN` environment variable

- **Change:** When `TERMINUS_TOKEN` is set, Terminus uses it instead of any saved token and never saves it. Commands log in with it automatically, and `auth:login` with no options uses it. A session cached from a different token is not reused. `self:config:dump` shows its value as `[redacted]`.
- **Kind:** added
- **Status:** landed in #2984
- **Ticket:** DEVX-8131
- **Upgrade:** In CI, set `TERMINUS_TOKEN` instead of running `auth:login --machine-token=...`.

## 4.x token files are not migrated

- **Change:** Terminus 5 doesn't move tokens saved by 4.x into the Keychain. With the default `auto` setting it still reads token files left in `~/.terminus/cache/tokens`, and logging in again saves the account to the Keychain and deletes its file there, so 4.x no longer has that account's token.
- **Kind:** auth
- **Status:** landed in #2984
- **Ticket:** DEVX-8131
- **Upgrade:** Log in again with a personal access token: `terminus auth:login --machine-token=<PAT>`.

## Plugins can't read credential files directly

- **Change:** On macOS the session and saved tokens are no longer in `~/.terminus/cache/session` and `~/.terminus/cache/tokens/`. A plugin that read those files directly finds nothing.
- **Kind:** plugin
- **Status:** landed in #2984
- **Ticket:** DEVX-8131
- **Upgrade:** Plugin authors: use the session service (`$this->session()`) instead of reading the files.
