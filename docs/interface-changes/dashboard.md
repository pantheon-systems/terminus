# `dashboard:*`

## `dashboard:view`

- **Change:** With a `<site>` or `<site>.<env>` argument, the site and environment are looked up on the Public API v1. The URLs are unchanged. An unknown or inaccessible site still fails with "Could not locate a site your user may access identified by …", but the text after the colon is now the v1 error, and v1 gives the same answer (403) whether the site doesn't exist or you can't access it.
- **Kind:** behavior
- **Status:** landed in #2968
- **Ticket:** DEVX-8311

## `dashboard:view` with no argument

- **Change:** With no argument, the command no longer logs in first (it makes no API call). If you have never logged in, the error is now "No user ID. Please login via terminus auth:login" rather than "You are not logged in. Run `auth:login` …".
- **Kind:** auth
- **Status:** landed in #2968
- **Ticket:** DEVX-8311
- **Upgrade:** Run `terminus auth:login`, as before.
