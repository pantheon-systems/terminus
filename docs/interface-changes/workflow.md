# `workflow:*`

## `workflow:wait` polls from the client

- **Change:** `workflow:wait` (and `node:builds:wait`) poll Public API v1 from the client instead of relying on a server-side wait. Timing and progress output may differ.
- **Kind:** behavior
- **Status:** planned
- **Ticket:** DEVX-8314
