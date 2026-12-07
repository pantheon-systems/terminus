# `workflow:*`

## `workflow:wait` polls from the client

- **Change:** `workflow:wait` (and `node:builds:wait`) poll Public API v1 from the client instead of relying on a server-side wait. Timing and progress output may differ.
- **Kind:** behavior
- **Status:** planned
- **Ticket:** DEVX-8314

## `workflow:list`, `workflow:info:status`: `started_at` is the creation time

- **Change:** Public API v1 has no workflow start time, so `started_at` ("Started At") shows when the workflow was created, and `time` ("Time Elapsed") counts from creation, so it includes time spent queued. Values are still printed through the configured date format (and as unix timestamps in JSON and other machine formats).
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8314

## `workflow:list`, `workflow:info:status`: workflow types Public API v1 doesn't model

- **Change:** Public API v1 only returns workflows whose type it knows how to describe. Workflows of other types are left out of `workflow:list`, and `workflow:info:status --id=<id>` reports them as not found.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8314

## `workflow:info:status` on a site with no workflows

- **Change:** Without `--id`, a site with no workflows now fails with "No workflows have been run on {site}." instead of a PHP error.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8314
