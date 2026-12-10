# `env:*`

## `env:clear-cache`, `env:clone-content`, `env:commit`, `env:deploy`, `env:diffstat`, `env:view`, `env:wake`, `env:wipe`

- **Change:** The site and environment are now looked up on the Public API v1. An unknown or inaccessible site still fails with "Could not locate a site your user may access identified by …", but the text after the colon is now the v1 error, and v1 gives the same answer (403) whether the site doesn't exist or you can't access it.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8313

## `env:clear-cache`, `env:clone-content`, `env:commit`, `env:deploy`, `env:wipe`

- **Change:** In an interactive terminal these commands no longer show a workflow progress bar while they wait. They wait for the workflow as before and print the same messages when it finishes.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8313

## `env:clone-content`

- **Change:** Whether the database clone searches and replaces WordPress URLs now depends on the framework of the upstream the site was created from (v1 `Site.upstream.framework`), because v1 has no site-level framework. For almost every site the two are the same.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8313
- **Upgrade:** On a WordPress site whose upstream isn't a WordPress upstream, run the search/replace yourself after cloning (e.g. `terminus wp <site>.<env> -- search-replace`).

- **Change:** The error for an uninitialized environment now names the site and environment, e.g. "my-site's test environment cannot be cloned into because it has not been initialized. Please run `env:deploy my-site.test` to initialize it." 4.x printed a literal `{site}` and `my-site => test`.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8313

## `env:deploy`

- **Change:** The "is there anything to deploy?" check compares the v1 commit logs of the environment and its parent, which v1 sorts newest first by commit time (4.x used the order the API returned). If either commit log can't be read, the command now fails with "Could not read the code log of the <env> environment." instead of the legacy API's error.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8313

- **Change:** On a first deploy (which creates the test or live environment), an empty `--note=` now records "Create the <env> environment" in the deploy log, because v1 rejects an empty annotation. 4.x sent the empty note.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8313

## `env:diffstat`

- **Change:** The `status` column is still the git letter (`A`, `M`, `D`), but it is empty for renamed, copied and type-changed files: v1 reports no status for git's `R<score>`, `C<score>` and `T`, which 4.x printed as-is.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8313

## `env:wake`

- **Change:** The environment's platform domain is now built as `<env>-<site>.<dns zone>` (as `env:view` does) instead of being read from the environment's domain list, which v1 doesn't serve. Node.js sites are detected from the framework of the site's upstream (v1 `Site.upstream.framework`).
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8313
