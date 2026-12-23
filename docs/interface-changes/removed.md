# Removed commands

## `local:*`, `aliases`, `art`, `art:list`

- **Change:** These commands are removed: `local:clone`, `local:commitAndPush`, `local:dockerize`, `local:getLiveDB`, `local:getLiveFiles`, `aliases`, `art`, `art:list`.
- **Kind:** removed
- **Status:** landed in this PR
- **Behavior:** running a removed command prints `The "<name>" command was removed in Terminus 5. See <link to this page> for what to use instead.` and exits 1. The commands don't appear in `terminus list`. The names live in one list, `RemovedCommands::NAMES` (`src/Helpers/RemovedCommands.php`).
- **Ticket:** DEVX-8058
- **Upgrade:**
  - `local:clone`: run `git clone "$(terminus connection:info <site>.dev --field=git_url)"`.
  - `local:commitAndPush`: use `git add`, `git commit` and `git push` in your own clone.
  - `local:getLiveDB`: run `terminus backup:create <site>.live --element=db`, then `terminus backup:get <site>.live --element=db --to=<path>`.
  - `local:getLiveFiles`: run `terminus backup:create <site>.live --element=files`, then `terminus backup:get <site>.live --element=files --to=<path>`.
  - `local:dockerize`: no Terminus replacement; use a local development tool such as Lando or DDEV.
  - `aliases`: define Drush 9+ site aliases (`*.site.yml`) yourself, per Pantheon's Drush aliases guide. To run Drush remotely, use `terminus remote:drush <site>.<env> -- <command>`.
  - `art`, `art:list`: no replacement.

## `https:set`, `https:remove` (and aliases)

- **Change:** These commands are removed, along with their aliases: `https:set` (`https:add`, `https:enable`) and `https:remove` (`https:disable`, `https:rm`). `https:info` is unchanged.
- **Kind:** removed
- **Status:** landed in #2981
- **Behavior:** running a removed command prints `The "<name>" command was removed in Terminus 5. See <link to this page> for what to use instead.` and exits 1. The commands don't appear in `terminus list`. The names live in one list, `RemovedCommands::NAMES` (`src/Helpers/RemovedCommands.php`).
- **Ticket:** DEVX-8026
- **Upgrade:**
  - `https:set`: no replacement. Pantheon provisions HTTPS certificates automatically, and the API has rejected custom certificate uploads (`add-ssl-cert` returns 403). In 4.x the command printed "SSL certificate updated" and then waited indefinitely for a workflow that was never created.
  - `https:remove`: no replacement. It only applied to legacy environments with a custom certificate installed. Use `https:info` to see an environment's HTTPS status.

## `import:site` (and `site:import`)

- **Change:** This command is removed, along with its alias `site:import`. `import:database`, `import:files` and `import:complete` are unchanged.
- **Kind:** removed
- **Status:** landed in #2983
- **Behavior:** running a removed command prints `The "<name>" command was removed in Terminus 5. See <link to this page> for what to use instead.` and exits 1. The commands don't appear in `terminus list`. The names live in one list, `RemovedCommands::NAMES` (`src/Helpers/RemovedCommands.php`).
- **Ticket:** DEVX-8028
- **Upgrade:**
  - `import:site`: no replacement. It imported archives exported with the legacy Drush 8 `archive-dump` command. `import:database` and `import:files` are unchanged and import a database or files archive from a URL.
- **Plugins:** the `Pantheon\Terminus\Commands\Import\SiteCommand` class is removed. `BuildsListCommand` and `NodeLogsBaseCommand` extended it by mistake and now extend `TerminusCommand`, which provides everything they used. `Environment::import()` is left in place because plugins may call it.
