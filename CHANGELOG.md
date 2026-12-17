# Changelog

All notable public changes are documented here. Sandbox Sync follows semantic versioning; before 1.0, minor releases may include protocol or configuration changes.

## 0.3.3 - 2026-12-17

Protocol 16, as in 0.3.2: a 0.3.2 site and a 0.3.3 site still pair and sync. The changes take effect on the sandbox, but install this version on live too: a sync that includes `mu-plugins` copies live's Sandbox Sync to the sandbox, and would put 0.3.2 back.

### Changed

- **Allow Jetpack setup turns Jetpack's offline mode off.** Besides Sandbox Sync's own line in `wp-config.php`, it removes a `JETPACK_DEV_DEBUG` line outside that block, such as the one some site-creation tools write on staging sites. Nothing else removes that line: not a sync, not an install. Where it cannot be removed without changing another line, such as under an `if` without braces, the action says so, leaves the file as it is and opens nothing. The button shows for a Jetpack that is offline though its service is open, as on a sandbox that does not block outbound requests. `wp sandbox-sync allow-connection jetpack` does the same.
- The setup button next to a connection reads **Allow … setup** in place of **Allow … until the next sync**, and says that later syncs keep the connection once it is set up. Before a connection's first sync, its row says that sync erases it, and that later syncs keep it while its box is ticked. The README's **Sandbox connections** section goes through the same stages in order.
- The answer to **Allow … setup** shows in the connection's own row. It was in the notice at the top of the page, out of sight from the button.

### Fixed

- A sync that runs out of disk space says so: "The sandbox ran out of disk space", with what to do next (free space, untick uploads periods, or ask the host for a larger quota). A database that runs out of space says that instead. Both show on the sync page and in `wp sandbox-sync run`.
- A sync with **Block outbound HTTP requests** unticked completes. It used to fail at its last step, with "Outbound HTTP request blocked by Sandbox Sync safety policy", and put the sandbox back as it was. The same goes for `wp sandbox-sync run --no-safety`.

## 0.3.2 - 2026-12-11

Protocol 16, as in 0.3.1. Nothing to do when upgrading: a sandbox keeps the admin email it has at its next sync.

### Changed

- **The sandbox keeps its own admin email.** A sync that replaces the options table no longer overwrites the sandbox's **Administration Email Address** with live's, nor a change of address waiting for its confirmation link. The job log says when the kept address differs from live's. A sandbox cloned from live still starts with live's address: change it once under **Settings → General**.

## 0.3.1 - 2026-12-10

Protocol 16, as in 0.3.0.

### Fixed

- On WP Cloud, the sync page no longer compares the selected files with the shared volume's free space (terabytes) instead of the site's disk quota, which PHP cannot see. It says what the selected files need, and nothing is held back. `wp sandbox-sync run` gives free space as unknown.

## 0.3.0 - 2026-12-09

Protocol 16, as in 0.2.0: a 0.2.0 site and a 0.3.0 site still pair and sync. The free space comparison needs live on 0.3.0 as well, to report the size of the selected files; with an older live it says the size is unknown and does not hold the sync back.

### Added

- **Free space before a sync.** The selected files are compared with free space on the sandbox before a sync starts: one sentence under the Start button on the sync page, every figure in `wp sandbox-sync run`. A sync that cannot fit is refused, with **Start anyway** on the page and `--skip-disk-check` on the command line. The database is not counted.
- **The sync page remembers the last sync's options.** It opens with the options of the last sync started on the page, and says when they are not the defaults, with **Reset to defaults**. A selection of all plugins or uploads stays all, so what live adds later is ticked. The uploads rescan and adopt boxes, and Start anyway, apply to one sync only. `wp sandbox-sync run` neither reads nor changes them.
- **README: bootstrapping a new sandbox,** from a blank site or a clone, and the checks after the first sync.

### Changed

- The uploads picker and `wp help sandbox-sync run` say when to untick uploads periods and when a rescan is needed. The advanced uploads options are described in one sentence each.

### Fixed

- A sync whose worker stops right after the database swap now completes on the next tick, with the safety rules applied. A sync that cannot put the sandbox's earlier tables back keeps the sandbox closed until a sync with the database completes or `wp sandbox-sync restore-earlier-tables` puts them back.
- The secrets rule erases the `_knife_backup` copies that some site-creation tooling leaves on staging clones, and, on a sync that brings live's options, credentials no list names (tokens, secrets, webhook URLs, private keys). A sync without the database leaves the sandbox's own values alone. Exempt an option with the `sandbox_sync_scrub_keep` filter.
- The deactivate-plugins rule also deactivates plugins whose main file is named differently from their folder, such as Publish to Apple News.

## 0.2.0 - 2026-12-08

Protocol 16, as in 0.1.2: a 0.1.2 site and a 0.2.0 site still pair and sync. Two things need live on 0.2.0 as well: a sandbox theme build kept from the first sync, and the start confirmation naming the themes a first sync removes.

The first sync after upgrading a sandbox does two things once. It removes the plugins and themes live does not have, because no earlier sync is recorded yet, and the confirmation names them first. It erases the five sandbox connections below, because a sandbox cloned from live holds live's; set them up again afterwards and later syncs keep them.

### Added

- **Sandbox connections.** A sync keeps the sandbox's own Jetpack, Apple News, newsletter provider, Stripe (test mode only) and Newspack Manager connections, with a tickbox for each, ticked by default, and `--erase-connections=` on the command line. Live's connections never stay: a connection that identifies the same account as live's is erased. A kept connection keeps its plugin active and its service reachable through the outbound HTTP block; only test keys reach the Stripe API. Newspack Manager stays active only on a sandbox that defines its own hub address. **Allow … until the next sync** (`wp sandbox-sync allow-connection`) opens a service to set a connection up. The job log, the end-of-sync notice and the sync history give the outcome for each.
- **Plugins and themes that only the sandbox has are kept,** and a kept plugin that was active stays active. A Newspack branch build installed on the sandbox is kept too. An entry live removes after a sync is still removed.
- **The plugin picker compares versions.** It shows the sandbox version where it differs from live's, marks plugins that are symlinks on the sandbox as kept, and names the sandbox's release channel. The job log, `wp sandbox-sync status`, `wp sandbox-sync history` and the history table carry the counts.

### Changed

- The wp-admin start confirmation is a short notice naming what is replaced; the command-line prompt keeps the detail. "Incremental" is now "Skip unchanged tables and files".
- The safety rules "Delete Jetpack connection data" and "Delete newsletter/ESP config" are replaced by the sandbox connections. `--safety=` still accepts both keys and ignores them.
- The general scrub rule also empties Apple News credentials, the settings of integrations built on Newspack's integrations framework, the Newspack Manager connection, and Stripe's refresh token and webhook data.
- The sync page shows the job panel for a running sync only; finished syncs are in the history.

### Fixed

- The email rule no longer re-activates the plugins the denylist deactivated when Stop Emails is preinstalled.
- The notice at the end of a sync started from the page shows.
- Plugins that share a directory are ticked and unticked together in the picker.
- No request to live follows a redirect.

## 0.1.2 - 2026-11-09

Protocol 16. Both sites must run this release; a mismatch fails closed at the manifest handshake.

### Fixed

- Full table imports no longer fail with `schema_mismatch` on MySQL 8. `SHOW CREATE TABLE` there prints a dbDelta-created text column as `COLLATE x` but prints `CHARACTER SET utf8mb4 COLLATE x` once that statement is executed on the sandbox, so the exact-text comparison rejected every table on the first sync. The structural schema hash now ignores a column charset or collation equal to the table default, and ignores the table name, while a column that really differs still fails closed.
- Row delta for posts and postmeta now works when the sandbox uses a different table prefix. The local schema check hashed `CREATE TABLE \`sb_posts\`` against the manifest hash of `wp_posts`, so every incremental sync silently fell back to a full import of both tables.

### Changed

- The WordPress integration workflow's second sync passes `--audit-uploads`, because its fixture writes files straight into `uploads/` and generation tracking only sees WordPress-managed media by design.

## 0.1.1 - 2026-10-27

Protocol 15. Both sites must run this release; a mismatch fails closed at the manifest handshake.

### Fixed

- Upload and code file names longer than the 100-byte ustar name field (common for long headline-based media names) no longer abort the transfer with `tar_long_path`. The exporter now emits GNU long-name records and both extractors restore the full path; a single path is bounded at 4096 bytes.
- Staged code directories no longer fail SHA-256 validation when the source directory ships no `index.php` of its own (typically `mu-plugins/`): the staging placeholder is discarded before validation instead of being counted as an unexpected file.

## 0.1.0 - 2026-07-15

Initial public release.

### Transfer and recovery

- Authenticated pull-based synchronization for selected WordPress database tables, plugins, must-use plugins, themes, uploads, and approved `wp-config.php` constants.
- One-time pairing keys, per-sandbox revocable bearer credentials, scoped transfer sessions, verified public HTTPS, bounded requests, and cooperative cancellation.
- Fenced background/AJAX/CLI workers with durable jobs, checkpoints, logs, recovery journals, exact job-owned cleanup, and structured errors.
- Symlink-safe filesystem containment, verified tar/range transfers, atomic file installation, staged code activation, and guarded database activation with automatic failure rollback.

### Large-site paths

- Year-streamed first uploads baseline: selected partitions stream directly by year with bounded parallelism, constant target memory, atomic per-file visibility, and early per-partition cursor commits.
- Incremental uploads generations avoid traversing clean historical partitions; dirty partitions metadata-diff in place and hash files while they stream. Manual audit and adopt-existing modes cover out-of-band or interrupted copies.
- Chunked, resumable database import into shadow tables with adaptive batches, keyset paging, schema/chunk/row validation, serialized-aware URL replacement, and one atomic table swap.
- Incremental `posts`/`postmeta` row-delta path that reduces network transfer for small content changes, with automatic fallback to full table import when schemas differ or the delta exceeds its budget.
- Optional CLI-only `mysqldump` to `mysql` streaming path with gzip framing, end-to-end hashing, statement validation, fenced attempt tables, and automatic fallback.

### Policy and operations

- Schema-only and excluded-table policies, including an empty-schema default for `newspack_newsletters_subscription_attempts`.
- Sandbox safety rules for outbound email/HTTP, secrets, risky integrations, search visibility, cron, and selected configuration constants without anonymizing editorial/user data.
- WordPress admin UI and WP-CLI commands for pairing, sync, status, cancellation, cleanup, history, logs, source emergency stop, and safety inspection.
- WordPress 6.9/7.0, PHP 7.4–8.5, MySQL, MariaDB, WP Cloud filesystem behavior, and failure recovery documented in the repository runbooks.
