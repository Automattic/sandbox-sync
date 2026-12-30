# Architecture

Sandbox Sync is a WordPress must-use plugin installed on both a live (source) site and one or more sandboxes. The sandbox pulls selected database tables and `wp-content` directories over authenticated HTTPS. Database/code changes stage before guarded activation; uploads update in place with bounded failure recovery.

Protocol version: `SANDBOX_SYNC_PROTOCOL` (currently 16). Product version: `SANDBOX_SYNC_VERSION` (currently 0.4.1).

Related docs: [COMPATIBILITY](COMPATIBILITY.md) · [THREAT-MODEL](THREAT-MODEL.md) · [RECOVERY](RECOVERY.md) · [SECURITY](../SECURITY.md)

---

## Repository layout

```
mu-plugin/
  sandbox-sync.php                 Loader (symlink this into wp-content/mu-plugins/)
  sandbox-sync/
    class-auth.php                 Pairing, bearer tokens, sandbox flag, source registry
    class-source-endpoints.php     Live HTTP API (?sandbox_sync=…) at mu-plugin load time
    class-source-state.php         Durable transfer-session / abort state on the source
    class-client.php               Sandbox HTTP client (sessions, manifests, streams)
    class-disk-space.php           Selected files vs free space, before a sync starts
    class-sync-runner.php          Job planner + slice executor (uses the three traits)
    trait-sync-runner-database.php Table import, shell fast path, search-replace, swap
    trait-sync-runner-files.php    Code/uploads planning, transfer, activation, rollback
    trait-sync-runner-reset.php    A reset: its options, check, link steps, rollback, report
    class-job.php                  Persistent job record, lease, log, history helpers
    class-files.php                Manifests, diffs, installs, symlink discovery
    class-plugin-compare.php       Sandbox vs live plugin versions, kept symlinks, release channel
    class-reset-layout.php         What a reset changes among the links of plugins/ and themes/, and the renames
    class-uploads-state.php        Per-partition uploads cursor + generation journal
    class-db-exporter.php          Chunked SQL export (source)
    class-table-delta.php          Posts/postmeta index planning + delta application
    class-db-shell.php             Opt-in mysqldump → mysql stream path
    class-db-shell-dump-reader.php Sandbox-side stream integrity for the shell path
    class-search-replace.php       Serialized-aware URL rewrite on shadow tables
    class-safety.php               Post-swap keep/omit rules + activation traffic guard
    class-connections.php          The sandbox's own connections: what a sync keeps, erases, spares and opens
    class-remembered-options.php   Options of the last sync, which the sync form opens with
    class-tar-*.php                Pure-PHP tar export / extract / stream extract
    class-admin-page.php           Tools → Sandbox Sync UI + AJAX controller
    class-cli.php                  WP-CLI commands
    class-env.php / class-error-info.php
scripts/                           Local install, seed, pair, reset, release
fixtures/                          Seed content and the fixtures of the integration workflow
tests/                             Dependency-free PHP test suite, and the admin page script test
docs/                              Compatibility, threat model, recovery, this file
```

Both roles share one codebase. The loader always registers source endpoints, the admin screen, safety hooks, and the cron worker; behavior branches on whether the site holds a connection (sandbox) or paired tokens (source).

---

## Design decisions

These are the choices the codebase commits to today.

### Pull model, live never paused

The sandbox initiates every transfer. The live site keeps serving traffic; exports are best-effort snapshots per table/file, not a frozen consistent cut. Opening-count vs delivered-row drift (and the post-import live comparison) is informational, not a job failure. Transfer integrity still requires that every committed row lands in the shadow (`imported === transferred`).

### One mu-plugin, two roles

Pairing and sync share the same install so protocol, safety, and version stay aligned. A site may be source, sandbox, or (after revoke/disconnect) neither. Multi-sandbox is supported: each sandbox has its own bearer and transfer session.

### Direction guardrails before mutation

1. An admin must explicitly mark the site as a sandbox.
2. A site that still has paired sandboxes refuses to be overwritten.
3. The start confirmation says what will be replaced, and the self-URL check refuses a site syncing onto itself. In the UI it is a short notice: what is replaced, a first sync's removals, and a warning when no safety rule applies. Everything else is on the form behind it. The CLI prompt has no form to point at and lists what the chosen mode replaces, skips and keeps. A reset has sentences of its own in `Start_Confirmation::strings()`, under the same wording contract: `reset_question` and `reset_notice` for the page, which take no list because a reset has no selection, and for the CLI `reset_intro` in place of the opening line and `reset_layout`, the list item for what a reset does on top of a sync.
4. The selected files are compared with free disk space before anything starts (below). A sync that cannot fit is refused by the start request itself, and before that on the page and before the CLI prompt, unless the person chooses to start anyway (Start anyway on the page, `--skip-disk-check` on the command line). A reset is compared with the options it runs with, and its refusal offers Reset anyway.

### Free disk space is compared before a sync starts

The per-directory checks in the files step run once the job is going, and the four file plans run first, so on a sandbox with less disk than live's uploads they used to fail after the earlier directories had been planned and fetched. `Disk_Space` compares the selection with free space first. `Sync_Runner::start_job()` refuses a start that cannot fit, so the rule holds for every entry point; `skip_disk_check` in the options is the person's choice to start anyway (the page's Start anyway button, the CLI's `--skip-disk-check`). A running sync is refused before the comparison, without counting. The admin page runs the same comparison ahead, when it opens and shortly after the selection changes (not while a sync runs or Start is off), so that Start can open the confirmation at once; a refusal is not replayed: Start asks the server again. Start anyway reads the form again, as Start does. The CLI runs it before its prompt and in a dry run.

- **What live reports.** The bearer-only `sizes` action, outside any transfer session like the plugins and uploads layout listings, stat only: code per top-level entry with the names live holds as symlinks, and uploads per partition (the part of "other" in each year folder given apart) with live's generations and `source_id`. The sandbox sends the generations it synced for partitions it has not changed since, and live does not count a partition still at that generation. One count runs at a time (a state file next to the transfer files; a second request gets 429 `sizes_busy`, and the sandbox asks once more after five seconds), the emergency stop marks it cancelled and the walk ends within a second (409 `sizes_stopped`), and counting stops after 20 seconds with the answer marked incomplete. A release without the action answers "Unknown action"; the size is then unknown and nothing is refused, so no protocol change was needed.
- **What is compared.** `Disk_Space::assess()` walks the selected directories in the job's order and keeps, for each check the files step will make, the free space it will want at that point, counting the stages earlier directories leave, as lower bounds: a sync that would fit is never refused, and a result that fits is worded as an estimate ("Free space looks sufficient … The sync checks again as it copies."), never "Enough space". Code: the job's two checks apart. The clone of the staged entries plus `Disk_Space::MARGIN`, when the job clones (incremental, `plugins/`, or a symlink in the staged entries, as `Files::symlink_paths()` finds it); the staged entries come from `Sync_Runner::set_aside_plan()`, which the job uses too. Then, per live entry, live's size plus what is fetched (what the entry grew by, all of it in a full sync or when it is not staged), plus the margin: the stage after the job's deletions and twice the fetch hold at least that. A same-size change is not seen. A directory with nothing certainly fetched or deleted is assumed up to date and its stage gone before the next. Uploads on the fast path: the partitions `step_uploads_plan_fast()` would take (never synced, generation moved on either side, or a rescan) by what they grow, without margin, since that path has no check of its own. Uploads otherwise: the in-place check, fetched bytes plus download batches plus margin, with a file in a year folder counted with that year as `file_in_scope()` selects it. The files step reads the same `MARGIN` and `batch_headroom()`. With `uploads/` on its own filesystem, uploads growth is compared there.
- **When a figure is incomplete.** A count live or the sandbox cut short is a minimum. It refuses when even that does not fit; otherwise the result is `unknown`, the figures say "at least" and that the check is incomplete. Unknown free space, or no figures from live, refuses nothing.
- **Kept briefly.** Live's answer for one request is kept on the sandbox for three minutes (a transient keyed by the request and the last report, so a sync that ended starts a new count). Free space and the sandbox's own files are read on every comparison. The page's check, the start request and the CLI's start reuse live's answer.
- **Not compared.** The database (see [COMPATIBILITY](COMPATIBILITY.md#database-capacity)), files live adds during the run, replaced uploads, the uploads quarantine and the job's own working files. Before a reset, also a folder of live's that takes the place of a sandbox link: the comparison runs on the reset's options and knows nothing of its link rules. The per-directory checks still stop a sync that runs out of space part-way.
- **Hidden quotas.** On WP Cloud (`ATOMIC_SITE_ID` defined) each site has a disk quota PHP cannot see, and `disk_free_space()` reports the shared volume. `Disk_Space::quota_hidden()` then makes free space unknown: the result is `unknown`, the need is still said, and nothing is refused. The `sandbox_sync_disk_quota_hidden` filter overrides the detection.
- **Testing.** `SANDBOX_SYNC_TEST_FREE_SPACE` (a positive number of bytes, in `wp-config.php`) replaces the measured free space in this comparison only, and the figures say it is simulated.

### Job = durable step queue + fenced lease

Every sync is a `Job` option: ordered steps, heartbeat, append-only log, and a renewable owner/job fencing lease. AJAX ticks and `sandbox_sync_process_job` cron share `process_slice()`; only one holder mutates. What a process remembers about the lease (`Job::holds_slice_lock()`) is not a test of it: a lease can be taken while its holder is stalled. Before a write that follows a rollback or a call that can outlast the lease, the worker renews it (`Job::renew_slice_lock()`), which reads the lease row from the table and not from the option cache of the process, and the worker writes nothing more when the renewal fails. A read of the job record whose answer decides a write goes to the table too (`Job::get_fresh()`): WordPress answers `get_option()` from a cache each process keeps, so a second read in the same request repeats the first, "no job" included. `start_job()` repeats its running test this way under the start lock, and `cleanup()` reads the job again once it holds the lease. `process_slice()` reads it that way before and after it takes the lease: `wp sandbox-sync run` asks for one slice after another in one process, and another worker may have run the job, or ended it, in between. It renews the lease after the session upkeep and after every step, whether the step went through or failed, before it stores anything of it. Cancellation is cooperative at checkpoints: `cancel_job()` stores the request in an option of its own, tells live, then reads the job record again and adds only its mark and its log line to it, and nothing to a job that has ended meanwhile. A worker reads that option from the table at each checkpoint (`Job::is_cancel_requested()`), not from its option cache: the request is stored by another process, and a worker that runs for the whole sync (`wp sandbox-sync run`) read it as missing at its first checkpoint. Cleanup may delete only resources registered to that job.

### Stage database/code; update uploads in place

- **Database:** import into `ssx_*` shadows → URL search-replace → one `RENAME TABLE` swap under the activation guard → safety rules → finalize drops `ssxbak_*` backups. Right before the rename the job, with its swap record, is written into the incoming options table too: a worker that dies after the rename leaves the next one only that table, and the record is what lets it carry on or roll back. A failure that cannot put the earlier tables back keeps the guard, the email and request blocks, and the working tables, and records them in `sandbox_sync_left_swapped`; only a sync with the database may then start, and it takes the guard over ([RECOVERY](RECOVERY.md)).
- **plugins / mu-plugins / themes:** build a same-filesystem stage (sibling under `wp-content/`), SHA-256 validate against a second source manifest, then activate. On hosts that forbid renaming those directories (WP Cloud: `EPERM` on the directory inode), activation evacuates and promotes top-level children; protected symlinks stay in place. Rollback reverses the same mapping.
- **uploads:** in-place install with quarantine for deletions (no full tree clone). First baseline streams by year; a per-partition cursor commits finished years early so a later failure does not redo them. Incremental mode uses generation journals; `--adopt-uploads` metadata-diffs an existing tree instead of clearing it.

### Transfer session scoped to the job

Each job opens a bearer-bound source grant limited to the selected tables/dirs/plugins/uploads/constants. The idle lease slides on activity, accepts keepalives during local-only work, and can be reconstructed with the same job id and exact scope after a dormant-worker gap.

### Symlinks are sacred

A sync never follows a symlink, exports it as its target, overwrites it or deletes it. Dev checkouts and the sandbox-sync loader itself can live as symlinks without being wiped.

A reset is the one exception, and a narrow one (below). It changes a top-level link of `plugins/` or `themes/` only when that link is one the host made to its own builds of the entry, and it replaces it only with another such link or with live's folder. Every other link is as untouchable for a reset as for a sync. The swap helpers, the stage and the tar classes have no reset branch: they still step around every link.

### Sandbox-only plugins and themes survive a sync

A top-level entry of `plugins/` or `themes/` that is neither in live's manifest nor in the record of what the last sync wrote there was installed on the sandbox, so the sync keeps it. An entry in the record that live no longer has was removed on live, and is removed on the sandbox too.

- **Left in place.** The plan step decides the kept set once per directory and stores it on the job (`kept_plugins`, `kept_themes`). Entries the sync leaves alone (kept ones, the protected plugin, and plugins a selection leaves out) are never copied into the stage, hashed, or moved. The content swap steps around them as it steps around symlinks, and so does a rollback, so work done in them while a long sync runs is still there afterwards. An entry that appears after the plan was made stays too, unless live delivers one of that name. The plan never judged such an entry, so its activation is not carried: a plugin activated between the plan and the database swap is inactive afterwards.
- **Rollback.** Before the swap, the job notes which entries it is about to promote (`promoted` in the directory's work state, next to `left`). A rollback removes those and puts back what the swap moved away, nothing else. An entry that appears between the swap and a later failure therefore stays, unless the rollback restores one of that name. A swap that fails halfway is undone the same way. So is a swap the worker did not live to finish: the job notes `swap_started` before the first move, and a resumed job or a rollback that still finds it puts the previous entries back, working out from the stage which ones had been replaced. The resumed job then fails with a request to run the sync again, because the stage is no longer whole. The undo can be run again, wherever an earlier run stopped. A directory whose rollback copy is gone, and whose state names no entry still to remove, is left as it is: nothing is removed from it. The removal goes on past an entry it cannot delete. Between removing what the swap brought in and moving the rollback copy back, the job stores `swap_cleared` in the directory's work state, and in the same write `swap_leftover`: each name the removal could not delete, with its `kind`, `both` when the rollback copy held an entry of that name at that moment and `only` when it did not, and `ino`, the inode of the entry itself (`lstat()`, so a link is not followed). From then on an undo deletes no name that is not in that map, and under a name in it only the entry with that inode. For a `both` name it deletes the directory's entry only while the copy still holds one of that name: once the copy's entry has been moved back, by the undo or by hand, the entry in the directory is the sandbox's and is left alone. An `only` name is deleted again while it is in the directory. An entry with another inode was put under the name since, also under a name whose entry an undo deleted before it was killed with the map not yet stored: it is left where it is, the rollback of the directory stays unfinished, and the refusal names it as in the way (`both`) or as not removed (`only`). A map that holds the kind alone under a name is read as inode 0, under which nothing is deleted. The inode is the identity because it survives what the times of a folder do not: being emptied in part, and having its permissions corrected. It is not proof: a filesystem that gives the inode of a deleted entry to the next one created (ext4 does) makes an entry created right after the noted one was deleted read as the same, and the undo deletes it; the recovery guide says to rename or move a named entry away instead of deleting it first. The move back also goes on past an entry it cannot move, and reports every entry still in the copy in one error; the forward swap still stops at its first failure. A link that holds the name of an entry of the copy is in its way like any other entry: the swap drops a staged stand-in for a link, and the move back drops nothing, because what the copy holds exists nowhere else. The rollback of a directory is over when its copy is empty and no `only` name is left in the directory (`rollback_unfinished()`). Until then the directory keeps its work state in the job, in `working_dirs` and `rollback_incomplete`, whether the undo ran in the rollback of the job or in the activation step itself (a swap that failed and could not undo itself, or the replay of one that was cut off), and `start_job()` is refused with `rollback_incomplete`. The refusal and the error of that step name the rollback copy, the entries in the way and the entries not removed (`rollback_remainder_text()`). For an entry in the way in `mu-plugins/` the text does not say to rename or remove it: a loader there may require that folder on every request, as this plugin's does, so it says to put the copy's entry in its place by hand. The job log says `ROLLBACK OF <dir>/ INCOMPLETE` when a directory first is, and again only when its message changes (`incomplete_said` in the work state), so a start that is refused again adds no line; it says so once more when the directory is back. The stage of a swap that was cut off is kept until `swap_cleared` is stored, because it is what says which entries that swap had brought in. A sync with no database swap is stored as failed or cancelled only after this rollback, so the worker first patches `rolling_back` into the stored record, which still reads as running; `process_slice()` ends a job that carries it the way that worker was ending it, and runs no step. A note for a failed step carries the error of that step, and the job ends as failed with it, also when a cancel was requested since; the takeover in `start_job()` keeps that error in place of "abandoned". The rollback renews its lease before each directory and each entry it removes, and the stored heartbeat with it; a worker whose lease is another's by then stops, and the failure, cancel, cleanup and start paths write nothing more for the job. Those paths renew the lease themselves as well: the failure and cancel paths before they put the database back and before they patch `rolling_back`, each of the four after the directories are back and after live has answered the end of the transfer session, and `cleanup()` once more before it deletes the job record. `cleanup()` stores a job that still reads as running as failed before it rolls anything back, as the takeover in `start_job()` does, so a clean-up that is killed leaves no running record. `start_job()` and `cleanup()` lift the time limit of their request and ignore a client abort, as `process_slice()` does: either can run this rollback inside a page request, under the lease. `process_slice()` also runs no step of a running job one of whose directories carries `swap_cleared`: it ends it as failed (`rollback_cut_off`), which finishes the rollback. The finalize step keeps the rollback copy of a directory that carries `swap_cleared`.
- **Final.** The finalize step stores `files_final` in the job record once the synced records are committed, before it deletes the first rollback copy or side directory. A sync with no database swap has nothing else that says it is final, and a worker killed in that deletion leaves copies that no longer hold every entry. From that save on, `sync_is_final()` holds as it does for a database swap that is `finalized`, and no path rolls the job back: a cancel, a failed step, `cleanup()` and a start complete it (`complete_finished_sync()`), `rollback_file_dirs()` puts nothing back, and a reset has its links made final instead of undone.
- **Record.** `sandbox_sync_synced_plugins` and `sandbox_sync_synced_themes` are written by the finalize step, never earlier: a failed or cancelled sync rolls its files back and must leave the record as it was. A per-plugin selection updates the selected entries only. Names the sandbox holds as symlinks never enter the record, because a sync does not write them. The record lives in the sandbox database, so replacing that database outside a sync loses it and the next sync starts without one.
- **No record yet.** On the first sync after upgrading, nothing tells a local install from an entry live removed. Everything already in the directory therefore counts as synced, and the sync removes what live does not have, as before. A first sync limited to a per-plugin selection is the exception: it cannot speak for the plugins it leaves out, so those live does not have are kept, by that sync and by later ones, and only what live has is recorded. The wp-admin confirmation and `wp sandbox-sync run` name the entries this removes before the sync starts. Until live has answered, and where its directory cannot be listed, they say that any sandbox-only entries go, without names. The exception is an entry live runs as a symlink. Live reports the top-level layout of both directories with the `plugins` action, a symlink never travels, and a real directory of that name on the sandbox is therefore a local build. This keeps a Newspack Manager branch build from the first sync.
- **Stale record.** The same test overrides the record: a recorded name that live now runs as a symlink counts as a local build and is kept. A copy synced before live moved the package to a symlink is kept by the same rule, as it is, since the two cannot be told apart by name.
- **Older live release.** A live site whose release predates the layout report describes its plugins only. Symlinked plugins are still recognised through the per-plugin `symlink` flag, a theme build gets no first-sync exception, and the job log says so. Before a first sync, the confirmation cannot name the themes that go, and says that instead of listing none.
- **Activation.** Entries of the sandbox's `active_plugins` that belong to kept plugins are appended to the imported row before the swap. A sync that leaves `plugins/` alone decides the same set from live's reported layout when it refreshes the manifest, so a database-only sync and a full one agree. It asks only when the answer can change something: the swap replaces the options table, and the sandbox holds a plugin that could be its own. If live answers that request with an error and an earlier sync is recorded, the sync goes on and the sandbox's record alone decides, so plugins no sync has recorded stay active; the job log says that live's layout was not read. With no record yet the sync stops instead: live's layout is then the only way to recognise a branch build, and going on would deactivate it. A request that gets no answer stops the sync, like any other. The file sync is stricter and stops in both cases, before it stages anything: there the answer guards a branch build against deletion. Nothing else is carried: a kept plugin's options come from live and its activation routine does not run again, and the active theme is always live's, because its mods and menu assignments point at rows the swap replaces.
- **Under a reset.** The rules above hold, with two changes for the entries a reset has an operation for. A folder that becomes a link is no candidate to keep: it is not set aside, not left in place, and its activation is not carried, since the link takes its name. A link that gives way to live's folder leaves the sandbox's link names, so live's files under that name are in scope, fetched whole and recorded as synced. A plugin or theme only the sandbox has is kept as by any sync, and with no record yet a reset removes it as a first full sync does.

### A reset lays out plugins and themes like live's

A sync leaves links alone, so a sandbox on another release channel, or with a branch build, never matches live. A reset is a full sync that also changes those entries. It is built as a separate pass around the content swap, with a journal of its own, so that the swap helpers stay as they are and one predicate tells the two kinds of job apart.

- **One marker.** `start_job()` with `$via === 'reset'` replaces the options it is given with `Sync_Runner::options_for_reset()` and stores `reset => true` and `reset_expected` with the job's first save. The marker is no option: `clean_options()` builds a fresh array, so nothing a request posts can set it. Every reset branch is behind that marker or a `reset_links` journal, and a job without either takes none of them.
- **Fixed options.** Every table, all four directories, every plugin, all uploads, unchanged tables and files skipped, `Safety::default_keys()`, `Connections::keys()`, no replicated constant, no rescan or adopt. The remembered form is not read: it is a record of the page alone, could hold no safety rule, and could erase a connection a reset is meant to keep. Keeping every connection is what a reset asks for, and `Connections::decide()` still erases one no earlier sync recorded: on the command line `reset_preview()` names those before the prompt, and its fingerprint covers them; the page names nothing before the start, and the job log says which were erased. `start_job()` reads two values of the request and no other, `fingerprint` and `skip_disk_check`. A reset is not remembered.
- **What live reports.** The `plugins` action adds `reset_layout` beside `plugins` and `tops`: live's release and, per directory, every top-level link with its `readlink()` text. It is built apart from the rest and left out when a directory cannot be listed or a link cannot be read, so the answer a sync reads is the same with or without it. The sandbox cannot tell that answer from an earlier release's, so its refusal (`reset_needs_newer_live`) and the next step name both causes. No protocol change. `Reset_Layout::read_live()` uses the answer whole or not at all: the same release as the sandbox, strings of at most 255 bytes, at most 2000 links per directory, and exactly the links `tops` names.
- **Managed links.** A managed link has the text `../../../wordpress/<plugins|themes>/<name>/<segment>`, with a segment of `latest`, `alpha`, `canary`, `previous` or a version. From the name and the text live sent, the sandbox takes a name and a segment. It checks both, writes the text itself, and requires the build to be a directory on its own host, so live can choose among builds the host holds for that name and nothing else. A `<name>--symlink` link is the backup of `<name>`, read with that name, and never an entry of its own.
- **Decisions.** `Reset_Layout::decide_dir()` is pure. Per name it gives an operation (`relink`, `folder_to_link`, `link_to_folder`, `create_link`, with `remove_backup` for a backup link that would misreport the sandbox) or the reason the entry is left alone; the README has the table and the reasons. An entry left alone gets no operation and is handled as a sync handles it. The protected plugin gets neither. `fingerprint()` hashes a directory's operations.
- **Checked again at every stage.** The lines before the CLI prompt, the start and each directory's plan step each decide afresh, from live's answer and the disk as they are then. A start from the command line is refused when its fingerprint is not the one of the lines it printed, and the plan when it is not the one the start recorded. The activation step reads every entry and parked link again and asks live once more: an entry, a parked link, a build or an answer of live's that is not as planned stops it, and so does a `.git` that appeared in a folder a link is to replace. Each fails with `reset_layout_changed` before anything moved.
- **Side directories.** Each directory has two, flat and beside it: `wp-content/.sandbox-sync-links-<job>-<dir>-new` for the links about to go in, and `-old` for what was moved out. They sit at the depth of the entries, so a relative link parked there resolves to the same build.
- **Rename only.** Every `symlink()` happens at the plan, into a side directory. Applying and undoing only call `rename()`, so a full disk cannot strand a rollback half way. The table is in the header of `class-reset-layout.php`.
- **State read from three paths.** Where an operation stands is read from the directory and both side directories, never from the directory alone: someone else may have given an entry the very link a reset was going to. A folder that becomes a link has one middle state, between its two renames, which applying finishes and undoing restores. An entry in no known state is not touched.
- **Plan.** After `plan_set_aside()`, `plan_reset_layout()` decides and edits the plan (`Reset_Layout::edit_plan()`): no entry with an operation is staged or cloned. After `plan_kept_entries()`, `settle_reset_layout()` checks the operations against live's file manifest (a name live reported as a link must deliver no file; a folder must deliver some, or the link stays and is reported), stores the journal with a checkpoint, then parks the links. The journal is stored first, so a job never holds parked links it has no record of. A directory with nothing to change gets no journal and no side directory.
- **Activation.** `apply_reset_links()` runs before the content swap, or in place of "skipped" for a directory whose files already matched. It saves the journal as `applying` before the first rename and `applied` after the last. The swap then runs as for any sync: it steps around the new links, and the name of a link that gave way is free for live's folder.
- **Rollback.** `rollback_file_dirs()` puts the content back, then calls `rollback_reset_links()`: in that order a folder the sync brought in is gone before the link it replaced returns. The undo reads the disk, not the stored state alone, because a database rollback brings back the job as it was stored before the swap. When an entry cannot be put back, the side directories stay, the log names them, and the directory joins `rollback_incomplete`.
- **A stopped reset.** The journal is the only account of which entries were moved. `start_job()` first finishes the content rollback of any failed or cancelled record that still lists working directories, a reset or not (`finish_file_rollback()`), and is refused with `rollback_incomplete` while a rollback copy holds an entry, or a directory an entry the sync brought in and could not remove. Then, before `start_job()` replaces a job record, before `cleanup()` removes one, and before `restore_earlier_tables()` renames a table, `undo_abandoned_reset()` puts the entries back; when it cannot, the start, the cleanup or the restore is refused with `reset_restore_incomplete` and the record stays ([RECOVERY](RECOVERY.md#a-reset-that-could-not-put-an-entry-back)). It also runs the content rollback again for a directory whose state says an earlier rollback could not put it back whole, and while such a directory is left (`rollback_unfinished()`) the restore is refused with `rollback_incomplete` before any rename, and so is `cleanup()` before it removes the record. A `cleanup()` that is refused for either code first does for that record what the takeover in `start_job()` does for a job that stopped (`open_after_refused_cleanup()`): it ends the transfer session, renews its lease after that call, and, unless a failed sync left the sandbox closed, ends the activation guard and stores `activation_guard_active` as false. `cleanup()` has stored the record as failed by then, so no start takes it over. A `cleanup()` that is stopped after that save leaves the guard with a record that reads as failed: `start_job()` ends the activation guard of a failed or cancelled record it finds, unless the sandbox is kept closed or the record does not say that the database is back, also when that start is refused. When the lease is another worker's after the call to live, it answers `cleanup_busy` and leaves the guard and the record alone. The restore brings back the options table of before the swap, whose job row knows of no content swap; so every directory the row in place lists as activated is put back first, content and then links from the same record, whatever status that row stores. A reset that had no link to change holds no journal, and none of the three does this for it.
- **Finalize.** After `commit_synced_records()` the job stores `files_final`, and `finalize_reset_links()` then deletes the side directories, and with them what the reset replaced. That save is the point of no return: a reset that stops after it is completed, and its links are never undone from side directories that may be half deleted. A link inside a parked folder is removed as a link, and nothing is deleted through it.
- **Journal.** `$job['reset_links'][<dir>]` holds the state (`planned`, `applying`, `applied`, `undone`, `final`), the release that wrote it, the three paths, the operations and the entries left alone (at most 50). `Reset_Layout` does not act on a journal another release wrote, or on one whose paths are not a `plugins` or `themes` directory and the two side directories beside it.
- **Same release on both sites.** A full sync copies live's `mu-plugins/`, so the later steps of a reset, and its rollback, can run live's copy of this code. It has to be the same code that wrote the journal.
- **Page and CLI.** The page shows nothing of a reset beforehand: one press opens the confirmation, and `reset_start` is posted with the Reset anyway choice and nothing else. The job log and the notice at the end say what the reset changed. The log also holds the sentence on free space (`Disk_Space::page_line()`), because a comparison that could not be made refuses nothing. A start whose answer never reaches the page is not shown as failed: the server may have started the reset, so the page says it cannot tell, asks `job_status` once, and shows a job that is running. `wp sandbox-sync run --reset` prints `reset_preview()` before its prompt and hands its fingerprint to the same `start_job()`. Any other `run` flag with `--reset` is refused before live is contacted.
- **Report.** `reset_summary()` gives the report and the history the counts, the entries left alone and, for a reset that stopped, whether the layout is back. In `Plugin_Compare::describe()` those counts take the place of "kept as symlinks", and a reset that completed reports the release channel its links name afterwards.

### Safety runs before ordinary traffic sees the clone

Before the swap, the sandbox's own rows are written into the incoming options table in place of live's: its pairing and job state, its kept connections, the activation of its kept plugins, and its admin email (`admin_email`, `new_admin_email`, `adminhash`), so that WordPress's own notices on a sandbox never go to the publisher's address.

After DB swap (and through deferred file activation), an early-load 503 guard pauses the frontend. Tools → Sandbox Sync, its AJAX action, WP-Cron, and WP-CLI remain reachable. The sandbox's connections are settled first (see below), then checkable safety rules scrub secrets, neutralize integrations, block mail/HTTP, etc., before the guard drops at finalize — they do not rewrite users or editorial content. Safety defaults and selected live wp-config constants are written into a managed block on the realpath'd site `wp-config.php` (writable docroot); WP-CLI is only a fallback.

The secrets rule works from three sources. Options matching its name patterns (`sandbox_sync_scrub_patterns`) are emptied, value or not, and so are the `_knife_backup` copies of them, with the same special cases as the original. When the swap replaced the options table (the safety step reads it from the job's swap mapping, `Sync_Runner::options_came_from_live()`, so a job swapped by an earlier release counts too), every other option is judged on its value, through one helper (`value_test()`) that decides which values are read: a `_knife_backup` copy that holds anything; under a strong name (`*_secret`, `*_token`, `*_password`, `*_api_key`, `*_credentials`, …), any value that is not a switch, a number or under 10 characters once a leading `Bearer ` is stripped, and in an array or object (every property, whatever its visibility) any value in it, which empties the whole option; under a weak name (`*_key`, `*_api`), a generated-looking value (16 or more of `[A-Za-z0-9._-]` with capitals, small letters and digits, which rules out hex hashes, URLs and absolute paths). Under any name, a value holding a PEM or PGP private key, or whose whole value is an incoming webhook URL (Slack, Zapier, Discord), goes; one `LIKE` query finds the candidates. Licence-named options are not judged by name; the patterns, private keys and webhook URLs still apply to them. Without options from live the table holds the sandbox's own values, and only the patterns apply. Core's address, keys and salts, transients, `sandbox_sync_*` options and the options carried across the swap are never scrubbed, whatever the patterns; `sandbox_sync_scrub_keep` (names or patterns, by default `newspack_gnp_storage_secret`, a directory name) exempts more from every part of the rule.

### A sandbox keeps its own connections, never live's

`Connections` holds a registry of five connections (Jetpack, Apple News, the newsletter ESP, Stripe, Newspack Manager). An entry names the options that make up the connection, the plugin that uses them by exact file, and the fixed origins of its service. Everything decided about a connection is a pure function there; the swap and the safety step carry the decisions out.

- **Outcome.** Per connection, in this order: not ticked, erased; no credentials on the sandbox, nothing to keep (live's incoming values are erased all the same); never decided on this sandbox, erased; Stripe in test mode, kept; same account as live's, erased; Stripe outside test mode, kept but switched off; otherwise kept. The first-sync rule exists because a sandbox is usually a clone: its connections are live's until they have been erased once. That erase is complete for the connection's own options, in both Stripe modes, so that anything found there later was entered on the sandbox.
- **Where it is decided.** In the swap step, when the options table is replaced: only there can the sandbox's options and live's incoming ones both be read. The outcomes are stored in the job and saved through a checkpoint before the shadow table changes. A replayed step would otherwise compare the sandbox's settings with rows it had put there itself. A sync that replaces no options (files only, table excluded, table unchanged) decides in the safety step from what the sandbox has. It has nothing of live's to compare with, so a connection decided before is left as it is.
- **Same account.** One identifying value in common is enough, under whichever option either side holds it: a provider may still read a key from an older option name that live never rewrote, and one ActiveCampaign account can be stored in two places. Account URLs are compared by host.
- **Keeping.** The kept unit is deleted from the shadow options table and the sandbox's rows are inserted with their `autoload`. Jetpack's user tokens are bound to user IDs and the users table comes from live, so a token survives only when its ID has the same login in both users tables; an ID that is another person would otherwise inherit someone's WordPress.com token.
- **Erasing.** In the safety step, on the activated options, before the scrub rules. Those rules skip every option of a connection, kept or erased: a second, coarser pass would work from a cached copy and write part of an erased option back.
- **`_knife_backup` copies.** A live site made by some site-creation tooling carries `<name>_knife_backup` copies of the options that tooling moved aside, and a sync brings them along. The copies of a connection's options, and of what it always deletes, are not part of the connection: they are erased as their original would be (deleted or emptied), whatever the outcome, since they hold what a clone had, which is live's, and nothing on the sandbox reads them. The scrub rule handles every other copy.
- **Plugin.** The plugin of a kept connection is spared from the denylist by exact file, and stays active if it was. A pattern would spare every plugin that matches it. The Manager plugin follows its tickbox, not its outcome, and only on a sandbox with a hub address of its own; without one, it is deactivated as before.
- **Network.** The service of a kept connection joins the outbound allowlist. Origins are fixed lists, never derived from a stored key or URL; two providers have account-specific hosts and are host suffixes, matched at a label boundary over https. A kept ESP opens the providers it has credentials for, not all of them. An open origin is open to every plugin on the sandbox, so requests to the Stripe API pass only when every credential they carry is a test-mode key.
- **Setup.** After an erase a service is blocked, and Jetpack is in offline mode, so nothing could ever be connected again. `Safety::allow_connection()` opens one connection's service until the next sync; for Jetpack it first removes `JETPACK_DEV_DEBUG` from `wp-config.php`, in the managed block and outside it (`Safety::defines_outside_block()`), and refuses, before it writes anything, when a line cannot go without changing another statement. It is an action someone takes: nothing is open on a sandbox whose team sets up no connection. It is refused for a connection no sync has recorded yet, since the sandbox may still hold live's credentials for it.
- **Record.** Option `sandbox_sync_connections` holds the last outcome per connection and survives the swap. A connection with an entry has been decided once. It also holds the host it was written on, since a copy of the database on another host is another sandbox. A failed or cancelled sync rolls the database back, and the record with it.
- **Direct writes and the options cache.** The safety rules write options straight to the database, without hooks. Each such write drops the options cache: a later rule reading the same option would otherwise put the earlier value back, which is how the email rule used to re-activate every plugin the denylist had deactivated.
- **Hub address.** The tool knows none and writes none. Without `NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE` in the sandbox's `wp-config.php`, no hub is opened through the outbound block, and the options say so.

### The form remembers the last sync

`Remembered_Options` stores the options of a sync when `start_job()` creates its job, after the same cleaning as the job's own (`Sync_Runner::clean_options()`), and reads them back through that cleaning. It runs for a sync started from the page only. A reset is not remembered, wherever it starts, and `wp sandbox-sync run` neither reads nor writes the record: it takes its flags and nothing else, so a script gives the same run every time and cannot change what the page opens with.

- **Swap.** The record is written before the job runs, and is among the options carried into the swapped database. A failed sync rolls the options table back to one that already holds it, so a failed run is remembered too, for a retry.
- **All or some.** A plugin or uploads selection is stored as the start request has it: `null` for all, a list otherwise. All ticks what live has when the page loads, new entries included; a list ticks the entries it names that live still has. An uploads year in the list ticks every month of that year.
- **Later releases.** The record lists the safety rules and connections the form offered. One it does not list opens with its default, so a new safety rule is not left off because an older sync could not tick it.
- **Not stored.** The uploads rescan and adopt boxes each repair one sync and are left unticked.
- **Lists from live.** The pickers apply a remembered list only once live's lists are on the page. Until then, or when they fail to load, the start request would read "all plugins, all uploads, no constants", so the page refuses to start while a remembered selection depends on a list it does not show; the Use the default options link lifts that. Once live answers, a list that ticks everything live has is no longer named as "not the defaults".
- **Warning.** Safety rules on by default that are off, and connections set to erase, are named above the form in the command line's wording, with labels; their sections open. The start confirmation is unchanged.
- **Host.** The record holds the host it was written on, as the connections record does. A copy of the database on another host is another sandbox, so its form opens with the defaults.

### Posts/postmeta row delta (protocol 14+)

When incremental mode is on and a table checksum misses, `wp_posts` / `wp_postmeta` prefer a local clone + row plan (`ID` / `post_modified_gmt` index diff) over a full re-export. The source and sandbox still scan their complete lightweight posts indexes, and the sandbox clones both complete local tables into shadows; this path saves network transfer, not destination database copy, temporary-capacity, or binlog work. Its change signal is only as complete as `post_modified_gmt`, so writes that bypass normal WordPress post-modified semantics require a full sync/audit. Other tables remain checksum-skip or full import. Schema changes and large change sets fall back automatically to full import.

### Opt-in shell DB path

When both sites enable `SANDBOX_SYNC_ALLOW_SHELL_DB` (or the filter) and binaries/`proc_open` are available, large tables stream via `mysqldump` → gzip → sandbox `mysql` with shadow `INSERT` rewriting. Integrity is trailer hash + statement whitelist + attempt-scoped staging rename. Failure falls back to chunked import. Default: CLI workers only.

### Schema-only vs excluded tables

- **Schema-only:** recreate `CREATE TABLE` empty; no source rows (default includes `newspack_newsletters_subscription_attempts`).
- **Excluded:** leave existing sandbox table contents alone (wins if listed in both).

---

## End-to-end flow

```mermaid
sequenceDiagram
  participant Admin
  participant Sandbox as Sandbox Sync_Runner
  participant Live as Live Source_Endpoints
  participant DB as Sandbox DB
  participant FS as Sandbox wp-content

  Admin->>Sandbox: start_job(options)
  Sandbox->>Live: begin transfer session
  Sandbox->>Live: manifest + scoped transfer session
  Sandbox->>Sandbox: expand step plan

  Sandbox->>Live: file plans / uploads baseline and delta
  Sandbox->>FS: stage code / update uploads in place
  Sandbox->>Sandbox: begin activation guard (503 frontend)
  Sandbox->>Live: database chunks or dump streams
  Sandbox->>DB: import shadows + URL rewrite
  Sandbox->>DB: atomic RENAME TABLE activation
  Sandbox->>FS: activate staged code / validate uploads
  Sandbox->>Sandbox: apply safety policy
  Sandbox->>Sandbox: finalize (close session, drop guard + backups)
```

### Typical step order

1. `manifest` — fetch source plan; expand remaining steps.
2. Code `dir_plan` / `dir_fetch` / `dir_file` — stage plugins, mu-plugins, themes.
3. Uploads plan / baseline or incremental; `uploads_finalize` starts the guard and closes the final live delta.
4. `refresh_manifest`, then `table` × N — shadow import (chunked, shell, or row delta), `validate_db`, then `search_replace`.
5. `activate` — start the guard if it is not already active and atomically swap the database.
6. `dir_activate` × dirs — promote validated code; validate uploads.
7. `safety` — apply the selected sandbox policy and replicated constants.
8. `finalize` — close the source session, release the guard, drop backups/stages, and write history/report.

A reset has the same steps in the same order. Its `dir_plan` for plugins and themes also decides and parks the links, its `dir_activate` changes them before the content swap, and its `finalize` deletes what they replaced.

Traversal and import work checkpoints its lease, cancellation state, and progress. Resumable steps continue from durable cursors; individual database/host operations can still be bounded by the hosting platform's worker and query timeouts.

### Drivers

| Driver | When |
|--------|------|
| Admin AJAX (`action=sandbox_sync`) | UI open; short slices + live log |
| WP-Cron `sandbox_sync_process_job` | Background jobs; reschedules until done |
| WP-CLI `sandbox-sync run` | Foreground loop calling `process_slice` until terminal |

---

## Auth and HTTP surface

**Source (`?sandbox_sync=`):** handled at mu-plugin load so themes/plugins cannot pollute streams. Notable actions: `handshake`; scoped-session lifecycle; `manifest`; `checksums`; chunked `table` and shell `table_dump`; `tar`; ranged `file`; `files_manifest` and `file_hashes`; `uploads_state`, totals and scopes; `plugins` (the plugin list, the top-level layout of `plugins/` and `themes/`, and where their links point); constants discovery/fetch; progress/cancellation; and `sizes`, the size of a selection before a sync starts.

**Sandbox:** `Client` holds the sealed bearer, opens/renews the transfer session, and talks JSON or raw streams. TLS verification follows [COMPATIBILITY](COMPATIBILITY.md) (on for public sources).

---

## On-disk / in-DB artifacts (sandbox)

| Artifact | Role |
|----------|------|
| Option `sandbox_sync_job` | Active job |
| Options `sandbox_sync_history`, `sandbox_sync_last_report`, `sandbox_sync_table_state` | History, last report, incremental table checksums |
| Option `sandbox_sync_uploads_cursor` | Per-source, per-partition uploads generations applied by this sandbox |
| Options `sandbox_sync_synced_plugins`, `sandbox_sync_synced_themes` | Top-level entries the last sync wrote to `plugins/` and `themes/`; any other entry found there is sandbox-only and kept |
| Option `sandbox_sync_last_options` | Options of the last sync started from the page on this sandbox, and the host it was written on; the sync form opens with them. A CLI run and a reset do not change it |
| Option `sandbox_sync_connections` | Last outcome per sandbox connection and the host it was written on; a connection without an entry is erased by the next sync |
| `wp-content/.sandbox-sync-work/<job>/` | Manifests, batches, uploads quarantine |
| `wp-content/.sandbox-sync-stage-<job>-{plugins,mu-plugins,themes}` | Code stages |
| `wp-content/.sandbox-sync-bak-<job>-…` | Code rollback children (content-swap) |
| `wp-content/.sandbox-sync-links-<job>-{plugins,themes}-{new,old}` | A reset's side directories: links about to go in (`new`), and the folders and links moved out (`old`), until the reset finalizes or is rolled back |
| `wp-content/.sandbox-sync-activation-guard.php` | Early-load 503 fence |
| `wp-content/.sandbox-sync-logs/<job>.log` | Durable full job log |
| Tables `ssx_*` / `ssxbak_*` | Shadows and post-swap backups |

Source transfer state lives under `wp-content/.sandbox-sync-transfer-*.php`, and a running size count in `wp-content/.sandbox-sync-sizes.php`; source uploads generations live in `wp-content/.sandbox-sync-uploads-state.php` (see `Source_State` and `Uploads_State`).

---

## Testing and release

- Unit suite: `php tests/run-tests.php` (no WordPress bootstrap; shims in `tests/bootstrap.php`).
- Admin page script: `node tests/test-admin-script.js` (runs `assets/admin.js` against a stand-in for the page; no browser).
- Integration: `.github/workflows/integration.yml` syncs and resets a real pair of sites, with `fixtures/kept-entries.sh` and `fixtures/reset-layout.sh` seeding and checking the directories.
- Full gate: `composer check` (see [CONTRIBUTING](../CONTRIBUTING.md)).
- Release tarball: `scripts/build-release.sh` (excludes AppleDouble / `__MACOSX`).
