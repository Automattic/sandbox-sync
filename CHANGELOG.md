# Changelog

All notable public changes are documented here. Sandbox Sync follows semantic versioning; before 1.0, minor releases may include protocol or configuration changes.

## 0.4.3 - 2027-01-01

Protocol 16, as in 0.4.2: a 0.4.2 site and a 0.4.3 site still pair and sync. A reset is refused unless live and the sandbox run the same release, so install 0.4.3 on both, live first: a sync that includes `mu-plugins` copies live's Sandbox Sync to the sandbox, and would put 0.4.2 back. Nothing changes in what a sync does. A sandbox whose flag was ticked and that was still refused a sync needs nothing more than the update: the Sandbox Sync page shows the box ticked once it is reloaded. A page that was open during the update behaves as before until it is reloaded.

### Fixed

- A sandbox whose flag is ticked is no longer refused a sync on a site with a persistent object cache. WordPress keeps a list of the options it found missing, and reads that list before the options table. With a persistent object cache the list is shared by every request, and a request that read it before **This site is a sandbox** was ticked could write its copy back afterwards. The flag was then stored, and the site still answered that it was not a sandbox: **Start sync from live** was refused, `wp sandbox-sync status` showed the flag off, and the box was unticked after a reload. Ticking the box again did not correct it. The start of a sync or of a reset, the Sandbox Sync page, `wp sandbox-sync status`, and the opening of a connection now read the flag from the options table, and correct the list. Ticking or unticking the box corrects it too, before it writes.
- An error in the notice bar is brought into view. The bar is under the page's title, far above **Start sync from live** once live's lists are shown. When the server refused a start, the button went back to its label, and the reason stood in a bar that was off screen. The page now scrolls to the bar when it shows an error and the bar is not on screen. Other notices leave the page where it is.

## 0.4.2 - 2026-12-31

Protocol 16, as in 0.4.1: a 0.4.1 site and a 0.4.2 site still pair and sync. A reset is refused unless live and the sandbox run the same release, so install 0.4.2 on both, live first: a sync that includes `mu-plugins` copies live's Sandbox Sync to the sandbox, and would put 0.4.1 back. Only the Sandbox Sync page changed. A page that was open during the update behaves as before until it is reloaded.

### Changed

- **Start sync from live** opens the confirmation on the first press, however long the page has been open. The page compares the selected files with free space when it opens and after a change to the selection. It used to treat that answer as out of date after about three minutes: a press after that showed a notice asking to press Start again, and nothing else. The page now keeps the answer until the selection changes or a sync ends. A selection that did not fit is compared again on the press, as before. The server still compares again when the sync starts, and that comparison is the one that refuses a sync that cannot fit. A press while a comparison is still running asks to press again, as before.
- The page shows at once that a sync is starting. Once the confirmation is accepted, **Start sync from live** reads **Starting…**, and it is off together with **Reset sandbox from live** until the server answers. Nothing on the page used to change until then, which can take several seconds on a large site. When the sync starts, its progress shows as before. When the start is refused, the button reads **Start sync from live** again and both buttons are back as they were.
- Both buttons are off while a reset is starting too. A sync and a reset no longer start while the start of the other is on its way.

### Fixed

- A start of a sync that gets no answer is no longer shown as a failure. The request may have reached the server, which then starts the sync whether the page shows it or not. The page now says it cannot tell whether the sync started, asks once whether a sync is running, and shows the one that is. A reset already did this.
- A page left open until its session expired says so when a button is pressed, and asks to reload it. It used to show an error of the script, "Cannot read properties of undefined".
- **Start sync from live** and **Reset sandbox from live** stay off while a sync runs when the sandbox flag is unticked and ticked again. They used to turn on until the next progress update, although the server refused a start in any case.

## 0.4.1 - 2026-12-30

Protocol 16, as in 0.4.0: a 0.4.0 site and a 0.4.1 site still pair and sync. A reset is refused unless live and the sandbox run the same release, so install 0.4.1 on both, live first: a sync that includes `mu-plugins` copies live's Sandbox Sync to the sandbox, and would put 0.4.0 back. Reload a Sandbox Sync page that was open during the update before pressing **Reset sandbox from live**.

### Changed

- **Reset sandbox from live** starts on one press. The first press used to show what a reset would change, and a second one started it. The button now opens the confirmation and starts the reset. What the reset changed is in the job log and in the notice at the end. The job log also says how the files of the reset compare with free space, or that they were not compared. A reset that this comparison says does not fit is refused when it starts, with the choice to reset anyway. The command line is unchanged: `wp sandbox-sync run --reset` prints what it would change before its prompt, and `--dry-run` prints it without starting.
- The README and `wp help sandbox-sync run` give WP-CLI's own parameters before the command: `wp --user=<login> sandbox-sync run`. They gave `--user` after it, which a host that sets `WP_CLI_STRICT_ARGS_MODE`, such as WP Cloud, refuses with "unknown --user parameter". No command changed.
- The README is shorter. It keeps what installing the plugin, setting up a sandbox, running a sync and a reset need, and points to `docs/` for the rest. It names the releases page as the place to download the archive. The local development notes moved to [CONTRIBUTING.md](CONTRIBUTING.md).

## 0.4.0 - 2026-12-23

Protocol 16, as in 0.3.3: a 0.3.3 site and a 0.4.0 site still pair and sync. A reset needs 0.4.0 on both sites: it is refused while live runs an earlier release, or another one than the sandbox. Every other sync does what it did in 0.3.3. Install this version on live first, or on both: a sync that includes `mu-plugins` copies live's Sandbox Sync to the sandbox, and would put 0.3.3 back.

### Added

- **Reset sandbox.** One action makes the sandbox match live, plugin and theme versions included: **Reset sandbox from live** on Tools → Sandbox Sync, and `wp sandbox-sync run --reset`. It syncs the database and all four directories with fixed options, and lays out `plugins/` and `themes/` like live's, symlinks included. A link to one of the host's builds is re-pointed to the build live uses, a folder gives way to a link where live has one, a link gives way to live's folder, and a link the sandbox lacks is created. Until now no sync changed a symlink, so a sandbox on another release channel, or with a branch build, stayed different from live.
- A reset keeps the sandbox's own connections, applies the default safety rules, and keeps the plugins and themes only the sandbox has, as any sync does. A connection no earlier sync recorded is erased, as by any sync, and the check names it before the reset starts. Nothing ticked in the sync options applies to it, and `--reset` refuses every other `run` flag but `--yes`, `--dry-run` and `--skip-disk-check`.
- An entry a reset does not change safely is left alone and named with the reason, such as a link that does not point at the host's builds (a development checkout), a folder that is a Git checkout, or a build the sandbox's host does not hold.
- The page checks first: the first press shows what a reset would change, the second starts it. The command line prints the same before its prompt. A reset that would no longer do what was shown is not started.
- A reset that fails or is cancelled puts the links and folders of `plugins/` and `themes/` back. If an entry cannot be put back, the reset says where it is kept, and nothing starts until it is back ([docs/RECOVERY.md](docs/RECOVERY.md)). A clean-up of a reset whose worker stopped is refused until then too, and still lifts the traffic guard that reset held and ends its transfer session: the sandbox is open to visitors again, and the next sync is not refused the guard. On a sandbox left closed by a failed reset that changed links, `wp sandbox-sync restore-earlier-tables` first puts back every directory that reset still holds activated, content and then links, and renames no table while a link, a folder or an entry of the content is not back. A reset that had no link to change is restored like any other sync: its directories keep live's content.
- The sync history gives a reset's counts, such as "Reset: 12 re-pointed, 2 folders to links, 3 left alone", with the entries left alone.

### Changed

- The link above the sync options reads **Use the default options** in place of **Reset to defaults**, so that one thing on the page is called a reset. It does what it did.
- Live's answer to the `plugins` action also says where the top-level links of `plugins/` and `themes/` point. An earlier release on the sandbox does not read it.
- The README and the architecture notes said in two places that `wp sandbox-sync run` changes the options the sync form opens with. It does not, and has not since 0.3.0; both now say so.

### Fixed

- Putting `plugins/`, `mu-plugins/` or `themes/` back after a failed or cancelled sync can be repeated. When the worker was killed after it had put a directory back, or part way through, the job record still said the directory was swapped, and `wp sandbox-sync cleanup` undid the swap a second time: it deleted the sandbox's entries that had just been put back under the names of the ones the sync had brought in. A directory whose rollback copy is gone is now left as it is, and a restore that was cut off is finished from where it stopped: by `cleanup`, by the next slice, or by the next start, also over a job already stored as failed or cancelled. A restore no longer stops at the first entry it cannot remove or cannot move back: it goes on with the others, so the rollback copy holds only what is still to be moved back. It remembers which of the entries the sync brought in it could not remove, and a later run removes those and nothing else: an entry of the sandbox's that is back, put there by the restore or by hand, is never deleted under the name of one of them. It keeps the inode of each such entry, and a later run deletes the folder or file under the name only while it is still that entry: one put there since is left alone, and the refusal goes on naming it until it is out of the way. One case is not covered: a folder or file created right after the named entry was deleted, on a filesystem that gives it the same inode ([docs/RECOVERY.md](docs/RECOVERY.md), Failed activation). A sync whose activation step could not put a directory back itself keeps the record of that directory too, where it used to drop it and leave the rollback copy to no one. A start is refused (`rollback_incomplete`) while a rollback copy still holds an entry, or a directory still holds an entry the sync brought in and could not remove; the refusal names each rollback copy, the entries in the way and what to do, and the job log says `ROLLBACK OF <dir>/ INCOMPLETE` once, not on every refused start. A link that holds the name of an entry waiting in a rollback copy now counts as in the way: the restore used to delete the copy's entry for it, and the sandbox's own folder was gone. A sync with no database swap whose worker was killed in that restore is no longer run forward from its last step, which ended it as done and deleted the rollback copies: the next slice ends it as failed or cancelled. That holds when the restore that was cut off was `cleanup`'s own: `cleanup` now stores a job that still read as running as failed before it puts anything back, so no slice resumes it and the next `cleanup` or start is not refused for half an hour. A sync whose step had failed, and whose worker was killed in that restore, ends as failed with the error of that step: also when Cancel is pressed before the next slice, and when a start takes it over, which used to report it as cancelled with no error or as abandoned. A start or a `cleanup` asked for on the sync page is no longer ended part way through a restore by the time limit of its request or by the browser leaving. A start ended that way kept its lease, and every start and clean-up was refused for up to 15 minutes. A sync with no database swap whose worker was killed while its last step deleted the rollback copies is no longer rolled back from what was left of them by a cancel, `cleanup` or the next start, which lost the entries already deleted: that step stores that the sync is final before it deletes anything, and the sync is then completed as done. A worker that stalled past its lease now stops when it wakes up; it could remove what another worker had put back, and write its own record over a new job's. That holds for a worker that waited minutes for live to close the transfer session, and for one whose step failed after another worker had taken its job: each asks the database whether the lease is still its own, and no longer lifts the email and request blocks of a sync started meanwhile, adds a second entry to the sync history, or marks the other worker's sync as being rolled back. It holds too for a worker whose step went through once live answered: it stored that step over the record of the sync, which read as running again when another worker had completed it. The next poll, or `wp sandbox-sync run` itself, then ran its last steps a second time and ended it as failed, and after a reset every start and clean-up was refused over entries that were all in place. `wp sandbox-sync run` reads the job again before each of its slices, so it goes on from where another worker left it. A restore that was interrupted under 0.3.3 or earlier is not covered: finish it by hand from the `.sandbox-sync-bak-*` directory, not with `cleanup` or a start after the update ([docs/RECOVERY.md](docs/RECOVERY.md), Failed activation).
- Cancel no longer writes an earlier copy of the job over what a worker stored while Cancel waited for live to answer, for up to five seconds. A sync that a worker had cancelled and rolled back in that time was stored as running again, and the next poll ran its remaining steps and ended it as done. Cancel also reaches a sync run from the command line: `wp sandbox-sync run` read whether a cancellation was asked for at its first checkpoint, went on answering from that, and ran to the end whatever was pressed since.
- Two starts at the same moment no longer both create a sync: the one that waited for the other is refused with "A sync is already running". It used to go by the "no sync" it had read before the other start created its own. `wp sandbox-sync cleanup` no longer deletes the record of a sync that was started after cleanup had looked for a running one, or while it waited for live: it answers that a sync is running, or to retry shortly, and removes nothing of that sync.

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
