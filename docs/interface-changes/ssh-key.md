# `ssh-key:*`

## `ssh-key:list`

- **Change:** The Description column is empty for a key whose public key line doesn't have exactly three space-separated parts. 4.x showed the third part, so a comment with spaces (`ssh-rsa AAAA… my laptop`) was cut to `my`; 5.x shows nothing for it. Keys are listed in fingerprint order.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8315

## `ssh-key:add`

- **Change:** When the API rejects a key, the error text is the Public API's message (with its HTTP status and trace ID) instead of the raw pantheonapi response body. It is still logged as an error with exit code 0, as in 4.x. The ed25519 message rewrite still applies if the backend reports that key type as unknown.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8315

## `ssh-key:remove`

- **Change:** If the delete itself fails, the error is the Public API's message instead of "There was an problem deleting the SSH key." The key ID or colon-separated fingerprint arguments are accepted as before.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8315
