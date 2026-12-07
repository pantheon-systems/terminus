# `multidev:*`

## `multidev:delete`

- **Change:** With `--delete-branch`, the check that skips branch deletion on external VCS (eVCS) sites now reads the site's upstream (`upstream.isEvcs` in Public API v1) instead of the environment's `IS_EVCS_SITE` variable. The warning and behavior are unchanged; a site where the two disagree would now be treated by its upstream.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8314
