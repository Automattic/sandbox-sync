# Contributing

## Local environment

The helper scripts expect the local Newspack **devbox** layout (override the root with `SANDBOX_SYNC_DEV_DIR`):

```
<Newspack>/dev/sites/live      → https://live.local
<Newspack>/dev/sites/sandbox  → https://sandbox.local
```

This repo lives at `<Newspack>/tools/sandbox-sync`. The scripts resolve `wp` via the host or `devbox -c "$DEV_DIR" run -- wp …`. The seed and pair scripts use the default admin `adminnewspack` / `admin`.

```bash
scripts/install.sh      # symlink loader into live + sandbox mu-plugins/
scripts/seed-live.sh    # fixture posts/plugins on live
scripts/pair.sh         # pair sandbox + set sandbox flag
# Then sync from the page, or:
wp --path=../../dev/sites/sandbox --user=adminnewspack sandbox-sync run --yes
```

To start over and sync again:

```bash
scripts/seed-live.sh
scripts/reset-sandbox.sh   # confirmation required; --yes for automation
scripts/pair.sh
```

`reset-sandbox.sh` and `pair.sh` accept another site name under `dev/sites/` (e.g. `qa`). Resetting `live` is refused.

`reset-sandbox.sh` is not [Reset sandbox](README.md#reset-sandbox). The script reinstalls the WordPress database of a local test site and wipes its plugins, mu-plugins and uploads that are not symlinks, so the site comes out unpaired. Reset sandbox is the plugin's own action, and makes a paired sandbox match live.

## Local checks

The dependency-free checks require PHP and, for the admin page script, Node.js:

```sh
find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l
php tests/run-tests.php
bash -n scripts/*.sh
node --check mu-plugin/sandbox-sync/assets/admin.js
node tests/test-admin-script.js
```

Install the locked development tools with Composer, then run the full gate:

```sh
composer install
composer validate --strict
composer audit --locked
composer check
shellcheck scripts/*.sh
```

`composer check` runs the dependency-free suite, WordPress coding standards, and PHPStan. Changes to locking, transfer, archive, activation, authentication, or safety behavior must include a failure-path test. Database and WordPress lifecycle changes also require the destructive two-site workflow in `.github/workflows/integration.yml`; do not infer end-to-end safety from the shimmed unit suite. For system shape and chosen design constraints, see [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Compatibility

Do not add syntax newer than PHP 7.4 without intentionally raising the runtime floor and updating CI, preflight, and [docs/COMPATIBILITY.md](docs/COMPATIBILITY.md). Protocol-breaking changes must increment `SANDBOX_SYNC_PROTOCOL`. A release must keep the plugin header and `SANDBOX_SYNC_VERSION` identical and update [CHANGELOG.md](CHANGELOG.md).

## Release checklist

1. Confirm the release version is identical in the plugin header, `SANDBOX_SYNC_VERSION`, changelog, and current-release documentation.
2. Run all local checks above, parse both workflow YAML files, and obtain clean hosted CI plus WordPress 6.9/7.0 × MySQL 8/MariaDB 10.11 integration runs.
3. Exercise cancellation and process-death recovery during file extraction, table import, activation, and safety.
4. Review locked dependency advisories, protocol compatibility, threat-model changes, and every release note.
5. Build the archive, inspect its complete file list, extract it into a clean `wp-content/mu-plugins/`, and verify its version and absence of development/Mac metadata.
6. Verify installation and automatic failure rollback on a disposable environment; do not deploy over an active sync.
7. Commit source only, tag an immutable release, and retain its migration/recovery notes and checksums. Generated `.tar.gz` archives remain ignored and must not be committed.

Build distributable archives with `scripts/build-release.sh`. It disables
macOS extended attributes and excludes `.DS_Store`, AppleDouble `._*`, and
`__MACOSX` entries; do not create release archives with a bare `tar` command.
