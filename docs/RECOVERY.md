# Recovery runbook

## Normal controls

- `wp sandbox-sync status` shows the current job and owned resources.
- `wp sandbox-sync cancel` requests cooperative cancellation; the fenced worker rolls back at its next checkpoint.
- `wp sandbox-sync cleanup` is for a finished or stale job. It acquires the job lease, restores active database/file backups when needed, closes the scoped source session, and deletes only resources registered to that job.

Do not manually drop `ssx_*` or `ssxbak_*` tables based on their prefix. The ownership registry in the job record is authoritative.

Cancellation is not a process-kill signal. Deleting the `sandbox_sync_process_job` cron event prevents a future worker but cannot terminate a PHP request that is already hashing, streaming, extracting, or executing a database query. After `cancel`, wait for a new log entry or terminal status showing that the active worker reached a checkpoint. If the source must stop serving an in-flight transfer immediately, run `wp sandbox-sync source-stop` on the live site too; the request still exits cooperatively at its next source-side check.

## Dormant background worker

If log timestamps stop advancing, verify the sandbox's WP-Cron/system-cron runner before changing sync state. Opening the Sandbox Sync admin page can push an idle job forward, but that is a recovery assist rather than a production scheduler. A dormant cron pauses the job; it does not cancel an in-flight source request.

The bearer-bound source transfer grant has a 12-hour idle lease and slides forward on every transfer request. During long local hashing/validation/extraction, durable checkpoints send a keepalive at most every 15 minutes. If a worker returns after the source grant has expired, it first requests renewal; only the stable `transfer_owner` missing/expired response permits recovery. Recovery recreates the same transfer ID and exact directory, constant, table and schema-only scope, then resumes from durable file/database checkpoints. Other authentication or scope errors fail closed.

## Failed activation

Database activation retains the previous tables under job-owned `ssxbak_*` names while the traffic guard covers deferred file activation and safety. Finalization removes the guard only after the complete snapshot is ready. A recoverable error invokes one atomic reverse database rename and restores each activated plugins, mu-plugins or themes directory from its job-owned backup.

That restore puts back what the swap moved away and removes what it brought in. Entries the sync left in place, and anything added to the directory after the swap, are not touched. If an entry cannot be put back, the job log says `ROLLBACK OF <dir>/ INCOMPLETE` and names the job-owned `.sandbox-sync-bak-*` directory under `wp-content` that still holds it. Move its entries back by hand, then delete it: nothing removes that directory automatically.

A worker that dies right after the database swap (a request timeout, an OOM kill, a PHP restart) leaves the next worker only the options table the swap moved in. Right before the rename, the job is written into that table with its swap record, and the lease and cancel rows are copied as stored; a cancel found there stops the swap before the rename. The next worker, once the lease expires about two minutes later, finds the swap done, drops cached values read from the previous tables and carries on with file activation and the safety rules. It does not repeat the table checksum pass, which has no heartbeat: the swapped tables lose their recorded checksums, and the next incremental sync compares them in full. A job abandoned for 30 minutes is rolled back by the next start from the same record, and `cleanup` uses it too. A `RENAME TABLE` that reports an error after the server applied it keeps its record and is rolled back from it.

### Database left swapped

The sandbox is left closed when a failed or cancelled job cannot put its database back: it finds the job-owned `ssxbak_*` tables of a swap it holds no record of (a job started by an earlier release that died right after the rename), or its rollback fails, or the tables are not laid out as the swap left them. The sandbox may then be running on live's tables with no safety rule applied, and the backups are the only copy of its earlier tables. Instead of opening it as it is:

- the traffic guard is renewed, and visitors are told the sandbox is closed after a failed sync. It still expires one hour after the last failure, because it also closes the login page; after that the site is open as it is;
- the email and outbound request blocks stay until a sync completes;
- the tables are kept, and option `sandbox_sync_left_swapped` records them, per failed job, with the mapping that puts them back. The option lives in the options table in place, so it moves with the tables, and a later job does not overwrite it;
- the job error says so, with the code `database_left_swapped`, and the job log names each kept table (`Earlier tables kept: …`). That job's log file is kept out of history pruning until the state is resolved;
- Tools → Sandbox Sync shows a notice on every visit until the state is resolved, and `wp sandbox-sync status` a warning.

While the sandbox is closed, `cleanup` first retries the rollback of the job on record. On the job whose tables are kept, a rollback that now works puts the earlier tables back, which takes the recorded state away with the options table: cleanup then lifts the traffic guard and removes the job, and the email and request blocks stay until the next sync completes. A rollback that still fails makes cleanup refuse. On any other job, cleanup removes that job's leftovers and leaves the traffic guard and the recorded state in place.

A sync that does not replace the database is refused, from the page and the command line, and so is one that excludes the options, users or usermeta table or any table the failed sync replaced; the refusal names the tables to take out of the excluded list. A files-only sync would leave live's connections and credentials in place and then open the sandbox, and a table left out would stay live's copy while its sandbox copy, among the kept tables, is dropped.

There are two ways out:

- **Run a sync with the database.** It takes over the traffic guard from its first step and holds it until it completes, imports every table in full (a table skipped as unchanged would keep live's copy; tables marked schema-only stay so), and runs the safety rules. It keeps none of the sandbox's connections: the options in place are live's copy from the failed sync, so every connection is decided as on a first sync and erased, and the sandbox's own connection settings, in the kept tables, are dropped with them. When it completes it drops the tables the failed sync kept and removes the recorded state. If it fails or is cancelled as well, the sandbox stays closed the same way.
- **Put the earlier tables back** with `wp sandbox-sync restore-earlier-tables` (it lists the tables and asks for confirmation; `--yes` skips it). It refuses while another sync is on record that has not finished, however long it has been quiet, or that left tables of its own: cancel it and let it stop, or remove it with `wp sandbox-sync cleanup`, then run the restore. A failed sync that had not replaced the options table is restored the same way. It renames the kept tables back into place in one statement per failed job, newest first, drops the copies of live's tables that had replaced them, marks the failed job as failed so that nothing resumes it, lifts the traffic guard, and puts the email and request blocks back as they were before that sync. If the tables are not laid out as the swap left them, it renames nothing more and says so; see "Ambiguous database state" below.

A sync found finished when it is cancelled, abandoned or cleaned up (its finalize step had dropped the backups before the worker stopped) is not rolled back, files included: the rest of its finalize step runs, it is recorded as done, and if it was the way out of a closed state, that state ends.

Uploads deliberately use a lower-disk recovery model: verified files are atomically installed in place, while validated extraneous files are renamed (not copied) into the job quarantine and restored if the job rolls back. Additions and replacements installed before a failure are not reverted; they remain as verified retry residue and the next incremental run will reuse or replace them. This means uploads never require a complete rollback copy, but cleanup must not delete `.sandbox-sync-work/<job>/uploads-quarantine` while a job is active or recoverable.

A missing or different-source uploads cursor uses a distinct first-baseline recovery model. Selected YYYY/MM partitions are grouped into year requests (with `other` separate), each selected target partition is cleared once, and raw tar bytes are parsed directly into one-file temporary writes plus atomic renames. No complete archive, duplicate year or per-file hash manifest is retained. The worker renews its local fenced lease and checks cancellation throughout the request. A completed group commits its partitions to the per-partition cursor immediately using the plan-time generations. During an interrupted group, the durable resume cursor advances after each installed path; the retry keeps the partial tree and asks the source to resume after that path instead of clearing or retransmitting the whole year. Previously completed groups are never retransmitted. After all groups, the normal generation final delta runs; activation upgrades every selected partition to the delta-validated final generations. Deletion-free adopt/incremental partitions also early-commit once their comparison or last transfer finishes. If a job died after copying files for partitions that never reached a usable checkpoint (for example a much older version, corrupt recovery state, or a deletion-bearing adopt scope), rerun with `--adopt-uploads` (or the "Adopt existing uploads" UI checkbox): every uncommitted selected partition is metadata-diffed in place against the live manifest and only missing or changed files are re-downloaded, instead of clearing and re-streaming the full baseline.

For ordinary uploads batches, streamed hashes are persisted into the job-owned batch before the first file is installed. A replacement worker therefore verifies already-installed entries by SHA-256 and resumes only the unfinished remainder. Cached archives remain untrusted until their signed trailing manifest is checked during extraction. Files above 32 MiB use their existing content-addressed range cache and resume from the last completed range.

Every primary batch JSON also has a checksummed record in `.sandbox-sync-work/<job>/batches/recovery.ndjson`. If a later PHP/cron worker cannot see or parse an individual primary batch on shared storage, it retries filesystem discovery and atomically rebuilds the primary from the newest valid journal record. The journal is job-owned recovery state and must remain until finalization or explicit failed-job cleanup.

Fast-upload generations are stored outside the media tree in `WP_CONTENT_DIR/.sandbox-sync-uploads-state.php`; each sandbox keeps its independent applied cursor in the `sandbox_sync_uploads_cursor` option. Do not copy source cursors between sandboxes or manually advance generations. A missing cursor intentionally triggers a new destructive selected-scope bulk baseline; removing the cursor is therefore an explicit request to re-stream those scopes. Corrupt/unknown generation state fails closed; preserve the file for diagnosis.

During activation the frontend receives 503, but Tools → Sandbox Sync, its AJAX ticks, WP-Cron, and WP-CLI stay reachable so operators can monitor and resume. The guard expires automatically after one hour; inspect the job before removing `.sandbox-sync-activation-guard.php` manually.

## Row-delta retry behavior

Incremental `posts`/`postmeta` row delta scans the complete lightweight posts index and clones the complete current sandbox table into a job-owned shadow before applying changed rows. A worker failure before publication leaves only registered shadow/checkpoint tables; cleanup or the next attempt can remove them safely. The clone itself is one database operation and cannot checkpoint in the middle. If its query is killed, times out, encounters a schema mismatch, or exceeds the configured delta budget, the runner abandons that path and uses the normal full table import.

The delta detector uses `ID` and `post_modified_gmt`. Run a full sync/audit after direct SQL or plugin behavior that changes content without advancing normal post-modified state; the row delta is not a database change-data-capture system.

## Ambiguous database state

If the job error mentions `rollback_state`, or `restore-earlier-tables` reports that the tables are not laid out as the swap left them, stop all writes and take a database snapshot before intervening. Compare every target/shadow/backup name in the `mapping` of the job's entry in `sandbox_sync_left_swapped` (or `sandbox_sync_job.db_swap.mapping` while that job is still the current one). Never guess from a prefix scan. Restore all mappings in one `RENAME TABLE` statement or recover from the platform backup.

## Credential incident

Revoke the affected sandbox on the source, rotate/re-pair it, remove stale transfer files after verifying ownership, and review the source-side authentication audit metadata. Treat the bearer as authorization to read production database/content data.
