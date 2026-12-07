# Terminus 5 interface change log

This directory records every user-visible difference between Terminus 4.x and 5.x: commands removed or renamed, options added or removed, output fields that change, and behavior changes. The 5.0 release notes and the 4.x → 5.x upgrade guide are written from it.

`CHANGELOG.md` still lists every release's changes as usual. This log answers a different question: "what do I have to change in my scripts, CI or plugin when I upgrade from 4.x?"

## When to add an entry

Add an entry in the same PR as the change, whenever a 5.x PR changes something a user or plugin author can see compared with 4.x. That includes:

- a command that is removed, renamed or merged into another;
- an option or argument that is added, removed, renamed, or whose default changes;
- an output field that is added, removed, renamed, or whose value or format changes (for example uppercase enums, or ISO 8601 dates instead of Unix timestamps);
- a behavior change, such as a different error, a prompt that appears or disappears, or polling instead of a server-side wait;
- a change to authentication, or to which backend a command calls when that's visible (for example, different permission errors);
- a change that can break plugins, such as changed class names, method signatures or removed classes.

Moving a command to Public API v1 with identical output needs no entry.

## Where entries go

There's one file per command namespace (`env.md` for `env:*`, and so on), plus:

- [`general.md`](general.md) for changes that cut across commands (authentication, PHP and plugin compatibility, global options);
- [`removed.md`](removed.md) for commands that no longer exist in 5.x.

Create the namespace file if it doesn't exist yet. Keeping a file per namespace means PRs for different namespaces don't conflict.

## Entry format

```markdown
## `namespace:command` (or a short title)

- **Change:** What a 4.x user will notice, in one or two sentences.
- **Kind:** removed | renamed | option | output | behavior | auth | plugin | added
- **Status:** planned | landed in #NNNN
- **Ticket:** DEVX-NNNN
- **Upgrade:** What to do about it, if anything (omit if nothing).
```

`planned` entries record changes that are decided or expected but not built yet. Switch them to `landed` in the PR that builds them, or delete them if the plan changes.

## Files

- [general.md](general.md)
- [removed.md](removed.md)
- [plan.md](plan.md)
- [site.md](site.md)
- [org.md](org.md)
- [upstream.md](upstream.md)
- [workflow.md](workflow.md)
