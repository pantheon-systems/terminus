# `backup:*`

## `backup:list` and `backup:restore` skip export entries

- **Change:** Backup catalog entries of the `export` kind (folder `<timestamp>_export`) are no longer listed by `backup:list`, and `backup:restore --file` can't find them. Public API v1 returns only manual and automated backups.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8312

## `backup:list` date

- **Change:** The `date` field (and `expiry`, which is `date` plus the retention period) now comes from the catalog entry's timestamp. 4.x showed the entry's `finish_time` when it had one. The two should agree to within seconds, but scripts that match on exact dates may see small differences.
- **Kind:** output
- **Status:** landed in this PR
- **Ticket:** DEVX-8312

## `backup:automatic:enable` waits for the schedule change

- **Change:** The command now waits for the schedule-change workflow to finish, and fails if it fails. 4.x printed "Backup schedule successfully set." as soon as the workflow was queued.
- **Kind:** behavior
- **Status:** landed in this PR
- **Ticket:** DEVX-8312
