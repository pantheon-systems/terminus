# AGENTS.md

This is the Terminus 5 development branch (`5.x`). Commands are being ported from the legacy API to Public API v1, following the pattern in `src/PublicApi/` and the ported `lock:*` commands (`src/Commands/Lock/`).

## Keep the interface change log up to date

Any change that is user-visible compared with Terminus 4.x must add an entry to the right file in [`docs/interface-changes/`](docs/interface-changes/) **in the same PR**. That includes:

- commands removed, renamed or merged;
- options and arguments added, removed or renamed, or with a changed default;
- output fields added, removed or renamed, or with a changed value or format;
- behavior changes (different errors, prompts, polling), authentication changes, and anything that can break plugins.

Moving a command to Public API v1 with identical output needs no entry.

Entries go in the file for the command's namespace (`site.md` for `site:*`), in `general.md` for cross-cutting changes, or in `removed.md` for commands that no longer exist. Create the namespace file if it's missing. The format is defined in [`docs/interface-changes/README.md`](docs/interface-changes/README.md); don't invent another. [`CONTRIBUTING.md`](CONTRIBUTING.md) asks for the same thing.

## Checks

- Unit tests and PHPStan: `composer test:unit`
- Code style: `composer cs` (autofix with `composer code:fix`)
- After adding or renaming a command: `composer code:new-command`
- Functional tests need a built PHAR and a `.env`; see [`CONTRIBUTING.md`](CONTRIBUTING.md).
