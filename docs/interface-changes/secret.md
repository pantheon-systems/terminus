# `secret:*`

## `secret:site:delete`

- **Change:** `--debug` is still accepted but no longer prints the raw HTTP exchange (it used to turn on Guzzle's debug output).
- **Kind:** option
- **Status:** landed in this PR
- **Ticket:** DEVX-8315
- **Upgrade:** Use `-vvv` to see the Public API requests and responses (credentials redacted).

- **Change:** When the delete fails, the exception text is the Public API's error (with its HTTP status and trace ID) instead of the customer-secrets service's response body. The "An error happened when trying to delete the secret." line is unchanged.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8315
