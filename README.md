# Sandbox Sync

Pull a live WordPress site into a sandbox over authenticated HTTPS: selected database tables and code are staged before activation, uploads are updated in place with bounded recovery, and post-sync safety rules protect the cloned environment.

One must-use plugin is installed on **both** the live site and each sandbox. The sandbox initiates every sync; the live site is never paused. Multiple sandboxes can pair to one source.

**Status:** 0.4.0. The protocol and configuration remain pre-1.0 and may change between minor releases. Review [docs/COMPATIBILITY.md](docs/COMPATIBILITY.md) and the remaining [production-readiness backlog](BACKLOG.md) before using sensitive production data.

| Doc | Contents |
|-----|----------|
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Structure, design decisions, job/code flow |
| [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md) | Trust boundaries and controls |
| [docs/RECOVERY.md](docs/RECOVERY.md) | Failed activation, a reset that could not put an entry back, guards, cleanup |
| [SECURITY.md](SECURITY.md) | Reporting and security notes |
| [CHANGELOG.md](CHANGELOG.md) | Release history |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Checks, protocol bumps, release gate |
| [BACKLOG.md](BACKLOG.md) | Production-readiness work after 0.1.0 |
| [Bootstrapping a new sandbox](#bootstrapping-a-new-sandbox) | Creating the first sandbox: blank site or clone, first sync, checks |

---

## Features

### Pairing and guardrails

- One-time pairing codes (expire, single-use); source stores bearer **hashes** only; sandbox seals its token locally.
- Per-sandbox revoke; token expiry and failure rate limits.
- Explicit **sandbox flag** required before overwrite; sites that still have paired sandboxes refuse to be synced into.
- Start confirmation: a short notice in the UI naming what is replaced, and a prompt in the CLI that lists what the chosen mode will replace; refuses syncing a site onto itself.
- Free disk space: before a sync starts, the selected files are compared with free space on the sandbox, and a sync that cannot fit is refused (see [Disk space before a sync](#disk-space-before-a-sync)).

### Sync engine

- Selective DB + `plugins/` / `mu-plugins/` / `themes/` / `uploads/`.
- [Reset sandbox](#reset-sandbox): one action that syncs everything and lays out `plugins/` and `themes/` like live's, symlinks included.
- Incremental mode (**Skip unchanged tables and files**, on by default): file manifests + table `CHECKSUM TABLE` skips. A changed table or file is replaced with the live version, `posts`/`postmeta` post by post (row delta, below); sandbox edits in what is replaced are lost.
- Background jobs (WP-Cron) or foreground UI/CLI slices with a fenced lease.
- Cancel from sandbox; emergency `source-stop` on live.
- Durable job log files + sync history.

### Database

- Shadow-table import, serialized-aware URL search-replace, atomic `RENAME TABLE` activation.
- Incremental table checksums; when `posts`/`postmeta` checksums miss, a **row delta** can clone the local table and transfer only changed posts (and their scoped metadata) via `(ID, post_modified_gmt)` — protocol 14+.
- Excluded tables (keep sandbox data) and schema-only tables (empty recreate; default includes newsletter subscription attempts).
- Opt-in shell fast path (`mysqldump` → `mysql`) when both sites enable it.
- The sandbox keeps its own admin email (**Settings → General → Administration Email Address**) when a sync replaces the options table, along with a change of address still waiting for its confirmation link. WordPress sends its own notices there, such as the one after a fatal error. Live's address and live's pending change never reach the sandbox. A sandbox cloned from live starts with live's address: change it once, and syncs keep it.

### Files

- Code dirs: staged, hashed, then activated (content-swap on hosts that cannot rename `plugins/` etc.).
- Uploads: in-place + quarantine; year-streamed first baseline; per-partition cursor; adopt and full-audit modes.
- A sync never follows, syncs, overwrites or deletes a symlink. Only a [reset](#reset-sandbox) changes links, and only the links a managed host makes to its own builds of a plugin or theme.
- Plugins and themes that only the sandbox has are kept. An entry of `plugins/` or `themes/` that is neither on live nor written by an earlier sync is left where it is, not copied or moved, so work done in it while a sync runs is not lost. A kept plugin that was active stays active. An entry live removes after a sync is still removed from the sandbox.
- The first sync after upgrading to 0.2.0 has no record of earlier syncs yet, so it still removes what live does not have. A first sync limited to some plugins removes none: the unselected plugins only the sandbox has are kept, then and afterwards. The start confirmation in wp-admin and `wp sandbox-sync run` both name what that is before the sync starts. Where live's directory cannot be listed (an older release does not list its themes), they say that any sandbox-only entries go, without naming them.
- A Newspack branch build installed on the sandbox is kept too, from the first sync. For a theme build this needs live to run 0.2.0 or later as well.

### Uploads periods

The uploads picker lists live's years and months, all ticked (`--uploads=` on the command line, everything by default). Leave every period ticked for a normal sync: a period is copied in full the first time it is synced, and after that, while **Skip unchanged tables and files** is ticked (no `--full`), a sync visits only the periods with changes. Untick a period only to leave it out of this sandbox on purpose, for example to save disk space: an unticked period is neither downloaded nor deleted, so its files already on the sandbox stay.

Changes are tracked when WordPress uploads, edits or deletes media, on live or on the sandbox. Files written another way, such as over SFTP, by a script that copies files in directly or by a plugin that bypasses the media functions, are not tracked: a sync picks them up only if it visits their period anyway. To be sure, run one sync with **Rescan all selected uploads folders** ticked (`--audit-uploads`).

### Sandbox safety (post-activation)

Default-on rules scrub secrets, risky plugins, mail/HTTP, Woo automations, and search indexing; optional cron disable; safety and selected live wp-config constants written to the real site wp-config.php. Users and editorial content are left as synced from live. See Architecture / admin UI / `wp sandbox-sync safety-rules` for what each rule changes.

The secrets rule empties the options a list names: payment gateways, analytics, integration settings, Newspack's Google and Nextdoor connections. A sync that brings the options table from live also empties credentials no list names:

- Under a name ending in `_secret`, `_token`, `_password`, `_api_key`, `_credentials` and the like, the name is trusted: any value goes unless it is plainly a setting, that is an on/off or yes/no switch, a number, or under 10 characters (a leading `Bearer ` does not count). An array or object under such a name is emptied whole when any value in it qualifies.
- Under a name ending in `_key` or `_api`, a value of 16 or more letters and digits that mixes capitals, small letters and digits.
- Under any name, a PEM or PGP private key anywhere in the value, and a value that is a Slack, Zapier or Discord webhook URL.
- Backup copies with a `_knife_backup` suffix, which some site-creation tooling leaves on staging clones (a live site made that way passes them on).

A sync without live's options table leaves the sandbox's own values alone and empties only what the list names. Options named `*licence*` or `*license*` are not judged by their name; the list still names some (`klaviyo_edd_license_key`), and a private key or webhook URL in one still goes. The rule never touches the site address, the keys and salts WordPress stores as options, transients or Sandbox Sync's own options. To exempt an option, add its name or a pattern with the `sandbox_sync_scrub_keep` filter; `sandbox_sync_scrub_patterns` changes the named list only. The copies of a connection's options are erased with the connection, even when the sandbox keeps it, since they hold what the clone had. The job log names every option the rule emptied and every copy erased with a connection; one that already held nothing is not named.

### Sandbox connections

Five connections can be set up on a sandbox with test accounts and kept across syncs, so that they are not set up again after every sync. A sync never leaves live's connections on the sandbox.

| Connection | What is kept | Service opened when kept |
|------------|--------------|--------------------------|
| Jetpack | The site connection, and the tokens of users who have the same ID and login on live | WordPress.com |
| Apple News | Channel, API key and secret of Publish to Apple News | Apple News API |
| Newsletter ESP | The Newspack Newsletters provider and its keys; beehiiv and ActiveCampaign through Newspack's integrations; the audience and list choices that belong to the account | The API of each provider it has credentials for |
| Stripe | The WooCommerce Stripe Gateway settings | Stripe API, for test keys only |
| Newspack Manager | Its connection to the sandbox's own hub | That hub |

It works in two stages.

**The first sync erases them all.** A sandbox usually starts as a copy of live, so the keys it holds are live's. Its first sync erases every connection and blocks their services. The tickboxes apply from the next sync on.

**Then each is set up once.** After the first sync, under **Sandbox connections**, click **Allow … setup** next to the connection (`wp sandbox-sync allow-connection <connection>`) and connect it on its own settings page with a test account. The service stays open until the next sync: connect it before then, or that sync blocks it again.

**Every later sync follows the box.** Each connection has a tickbox in the sync options, ticked by default. Ticked: the sync keeps the sandbox's connection, leaves its plugin active (for Newspack Manager, only on a sandbox with a hub address of its own, see below) and lets it reach its service. Unticked: the sync erases it and blocks its service again. On the command line, `--erase-connections=` names the ones to erase.

**A connection to live's account is erased, ticked or not.** Each sync with the database compares what identifies the account with live's: Jetpack's site ID, the Apple News channel and key, the ESP credential or account identifier, the hub key. A sync without the database has nothing of live's to compare with and leaves the connection as it is, until the next sync with the database. The finished job says which connection was erased, and why.

Stripe is kept working only in test mode, and only requests signed with a test key reach Stripe from a sandbox, whichever plugin sends them. Outside test mode every key is kept, the gateway is disabled in its settings, and the risky-plugins rule deactivates it.

A "first sync" is counted per connection: a connection that no sync has recorded on this sandbox is erased the first time a sync meets it. That includes the first sync after upgrading to 0.2.0, and the first sync on another host of a copy of the sandbox's database.

The tool knows no hub address. Without `NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE` in the sandbox's `wp-config.php`, each sync deactivates Newspack Manager, and the options say so. With it, Newspack Manager stays active across syncs while its tickbox is ticked.

### Reset sandbox

A reset makes the sandbox match live, plugin and theme versions included, and keeps what any sync keeps of the sandbox's own: its pairing, its connections and its admin email. It is one action with nothing to tick: **Reset sandbox from live** on Tools → Sandbox Sync, or `wp sandbox-sync run --reset`. Both run the same code on the sandbox.

A sync alone cannot do this. It leaves every symlink as it is, and on a managed host most plugins and all themes are links to the host's own builds: `wp-content/plugins/<name>` reads `../../../wordpress/plugins/<name>/<build>`, where the build is `latest`, `alpha`, `canary`, `previous` or a version number. A sandbox on another release channel, or one that holds a branch build as a real folder, stays different from live however often it syncs.

A reset is a sync of the database and all four directories that also lays out the top level of `plugins/` and `themes/` like live's. "Link to a build" below means a link whose text is exactly the one above, for that entry's own name:

| Live has | The sandbox has | A reset |
|----------|-----------------|---------|
| a link to a build | a link to the same build | changes nothing |
| a link to a build | a link to another build | re-points the sandbox link to the build live uses |
| a link to a build | a real folder | replaces the folder with a link like live's, and removes a `<name>--symlink` link beside it |
| a link to a build | nothing | creates the link |
| a real folder | a link to a build | removes the link, and the sync brings live's folder. A `<name>--symlink` link beside it goes too, unless live has one |
| a real folder or a file | a real folder, a file or nothing | does what any sync does: live's copy replaces it |
| nothing | anything | does what any sync does: the entry is kept or removed like any plugin or theme only the sandbox has (see [Files](#files)) |

The sandbox never writes a link text live sends. It takes the entry's name and the build from live's answer, checks both, writes the link itself, and requires that build to be on its own host. `mu-plugins/` and `uploads/` get no rule of their own, and a link only the sandbox has stays as it is.

**What is left alone.** An entry a reset does not change safely is handled as a sync handles it, and named with the reason, in one sentence per reason:

- The sandbox link, or the `--symlink` link beside the entry, does not point at the host's builds of that entry. A link to a development checkout is never replaced.
- Live's link does not point at the host's builds of the entry.
- The sandbox's host does not hold the build live uses. On a sandbox with none of those builds, such as a local one, that is every link of live's: the reset still syncs everything, and changes no link.
- The sandbox folder is a Git checkout (it holds a `.git`). Remove the folder or its `.git` to let a reset replace it.
- One site has a link where the other has a file.
- The `<name>--symlink` entry beside it is a real folder or a file, on either site.
- The name holds a character other than a letter, a digit, `.`, `_` or `-`.
- Live reports a folder but delivers no file for it.

**The options are fixed.** A reset reads nothing from the sync form, and `--reset` takes no flag that selects or tunes what a sync does. It runs with every table (none excluded, the default schema-only tables), every plugin, all uploads periods, **Skip unchanged tables and files** on, the default safety rules, every sandbox connection kept, no `wp-config.php` constant replicated, and neither uploads rescan nor adopt. Kept means what it means for any sync: a connection no earlier sync recorded is erased (see [Sandbox connections](#sandbox-connections)), and the check names it. So a reset blocks outbound requests again on a sandbox that had **Block outbound HTTP requests** unticked, and removes the constants an earlier sync replicated from live. The next sync that asks for either brings it back. A reset is not remembered: the sync form opens with the same options as before it.

**Both sites on the same version.** A reset is refused unless live and the sandbox run the same Sandbox Sync version. Live says where its links point from 0.4.0 on, and a sync of `mu-plugins/` copies live's Sandbox Sync to the sandbox, so the rest of the reset, and a rollback, may run live's copy. A live site that cannot list its `plugins/` or `themes/`, or read one of their links, does not say where they point either, and is refused in the same words: the refusal names both causes.

**Before it starts.** On the page, the first press of **Reset sandbox from live** only checks. Under the button it shows what a reset started now would change ("Reset: 12 re-pointed, 2 folders to links, 1 link to folder, 1 link created, 3 left alone"), the entries left alone, a connection it erases because no earlier sync recorded it, what a first reset removes, and the free space comparison. A second press within about three minutes opens the confirmation and starts the reset, in the background. A sync that starts or ends in between makes the next press check again. `wp sandbox-sync run --reset` prints the same sentences before its prompt, also with `--yes` and `--dry-run`.

The sandbox decides again when the reset starts, when it plans each directory, and right before it changes the links. A reset whose answer differs from the one that was shown is not started ("What a reset would change is different now. Check again."). One that finds an entry changed later, on either site, stops before it moves anything.

**The first reset.** Plugins and themes only the sandbox has are kept by a reset as by any sync, which needs the record an earlier sync left. On a sandbox where no sync has recorded `plugins/` or `themes/` yet, a reset removes them, as a first full sync does, and says so before it starts, in the words a sync uses.

**A closed sandbox.** After a failed sync left the sandbox closed (see [docs/RECOVERY.md](docs/RECOVERY.md)), a reset is one of the syncs that open it again. As for any sync there, nothing is skipped as unchanged and every connection is erased. The check says so.

**Afterwards.** The job log, the sync history and the command line give the counts and the entries left alone. A reset that fails or is cancelled puts every link and folder back, and says "The plugin and theme layout is as it was before the reset." What a reset replaced is deleted when it completes, not before. If an entry cannot be put back, the reset names the directory and the two directories under `wp-content/` that hold what it moved, and no sync or reset starts until that entry is back ([docs/RECOVERY.md](docs/RECOVERY.md#a-reset-that-could-not-put-an-entry-back)).

`scripts/reset-sandbox.sh` is something else: a development script that wipes a local test site so that it can be paired again (see [Repeatable loop](#repeatable-loop)).

---

## UI (Tools → Sandbox Sync)

**On the live (source) site**

- Generate a pairing key.
- List paired sandboxes (paired-at, token expiry).
- Revoke one sandbox or all.

**On the sandbox**

- Connect with live URL + pairing key.
- Toggle **This site is a sandbox**.
- Disconnect from source.
- Sync options:
  - Database on/off; excluded tables; schema-only tables.
  - Directories: plugins, mu-plugins, themes, uploads.
  - Skip unchanged tables and files; run in background.
  - Adopt existing uploads / rescan all selected uploads folders (advanced).
  - Plugin picker, uploads year/month scopes ([which to tick](#uploads-periods)), wp-config constants to replicate.
  - The plugin picker shows the sandbox version next to the live version where they differ, marks plugins that are symlinks on the sandbox as kept (the live copy is skipped), and names the sandbox's release channel: Release, Alpha, Canary, or a branch build. The start confirmation and the sync history carry the counts.
  - Sandbox connections: which of the sandbox's own connections to keep, where the last sync left each, and the action that opens a service for setup.
  - Safety rule checkboxes.
  - The form opens with the options of the last sync started on this page. A sync started with `wp sandbox-sync run` does not change them, and neither does a reset. A line above it says so, and whether they are the defaults, with **Use the default options**. A plugin or uploads selection of all stays all, so a plugin or period live adds later is ticked; a selection of some ticks only those, and live's new entries stay unticked. A safety rule or connection added in a later release opens with its default. The uploads rescan and adopt boxes are not remembered. Safety rules that are off and connections set to erase are named in a warning under that line, and their sections open. While live's plugin, uploads or constants list is still loading, or after it failed to load, a remembered selection in it cannot be applied, and the page refuses to start the sync until the list is shown or **Use the default options** is chosen. A database copied to another host does not bring the options along: the form there opens with the defaults.
- Start sync (with confirmation), live progress + step log, Cancel. The job panel shows a running sync, and the one that just ended until the page is reloaded; earlier syncs are in the history.
- **Reset sandbox from live**, in its own section under the sync options: the first press checks what a reset would change and shows it under the button, the second starts it after a short confirmation (see [Reset sandbox](#reset-sandbox)). Nothing ticked in the sync options applies to it.
- Free disk space: the line under the Start button compares the selected files with free space on the sandbox, when the page opens and shortly after the selection changes. When they do not fit, Start shows a notice on the page instead of the confirmation, with a Start anyway button that opens the usual confirmation. The start request compares again on the server.
- Sync history with per-job log **View**.

While the activation guard is up, the frontend returns 503; this admin screen and its AJAX ticks stay available. A sync that fails after the database swap without putting the earlier tables back leaves the sandbox closed: the guard stays up for an hour, email and outbound requests stay blocked, and this screen says so until a sync with the database completes or `wp sandbox-sync restore-earlier-tables` puts the earlier tables back (see [docs/RECOVERY.md](docs/RECOVERY.md)).

---

## CLI (`wp sandbox-sync`)

Run on the appropriate site (`--path=`). Put WP-CLI's own parameters, such as `--path=` and `--user=`, before `sandbox-sync`: `wp --user=<login> sandbox-sync run`. Some hosts, WP Cloud among them, set `WP_CLI_STRICT_ARGS_MODE`, and WP-CLI then refuses them after the command with "unknown --user parameter". `run` reads only the flags it is given, never the options the wp-admin form remembers, so a script gives the same run every time, and a run it starts does not change the options the form opens with. Destructive `run` asks for confirmation unless `--yes`; the prompt lists what the run will replace, by mode (`--full` or the default), with any plugin selection, uploads scope, excluded tables, replicated constants, and the connections it erases.

| Command | Role | Purpose |
|---------|------|---------|
| `generate-key` | Source | Print a one-time pairing key |
| `connect <url> <key>` | Sandbox | Pair with live |
| `mark-sandbox` / `mark-sandbox --off` | Sandbox | Direction flag |
| `run` | Sandbox | Run a sync (foreground slices) |
| `run --reset` | Sandbox | [Reset the sandbox](#reset-sandbox) from live (foreground slices) |
| `status` | Either | Connection, flag, job, paired sandboxes, where the last sync left each sandbox connection |
| `cancel` | Sandbox | Cooperative cancel |
| `cleanup` | Sandbox | Clear a finished/failed job and work dirs |
| `restore-earlier-tables` | Sandbox | Put back the tables a failed sync kept, and open the sandbox on them |
| `history` | Sandbox | Recent reports |
| `log <job_id>` | Sandbox | Dump durable job log file |
| `disconnect` | Sandbox | Drop source connection |
| `revoke` / `revoke <hash-prefix>` | Source | Revoke all or one sandbox |
| `source-stop` | Source | Emergency abort of active transfers |
| `safety-rules` | Either | List safety rules, defaults, and what each changes |
| `allow-connection <connection>` | Sandbox | Let one connection reach its service until the next sync, to set it up |
| `source-plugins` | Sandbox | List live plugins for `--plugins=`, with the sandbox version where it differs and plugins kept as symlinks |
| `source-constants` | Sandbox | List replicable wp-config names |

**`run` flags:** `--db-only`, `--files-only`, `--skip-uploads`, `--full`, `--audit-uploads`, `--adopt-uploads`, `--exclude-tables=`, `--schema-only-tables=`, `--plugins=`, `--uploads=`, `--constants=`, `--safety=`, `--no-safety`, `--erase-connections=`, `--skip-disk-check` (start even when the selected files do not fit), `--dry-run` (also prints the disk space figures), `--yes`. To keep an admin's password and session across the database swap, run as that admin: `wp --user=<login> sandbox-sync run`.

**`run --reset`** takes `--yes`, `--dry-run` and `--skip-disk-check` only. WP-CLI's own parameters, such as `--user=<login>`, still go before `sandbox-sync`. Any other flag of `run` is refused before live is contacted, and the refusal names the flag. What the reset would change prints before the prompt, and what it did once it stops: the counts, a warning for each reason an entry was left alone, then the result. `source-plugins` describes a sync, not a reset.

`run` and `run --dry-run` print the disk space figures before the prompt. A run that cannot fit stops there with an error, before any step, unless `--skip-disk-check` is given.

---

## Disk space before a sync

Before a sync starts, live reports the size of the selected files and the sandbox compares it with its own free space. In wp-admin this runs when the page opens and shortly after the selection changes, and one sentence under the Start button gives the result, such as "Free space looks sufficient for the selected files (about 1.3 GB needed, 50.0 GB free)." The page does not compare while a sync runs or while the site is not flagged as a sandbox. The start request compares again on the server, whatever sent it. Live's figures for a selection are kept on the sandbox for three minutes; free space and the sandbox's own files are read again on every comparison, so space freed before pressing Start again counts. On the command line it runs before the prompt and in a dry run, with every figure:

```
Live selection: about 180.0 GB (code 1.2 GB, uploads 178.8 GB).
Already on the sandbox in those uploads: about 120.0 GB.
Free on sandbox: 50.0 GB.
Needed: at least 58.8 GB. Not enough space.
The database is not counted.
```

The comparison asks for the least the checks made while files are copied can ask for, in the order the sync copies. So it never refuses a sync that would fit, and when that least fits, the result is an estimate:

```
Free space looks sufficient for this selection (estimate: about 1.3 GB needed, 50.0 GB free). The sync checks again as it copies.
```

It cannot see a file changed without changing size, such as most of a plugin update, which the sync still copies; the checks made while files are copied then stop a sync that does not fit.

- **Code** (`plugins/`, `mu-plugins/`, `themes/`) is staged one directory at a time, with two checks, each keeping a 64 MiB margin. First the stage is cloned from the sandbox's directory (in an incremental sync, always for `plugins/`, and wherever the sandbox holds a symlink) and the clone must fit. Then, once the stage has lost the files live does not have, twice what is fetched must fit on top of it. A directory found up to date loses its stage before the next one starts; one that changed keeps a full copy of live's until the swap, and the directories after it count on top. Only an entry whose size differs from live's is sure to change. A full sync (`--full`, or "Skip unchanged tables and files" unticked) fetches every file again, and every stage stays until the swap. Plugins left out of a selection, entries the sandbox holds as symlinks, and plugins or themes the sync sets aside (sandbox-only entries it keeps) are not cloned.
- **Uploads** in an incremental sync copy only the months never synced, or changed on live or on the sandbox since the last sync. Those count by what they grow: live's minus the sandbox's in the same months, never below zero. That path keeps no margin of its own. A rescan (`--audit-uploads`) takes every selected month. A full sync fetches every selected upload again, and wants that plus room for the download batches in flight and the margin. There a file directly in a year folder goes with that year, as the sync selects it.
- **Database**: not counted. Managed database services keep their storage where PHP cannot measure it (see [docs/COMPATIBILITY.md](docs/COMPATIBILITY.md)).

On WP Cloud, free space is not compared: each site has a disk quota that PHP cannot see, and the free space PHP reports is the shared volume's, terabytes. The page and the command line still say what the selected files need, and nothing is held back. The checks made while files are copied read the same shared volume, so they do not stop a sync before it reaches the quota.

When `uploads/` is on another filesystem than `wp-content/`, what uploads grow by is compared with the free space of `uploads/`, and the rest with `wp-content/`. Live stops counting after 20 seconds and the sandbox after 15. A count cut short is a minimum: the sync is refused only when even that does not fit, and otherwise the figures say "at least" and that the check is incomplete. Live counts one selection at a time: when it is busy, the sandbox asks once more after five seconds. The emergency stop ends a count. When live's release does not report sizes, or live does not answer, the size is unknown and nothing is refused. The checks made while files are copied still run either way.

To start a sync the comparison refuses, press Start anyway in the notice on the page, or run the command again with `--skip-disk-check`. A reset is compared as the full sync it is, with its fixed options; its refusal shows under **Reset sandbox from live** with a Reset anyway button, and on the command line `--skip-disk-check` goes with `--reset`.

To try the refusal on a sandbox with plenty of space, define `SANDBOX_SYNC_TEST_FREE_SPACE` (a positive number of bytes) in the sandbox's `wp-config.php`, for example `wp config set SANDBOX_SYNC_TEST_FREE_SPACE 10485760 --raw --type=constant`. It is for testing only: the comparison before a sync reads it instead of the disk, and says "simulated" next to the figure. `false`, `0` or an empty string leave it off. The checks made while files are copied ignore it. Remove it with `wp config delete SANDBOX_SYNC_TEST_FREE_SPACE`.

---

## Development environment

Local Newspack **devbox** layout (override root with `SANDBOX_SYNC_DEV_DIR`):

```
<Newspack>/dev/sites/live      → https://live.local
<Newspack>/dev/sites/sandbox  → https://sandbox.local
```

This repo lives at `<Newspack>/tools/sandbox-sync`. Helper scripts resolve `wp` via the host or `devbox -c "$DEV_DIR" run -- wp …`.

Default admin (seed/pair scripts): `adminnewspack` / `admin`.

### Quick start

```bash
scripts/install.sh      # symlink loader into live + sandbox mu-plugins/
scripts/seed-live.sh    # fixture posts/plugins on live
scripts/pair.sh         # pair sandbox + set sandbox flag
# Then sync from UI, or:
wp --path=../../dev/sites/sandbox --user=adminnewspack sandbox-sync run --yes
```

### Repeatable loop

```bash
scripts/seed-live.sh
scripts/reset-sandbox.sh   # confirmation required; --yes for automation
scripts/pair.sh
# sync again
```

`reset-sandbox.sh` / `pair.sh` accept another site name under `dev/sites/` (e.g. `qa`). Resetting `live` is refused.

`reset-sandbox.sh` is not [Reset sandbox](#reset-sandbox). The script reinstalls the WordPress database of a local test site and wipes its plugins, mu-plugins and uploads that are not symlinks, so the site comes out unpaired. Reset sandbox is the plugin's own action, and makes a paired sandbox match live.

### Tests and release

```bash
php tests/run-tests.php          # dependency-free suite
node tests/test-admin-script.js  # the admin page script, without a browser
composer install && composer check
scripts/build-release.sh         # sandbox-sync-<version>.tar.gz
```

Generated archives are intentionally ignored by Git and should not be committed.

---

## Deploy

The same mu-plugin must be installed on **both** the live (source) site and each sandbox. Do not deploy while a sync job or source transfer is active.

### 1. Build the release archive

```bash
scripts/build-release.sh
# → sandbox-sync-<version>.tar.gz
```

Use this script (not a bare `tar`): it strips macOS metadata and excludes `.DS_Store` / `__MACOSX` junk. Version comes from the plugin header in `mu-plugin/sandbox-sync.php`.

### 2. Install on each site

Extract into `wp-content/mu-plugins/` so you get the loader plus package directory:

```bash
tar -xzf sandbox-sync-<version>.tar.gz -C /path/to/wp-content/mu-plugins
```

That writes:

```
wp-content/mu-plugins/sandbox-sync.php
wp-content/mu-plugins/sandbox-sync/
```

Confirm in wp-admin (**Tools → Sandbox Sync**) or:

```bash
wp eval 'echo SANDBOX_SYNC_VERSION;'
```

Then pair and sync as usual (UI or CLI above). For a sandbox that does not exist yet, see [Bootstrapping a new sandbox](#bootstrapping-a-new-sandbox). Local dev can keep using `scripts/install.sh` (symlinks) instead of the tarball.

---

## Bootstrapping a new sandbox

The plugin runs on the sandbox and also fills it, so the sandbox has to exist as a WordPress site before its first sync. There are two ways to get one. Both end with the same checks.

### Blank site (recommended)

1. Create an empty Newspack site at the sandbox's URL. Give it disk space for all of live's uploads: the first sync copies them.
2. Install the mu-plugin on both sites, as in [Deploy](#deploy). Live may have it already.
3. On live, click **Generate pairing key** (`wp sandbox-sync generate-key`). The key works once, and for 15 minutes.
4. On the sandbox, enter live's URL and the key, and click **Connect** (`wp sandbox-sync connect <url> <key>`). Then tick **This site is a sandbox** (`wp sandbox-sync mark-sandbox`), which shows once the sandbox is connected.
5. To keep Newspack Manager on the sandbox, give it a [hub address](#newspack-manager-hub) now.
6. Start a sync with everything selected, as the form opens. Leave **Skip unchanged tables and files** ticked (no `--full`): a first sync replaces every table anyway, and without it no record of the uploads copy is kept, so the next sync would copy them all again. The first uploads copy streams year by year and can run for hours on a large site, so leave **Run in background** ticked, or run `wp sandbox-sync run --user=<login>` in a terminal session that stays open. Background mode needs a working WP-Cron ([docs/COMPATIBILITY.md](docs/COMPATIBILITY.md)).

### Clone first, then adopt

1. Create the sandbox the existing way: a platform clone of live or a restored backup. The mu-plugin comes with it when live has it; otherwise install it on both sites. Until its first sync starts, the clone holds live's settings and keys with nothing blocked, so pair it and start that sync soon. It also holds live's admin email, which syncs do not change: set the sandbox's own under **Settings → General**.
2. Pair it and tick **This site is a sandbox**, as in steps 3 and 4 above. A clone of a live site that already has sandboxes lists them under **This site as a source (live)** and refuses to be synced into. Revoke them there, on the sandbox (`wp sandbox-sync revoke` on the sandbox): this changes only the clone's copy, and live keeps its sandboxes.
3. To keep Newspack Manager on the sandbox, give it a [hub address](#newspack-manager-hub) now.
4. Start a sync with **Adopt existing uploads in never-synced folders** ticked (`--adopt-uploads`) and **Skip unchanged tables and files** left ticked. The files already on disk are the baseline: each period is compared with live by file size, modification time and permissions, and only missing or changed files are fetched. A copy that did not keep modification times or permissions fetches those files again.

The first sync erases the sandbox's connections (Jetpack, Apple News, newsletter ESP, Stripe, Newspack Manager), because a clone holds live's (see [Sandbox connections](#sandbox-connections)), and removes the plugins and themes live does not have. Before it starts, the confirmation in wp-admin and the `wp sandbox-sync run` prompt name those plugins and themes, and each row under **Sandbox connections** says that the next sync erases it.

### After the first sync

On the sandbox, check:

- **This site is a sandbox** is still ticked, and the admin bar shows SANDBOX ENVIRONMENT.
- The step log, or **View** in the sync history, has "Applied … safety rule(s)" and a `Safety:` line for each rule.
- **Settings → Reading** has **Discourage search engines from indexing this site** ticked.
- Under **Sandbox connections**, each connection reads "After the last sync: erased: …" or "nothing to keep, this sandbox has no credentials for it". On the command line, `wp sandbox-sync status` has a `Connections:` line naming the erased ones, and none when there was nothing to erase.

To set a connection up with test accounts, click **Allow … setup** next to it (`wp sandbox-sync allow-connection <connection>`), activate its plugin if the sync deactivated it (a first sync always deactivates WooCommerce Stripe Gateway), connect it on its own settings page, and later syncs keep it and leave its plugin active.

For Jetpack, **Allow Jetpack setup** also turns off Jetpack's offline mode (`JETPACK_DEV_DEBUG`) in `wp-config.php`: in Sandbox Sync's block, and in a line outside it, such as the one some site-creation tools write on staging sites. Nothing else removes that outside line. Where it cannot be removed without changing another line, such as under an `if` without braces, the action says so, leaves the file as it is and opens nothing.

### Newspack Manager hub

Define `NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE` in the sandbox's `wp-config.php`, set to its hub's `https://` URL, and leave **Newspack Manager** ticked under **Sandbox connections**. Without it, each sync deactivates Newspack Manager. Add the line before the first sync, so that Manager stays active from the start.

### Release channel

A release channel chosen on the sandbox (Alpha, Canary or a branch build) stays across syncs, and the plugin picker names it. Install a branch build before the first sync: after it, **Block outbound HTTP requests** blocks the download.

A [reset](#reset-sandbox) is the exception: it puts each plugin and theme on the build live uses, so the sandbox ends on live's release channel. A branch build live does not have gives way to live's link, with the `--symlink` link beside it. A folder that is a Git checkout is not replaced by live's link. Where live has a real folder of that name, live's copy replaces it as in any sync.

---

## Layout

```
mu-plugin/          Plugin loader + classes (see docs/ARCHITECTURE.md)
scripts/            install, seed, pair, reset, build-release
fixtures/           Seed content, headless job helpers, and the fixtures the integration workflow runs
tests/              PHP unit suite (php tests/run-tests.php) and the admin page script test
docs/               Architecture, compatibility, threat model, recovery
```

---

## Limitations (short)

- Single-site only (multisite rejected).
- Best-effort consistency while live keeps writing.
- Fast uploads trusts WordPress media hooks; use upload rescan/audit after raw SFTP writes (see [Uploads periods](#uploads-periods)).
- Posts row-delta planning scans complete lightweight post indexes and clones local `posts`/`postmeta` tables; it reduces network transfer, not destination database copy/binlog work. Changes that bypass normal post-modified semantics can require a full sync/audit.
- Platform egress/snapshots are out of band; WordPress hooks cannot replace them.
- The disk space comparison before a sync leaves out the database, and can let through a sync that still runs out of space part-way: it compares the least the sync can need (a file changed without changing size is not seen), and files live adds during the run, uploads replaced or removed (removed ones wait in a quarantine until the sync ends) and working archives are not counted. The checks made while files are copied stop such a sync as before.
- A kept sandbox-only plugin or theme keeps its files, and a plugin its activation. Its settings come from live with the database and its activation routine does not run again, so a plugin that sets up roles, schedules or rewrite rules when activated may need to be deactivated and activated once. The active theme is always live's. `mu-plugins/` keeps nothing.
- A plugin the sandbox holds as a symlink keeps its files, but takes live's activation state.
- A reset lays out `plugins/` and `themes/` only. It creates or re-points no `<name>--symlink` link to mirror a branch build on live, and leaves a link only the sandbox has as it is.
- A reset can only link to a build the sandbox's own host holds. Where the host holds none, as on a local sandbox, it runs as a full sync and changes no link.
- The free space comparison before a reset does not count a folder of live's that takes the place of a sandbox link. The checks made while files are copied do.
- A reset has no uploads rescan. After files were written to live's uploads outside WordPress, run a sync with **Rescan all selected uploads folders** ticked (see [Uploads periods](#uploads-periods)).
- A plugin installed while a sync runs keeps its files. If it was activated before the sync replaced the database, it is inactive afterwards and has to be activated again.
- The record of what a sync wrote lives in the sandbox database. If that database is replaced outside a sync, the next sync behaves like a first one.
- A kept Jetpack connection keeps a user's token only when that user has the same ID and login on live. Connect Jetpack with such a user, or reconnect after a sync. Publicize, subscriptions and enhanced distribution stay off.
- For the newsletter ESP, a second API key on live's own account is not recognised as live's unless the provider stores an account identifier beside it. Use a test account.
- A kept ESP account receives the reader data the sandbox syncs to it, and whatever automations that account has run on it. The sandbox's database is a copy of live's.
- The record of connections belongs to the host it was written on. A copy of a sandbox's database on another host starts over: its first sync erases them once.
- A sync without the database does not compare connections with live's. A credential of live's entered on a sandbox after a sync has recorded that connection stays until the next sync with the database erases it. Do not put live's credentials on a sandbox.
- Stripe covers WooCommerce Stripe Gateway with API keys entered by hand. A connection that refreshes its keys through the WooCommerce connect server stops working when they expire, because that server stays blocked. Other Stripe integrations are not kept.
- Posts synced from live carry the Apple News article IDs of live's channel.
- The secrets rule finds credentials in `wp_options` only. It does not find one under an ordinary name inside an array or a JSON string (a Slack URL in a plugin's settings array), under a plural name (`*_tokens`, `*_api_keys`), in post, term or user meta, or in a transient. Newspack's Data Events webhook endpoints are terms, with their URL as the term name, so the rule does not reach them: only the outbound HTTP block stands between the sandbox and those endpoints. Under a credential's name, a value under 10 characters or made of digits only stays. Under a `*_key` or `*_api` name, a key under 16 characters, one with no digit or no capital, or one with other characters (`!`, `|`, a URL) stays, and so does a licence key under a name with "licence" or "license" in it. Add such options with the `sandbox_sync_scrub_patterns` filter.
- The other way, the rule empties settings that look like credentials. Under a credential's name, any text of 10 or more characters goes: a header name (`Authorization`), a layout slug, a host name, a date, a path, a certificate, and an array holding one. Under a `*_key` or `*_api` name, an identifier that mixes capitals, small letters and digits goes (`HomepageLayout_V3_2026`). The job log names each option; exempt one with the `sandbox_sync_scrub_keep` filter.
- The outbound HTTP block covers the WordPress HTTP API. A plugin that talks to its service through its own HTTP client is not held back by it, kept connection or not.

Details and recovery procedures: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), [docs/RECOVERY.md](docs/RECOVERY.md).
