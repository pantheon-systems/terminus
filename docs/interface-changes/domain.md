# `domain:*`

## `domain:remove`

- **Change:** Removing a domain that isn't on the environment no longer fails with "Could not find a domain identified by ...". Terminus no longer reads the domain list first (Public API v1 has no domain reads yet, DEVX-8142), so the error comes from the API instead, as "Domain remove failed. <site>.<env> => <domain>: ...". It still exits non-zero.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8316
- **Upgrade:** Scripts that match the old "Could not find a domain" text should check the exit code instead.
