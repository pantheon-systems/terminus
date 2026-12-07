# `upstream:*`

## `upstream:list` shows the repository URL

- **Change:** New `repository_url` field in `upstream:list` output.
- **Kind:** added
- **Status:** landed in #2725
- **Ticket:** DEVX-5163

## `upstream:info` no longer finds upstreams by product ID

- **Change:** The `upstream` argument matches an upstream's ID, label or machine name. 4.x also matched its product ID, which Public API v1 doesn't expose.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8316
- **Upgrade:** Pass the upstream's ID or machine name (see `upstream:list`).
