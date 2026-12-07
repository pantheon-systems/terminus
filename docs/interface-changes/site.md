# `site:*`

## `site:list` without tags

- **Change:** `site:list` doesn't show tags (and may not filter by them) until Public API v1 exposes site tags.
- **Kind:** output
- **Status:** planned (waiting on DEVX-8015, DEVX-8029)
- **Ticket:** DEVX-8316

## `site:org:list`

- **Change:** The `org_name` field ("Name") shows the organization's display name (as in the dashboard) instead of its machine name. Public API v1 doesn't expose organization machine names.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8316
- **Upgrade:** Use `org_id` (`--field=org_id`) if a script needs a stable identifier.
