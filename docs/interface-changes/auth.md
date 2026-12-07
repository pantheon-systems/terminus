# `auth:*`

## `auth:whoami`

- **Change:** "Logged in" now means a saved token can be selected and the Public API accepts it, instead of "the cached pantheonapi session hasn't expired". So `whoami` shows the user when the session has expired but the saved token is still valid (4.x printed "You are not logged in."). With several saved tokens and no `user` config value, it prints "You are not logged in." even if a session is cached, because no single token can be picked.
- **Kind:** auth
- **Status:** landed in this PR
- **Ticket:** DEVX-8315

- **Change:** When a saved token exists but the Public API rejects it (HTTP 401: for example a machine token, or a revoked or expired personal access token), `whoami` prints "You are not logged in." followed by a warning with the API's error. It still exits 0, as 4.x did when not logged in.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8315
- **Upgrade:** Log in again with a personal access token.
