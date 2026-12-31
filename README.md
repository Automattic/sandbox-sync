# Sandbox Sync

Sandbox Sync refreshes a sandbox copy of a WordPress site from its live site. It is for teams that keep a sandbox beside a live site and want its database, code, and uploads brought up to date without cloning the site again.

One must-use plugin is installed on **both** the live site and each sandbox. The sandbox starts every sync over authenticated HTTPS. The live site only answers, and is never paused. Several sandboxes can pair with one live site.

**Status:** 0.4.3, for single-site WordPress 6.9 and 7.0 on PHP 7.4 to 8.5 ([docs/COMPATIBILITY.md](docs/COMPATIBILITY.md)). Before 1.0, a minor release may change the protocol or the configuration, and the [changelog](CHANGELOG.md) says when. Read [SECURITY.md](SECURITY.md) before syncing production data.

## What a sync does

- **Copies live to the sandbox.** The database, `plugins/`, `mu-plugins/`, `themes/`, and `uploads/` can each be selected. What a sync copies replaces the sandbox's version, so sandbox edits in it are lost.
- **Skips what did not change.** With **Skip unchanged tables and files** ticked, which is the default, unchanged tables and files are not transferred, and `posts` and `postmeta` are updated post by post.
- **Stages, then activates.** Database tables and code are staged and checked, then activated in one swap. Uploads are updated in place. A sync that fails or is cancelled puts the database and the code back ([docs/RECOVERY.md](docs/RECOVERY.md)).
- **Keeps what belongs to the sandbox.** Plugins and themes only the sandbox has stay, and a kept plugin that was active stays active. So do the sandbox's [connections](#sandbox-connections), its admin email, and every symlink: a sync never follows, overwrites, or deletes one.
- **Applies safety rules after activation.** By default they empty API keys and payment secrets, deactivate risky plugins, block outgoing email and outbound HTTP requests, disable WooCommerce webhooks and AutomateWoo, discourage search engines, and write safety constants to `wp-config.php`. `wp sandbox-sync safety-rules` lists each rule and what it changes.

Two guardrails decide the direction. A site must be flagged as a sandbox before a sync can overwrite it, and a site that still has paired sandboxes refuses to be synced into.

## Install

Install the same version on the live site and on each sandbox. Update live first, or both together: a sync that includes `mu-plugins/` copies live's version to the sandbox. Do not install or update while a sync is running.

1. Download `sandbox-sync-<version>.tar.gz` from the [releases page](https://github.com/Automattic/sandbox-sync/releases), or build it with `scripts/build-release.sh`.
2. Extract it into `wp-content/mu-plugins/`:

   ```bash
   tar -xzf sandbox-sync-<version>.tar.gz -C /path/to/wp-content/mu-plugins
   ```

   That writes `sandbox-sync.php` and the `sandbox-sync/` directory.
3. Check that **Tools → Sandbox Sync** exists in wp-admin, or run:

   ```bash
   wp eval 'echo SANDBOX_SYNC_VERSION;'
   ```

## Set up a sandbox

The plugin runs on the sandbox and also fills it, so the sandbox has to exist as a WordPress site before its first sync.

1. **Create the site.** Use an empty site at the sandbox's URL, or a clone or restored backup of live. Give it disk space for all of live's uploads. A clone holds live's settings and keys with nothing blocked until its first sync starts, so pair it and start that sync soon.
2. **Install the plugin** on both sites.
3. **Pair the sites.** On live, click **Generate pairing key** (`wp sandbox-sync generate-key`). The key works once, and for 15 minutes. On the sandbox, enter live's URL and the key, and click **Connect** (`wp sandbox-sync connect <url> <key>`).
4. **Flag the sandbox.** Tick **This site is a sandbox** (`wp sandbox-sync mark-sandbox`), which shows once the sandbox is connected.
5. **Run the first sync** with everything selected, as the form opens. Leave **Skip unchanged tables and files** ticked: without it, no record of the uploads copy is kept, and the next sync copies them all again. On a clone, also tick **Adopt existing uploads in never-synced folders** (`--adopt-uploads`), so that only missing or changed files are fetched.

Before the first sync:

- **Set the sandbox's admin email.** A clone starts with live's address, and WordPress sends its own notices there, such as the one after a fatal error. Change it once under **Settings → General**. Syncs keep the sandbox's address.
- **Install a branch build or switch release channel**, if the sandbox needs one. After the first sync, **Block outbound HTTP requests** blocks the download. A release channel chosen on the sandbox stays across syncs.
- **Revoke inherited sandboxes on a clone.** A clone of a live site that already has sandboxes lists them under **This site as a source (live)** and refuses to be synced into. Revoke them on the sandbox (`wp sandbox-sync revoke`). This changes only the clone's copy, and live keeps its sandboxes.

The first sync does two things once. It erases the sandbox's [connections](#sandbox-connections), because a new sandbox usually holds live's. It also removes the plugins and themes live does not have, because no earlier sync has recorded them yet. The start confirmation names those plugins and themes.

The first uploads copy can run for hours on a large site. Leave **Run in background** ticked, which needs a working WP-Cron ([docs/COMPATIBILITY.md](docs/COMPATIBILITY.md)), or run `wp --user=<login> sandbox-sync run` in a terminal session that stays open.

After the first sync, check on the sandbox:

- **This site is a sandbox** is still ticked, and the admin bar shows SANDBOX ENVIRONMENT.
- **View** in the sync history has "Applied … safety rule(s)" and a `Safety:` line for each rule.
- **Settings → Reading** has **Discourage search engines from indexing this site** ticked.
- Under **Sandbox connections**, each connection reads "After the last sync: erased: …" or "nothing to keep, this sandbox has no credentials for it".

## Run a sync

On the sandbox, open **Tools → Sandbox Sync**, choose the options, and click **Start sync**. A short confirmation names what is replaced. The page shows progress and a step log, **Cancel** stops the sync, and **Sync history** keeps each job's log.

The options:

- **Database**, with tables to exclude (the sandbox keeps its own) and schema-only tables (recreated empty).
- **Directories:** plugins, mu-plugins, themes, and uploads.
- **Plugin picker.** It shows the sandbox version next to live's where they differ, marks plugins the sandbox holds as symlinks as kept, and names the sandbox's release channel.
- **Uploads periods.** Leave every year and month ticked for a normal sync. Untick a period only to leave it out of this sandbox, for example to save disk space: its files are neither downloaded nor deleted.
- **Rescan all selected uploads folders** (`--audit-uploads`). Changes are tracked when WordPress uploads, edits, or deletes media. Tick this once after files were written another way, such as over SFTP.
- **Sandbox connections** to keep or erase.
- **Safety rules**, and `wp-config.php` constants to replicate from live.

The form opens with the options of the last sync started on the page. **Use the default options** puts the defaults back.

**Disk space.** A line under the Start button compares the selected files with free space on the sandbox. When they do not fit, Start shows a notice with a **Start anyway** button (`--skip-disk-check`). The database is not counted. On a host whose disk quota PHP cannot see, such as WP Cloud, the line states what the files need without comparing.

**While a sync activates,** the sandbox's front end returns 503, and wp-admin stays available. A sync that fails after the database swap without putting the earlier tables back leaves the sandbox closed until a sync with the database completes or `wp sandbox-sync restore-earlier-tables` runs ([docs/RECOVERY.md](docs/RECOVERY.md)).

On the live site, the same page generates pairing keys, lists the paired sandboxes, and revokes one or all of them.

## Sandbox connections

Five connections can be set up on a sandbox with test accounts and kept across syncs. A sync never leaves live's connections on the sandbox.

| Connection | What is kept |
|------------|--------------|
| Jetpack | The site connection, and the tokens of users who have the same ID and login on live |
| Apple News | Channel, API key, and secret of Publish to Apple News |
| Newsletter ESP | The Newspack Newsletters provider, its keys, and the audience and list choices that belong to the account |
| Stripe | The WooCommerce Stripe Gateway settings, in test mode only |
| Newspack Manager | Its connection to the sandbox's own hub |

1. **The first sync erases them all** and blocks their services.
2. **Each is then set up once.** Under **Sandbox connections**, click **Allow … setup** next to the connection (`wp sandbox-sync allow-connection <connection>`), activate its plugin if the sync deactivated it, and connect it on its own settings page with a test account. The service stays open until the next sync.
3. **Every later sync follows the tickbox.** Ticked, which is the default, keeps the connection and lets it reach its service. Unticked erases it (`--erase-connections=`).

A connection to the same account as live's is erased, ticked or not. Use test accounts, and do not put live's credentials on a sandbox.

Newspack Manager stays active only on a sandbox with a hub address of its own: define `NEWSPACK_GOOGLE_OAUTH_PROXY_OVERRIDE` in the sandbox's `wp-config.php`, set to its hub's `https://` URL, before the first sync. Without it, each sync deactivates Newspack Manager.

For Jetpack, **Allow Jetpack setup** also turns off Jetpack's offline mode (`JETPACK_DEV_DEBUG`) in `wp-config.php`.

## Reset sandbox

A reset makes the sandbox match live, plugin and theme versions included. Use it when a sync is not enough: on a managed host, most plugins and all themes are symlinks to the host's own builds, and a sync leaves every symlink as it is. A sandbox on another release channel, or one that holds a branch build, stays different from live however often it syncs.

A reset is a sync of the database and all four directories that also lays out the top level of `plugins/` and `themes/` like live's, links included. It keeps what any sync keeps: the sandbox's pairing, connections, admin email, and the plugins and themes only it has.

- **One action, no options.** Click **Reset sandbox from live** and confirm, or run `wp sandbox-sync run --reset`. Nothing ticked in the sync options applies to it.
- **It says what it changed.** The job log has a line such as "Reset: 12 re-pointed, 2 folders to links, 1 link to folder, 1 link created, 3 left alone", and the notice at the end repeats it. The log also says how the files of the reset compare with free space. The command line prints the same before its prompt, and `wp sandbox-sync run --reset --dry-run` prints it without starting.
- **Both sites run the same Sandbox Sync version,** or the reset is refused.
- **Some entries are left alone** and named with the reason. Among them are a link to a development checkout, a folder that is a Git checkout, and a build the sandbox's host does not hold.
- **A reset that fails or is cancelled** puts every link and folder back ([docs/RECOVERY.md](docs/RECOVERY.md#a-reset-that-could-not-put-an-entry-back)).

[docs/ARCHITECTURE.md](docs/ARCHITECTURE.md#a-reset-lays-out-plugins-and-themes-like-lives) has the rule for each case.

## Command line

Every action on the page has a `wp sandbox-sync` command. Put WP-CLI's own parameters, such as `--path=` and `--user=`, before `sandbox-sync`: `wp --user=<login> sandbox-sync run`. Some hosts set `WP_CLI_STRICT_ARGS_MODE`, and WP-CLI then refuses them after the command.

| Command | Role | Purpose |
|---------|------|---------|
| `generate-key` | Source | Print a one-time pairing key |
| `connect <url> <key>` | Sandbox | Pair with live |
| `mark-sandbox` / `mark-sandbox --off` | Sandbox | Set or clear the sandbox flag |
| `run` | Sandbox | Run a sync in the foreground |
| `run --reset` | Sandbox | [Reset the sandbox](#reset-sandbox) from live |
| `status` | Either | Connection, flag, job, paired sandboxes, and where the last sync left each connection |
| `cancel` | Sandbox | Stop the running sync at its next checkpoint |
| `cleanup` | Sandbox | Clear a finished or failed job and its work directories |
| `restore-earlier-tables` | Sandbox | Put back the tables a failed sync kept, and open the sandbox on them |
| `history` | Sandbox | Recent syncs |
| `log <job_id>` | Sandbox | Print a job's log |
| `disconnect` | Sandbox | Drop the connection to live |
| `revoke` / `revoke <hash-prefix>` | Source | Revoke all sandboxes or one |
| `source-stop` | Source | Stop the transfers live is serving |
| `safety-rules` | Either | List the safety rules, their defaults, and what each changes |
| `allow-connection <connection>` | Sandbox | Let one connection reach its service until the next sync |
| `source-plugins` | Sandbox | List live's plugins for `--plugins=` |
| `source-constants` | Sandbox | List the `wp-config.php` constants that can be replicated |

**`run` flags:** `--db-only`, `--files-only`, `--skip-uploads`, `--full`, `--audit-uploads`, `--adopt-uploads`, `--exclude-tables=`, `--schema-only-tables=`, `--plugins=`, `--uploads=`, `--constants=`, `--safety=`, `--no-safety`, `--erase-connections=`, `--skip-disk-check`, `--dry-run`, `--yes`. `wp help sandbox-sync run` describes each.

`run` asks for confirmation unless `--yes` is given, and the prompt lists what the run replaces. It reads only the flags it is given, never the options the wp-admin form remembers. To keep an admin's password and session across the database swap, run as that admin with `--user=<login>`.

**`run --reset`** takes `--yes`, `--dry-run`, and `--skip-disk-check` only.

## Limitations

- Single-site only. Multisite is rejected.
- Live keeps writing during a sync, so the copy is consistent table by table and file by file, not as one frozen snapshot.
- Uploads written outside WordPress are not tracked. Run a sync with **Rescan all selected uploads folders** after such writes.
- The secrets rule finds credentials in `wp_options` only. It does not reach post, term, or user meta, transients, or a credential under an ordinary name inside an array. The job log names each option it emptied. The `sandbox_sync_scrub_patterns` filter adds options, and `sandbox_sync_scrub_keep` exempts one.
- The outbound HTTP block covers the WordPress HTTP API. A plugin that uses its own HTTP client is not held back by it.
- A kept sandbox-only plugin keeps its files and its activation. Its settings come from live with the database, and its activation routine does not run again.
- A plugin the sandbox holds as a symlink keeps its files, and takes live's activation state. `mu-plugins/` keeps nothing of the sandbox's.
- A kept newsletter account receives the reader data the sandbox syncs to it. Use a test account.
- Stripe covers WooCommerce Stripe Gateway with test keys entered by hand.
- A reset can only link to a build the sandbox's own host holds. Where the host holds none, as on a local sandbox, it runs as a full sync and changes no link.
- The record of what a sync wrote lives in the sandbox's database. If that database is replaced outside a sync, the next sync behaves like a first one.

## More documentation

| Doc | Contents |
|-----|----------|
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Structure, design decisions, and how a job runs |
| [docs/COMPATIBILITY.md](docs/COMPATIBILITY.md) | Supported versions, databases, filesystems, and scheduling |
| [docs/RECOVERY.md](docs/RECOVERY.md) | What to do after a failed activation or reset |
| [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md) | Trust boundaries and controls |
| [SECURITY.md](SECURITY.md) | Reporting a vulnerability, and security boundaries |
| [CHANGELOG.md](CHANGELOG.md) | Release history |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Local environment, checks, and the release checklist |
