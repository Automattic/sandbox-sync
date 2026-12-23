#!/bin/bash
# Fixtures and checks for a reset: a sync of everything that also lays out
# plugins/ and themes/ on the sandbox like live's, symlinks included. The
# WordPress integration workflow runs the phases around its syncs and resets;
# they work against any source/sandbox pair on one machine.
#
# Usage: fixtures/reset-layout.sh <phase> <source-path> <sandbox-path>
#   seed             before a sync or a reset: one entry per rule of a reset
#                    on each site, and the entries a reset leaves alone. Run
#                    again, it puts both sites back in that state.
#   verify-ordinary  after an ordinary sync, of the seeded pair or of the pair
#                    a reset left: no link changed
#   verify-refused   at any time: --reset is refused with a flag that selects
#                    what a sync does
#   verify-reset     after a reset that went through
#   work             once a job was started in the background: has the cron
#                    worker run it to its end
#   cancel           starts a reset as the page does, runs it as far as the
#                    links of plugins/, then cancels it
#   verify-restored  after that cancelled reset

set -euo pipefail

PHASE="${1:?Usage: reset-layout.sh <phase> <source-path> <sandbox-path>}"
SOURCE="${2:?Missing source path}"
SANDBOX="${3:?Missing sandbox path}"

FIXTURES="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SOURCE_CONTENT="$SOURCE/wp-content"
SANDBOX_CONTENT="$SANDBOX/wp-content"
# The builds a managed host keeps beside the site: a link in plugins/ reads
# ../../../wordpress/plugins/<name>/<build>, which leads here from either site.
SOURCE_HOST="$(dirname "$SOURCE")/wordpress"
SANDBOX_HOST="$(dirname "$SANDBOX")/wordpress"
# A checkout outside the host's builds, and what this fixture remembers
# between two phases.
WORK="$(dirname "$SANDBOX")/ss-reset-layout"

fail() {
	echo "reset-layout [$PHASE]: $1" >&2
	exit 1
}

write_plugin() {
	local dir="$1" slug="$2" name="$3"
	mkdir -p "$dir"
	printf '<?php\n/**\n * Plugin Name: %s\n */\n' "$name" >"$dir/$slug.php"
}

write_theme() {
	local dir="$1" name="$2"
	mkdir -p "$dir"
	printf '/*\nTheme Name: %s\n*/\n' "$name" >"$dir/style.css"
	printf '<?php\n' >"$dir/index.php"
}

# write_entry <path> <plugins|themes> <name> <label>: a plugin or a theme that
# is only its header.
write_entry() {
	if [ "$2" = plugins ]; then
		write_plugin "$1" "$3" "$4"
	else
		write_theme "$1" "$4"
	fi
}

# The text of a managed link: <plugins|themes> <name> <build>.
link_text() {
	echo "../../../wordpress/$1/$2/$3"
}

# host_build <plugins|themes> <name> <build>: a build the host of each site holds.
host_build() {
	local host
	for host in "$SOURCE_HOST" "$SANDBOX_HOST"; do
		write_entry "$host/$1/$2/$3" "$1" "$2" "RL $2 ($3)"
	done
}

# The builds seed makes on the host of each site, each "<plugins|themes> <name>
# <build>". A link into them is moved or removed as a link: no sync and no
# reset deletes a build.
HOST_BUILDS=(
	'plugins rl-same latest'
	'plugins rl-relink latest'
	'plugins rl-relink alpha'
	'plugins rl-to-link latest'
	'plugins rl-to-link previous'
	'plugins rl-new-link canary'
	'plugins rl-to-folder latest'
	'plugins rl-dev latest'
	'plugins rl-git latest'
	'themes rl-theme-relink latest'
	'themes rl-theme-relink 2.0.1'
	'themes rl-theme-to-link latest'
	'themes rl-theme-to-folder latest'
)

# managed_link <wp-content> <plugins|themes> <name> <build>
managed_link() {
	ln -s "$(link_text "$2" "$3" "$4")" "$1/$2/$3"
}

# live_folder <plugins|themes> <name>: a real folder on live, which a sync delivers.
live_folder() {
	write_entry "$SOURCE_CONTENT/$1/$2" "$1" "$2" "RL $2 (live)"
	printf 'live build' >"$SOURCE_CONTENT/$1/$2/BUILD"
}

# sandbox_folder <plugins|themes> <name>: a real folder someone put on the sandbox.
sandbox_folder() {
	write_entry "$SANDBOX_CONTENT/$1/$2" "$1" "$2" "RL $2 (sandbox)"
	printf 'sandbox build' >"$SANDBOX_CONTENT/$1/$2/SANDBOX"
}

inode_of() {
	php -r 'clearstatcache(); echo fileinode( $argv[1] );' "$1"
}

# What a sync must not change on the sandbox: every link of plugins/ and
# themes/ with its text, and the folders of this fixture. A folder the sandbox
# built is listed with its inode: left in place or put back, it is the same
# folder, not a copy of it.
layout() {
	local dir path name
	for dir in plugins themes; do
		for path in "$SANDBOX_CONTENT/$dir"/*; do
			name="${path##*/}"
			if [ -L "$path" ]; then
				echo "$dir/$name link $(readlink "$path")"
			elif [ -d "$path" ] && [ "$name" != "${name#rl-}" ]; then
				if [ -f "$path/SANDBOX" ]; then
					echo "$dir/$name sandbox-folder $(inode_of "$path")"
				else
					echo "$dir/$name live-folder"
				fi
			fi
		done
	done
}

remember_layout() {
	mkdir -p "$WORK"
	layout >"$WORK/layout"
}

# assert_layout_unchanged <what went wrong, when it did>
assert_layout_unchanged() {
	local now
	now="$(layout)"
	if [ "$now" != "$(cat "$WORK/layout")" ]; then
		diff "$WORK/layout" <(echo "$now") >&2 || true
		fail "$1"
	fi
}

# assert_untouched <entry>...: each entry is what it was when the layout was
# last remembered.
assert_untouched() {
	local entry was now
	for entry in "$@"; do
		was="$(awk -v entry="$entry" '$1 == entry' "$WORK/layout")"
		now="$(layout | awk -v entry="$entry" '$1 == entry')"
		[ -n "$was" ] || fail "$entry was not there before the reset"
		[ "$now" = "$was" ] || fail "$entry was left alone by the reset and is no longer what it was (was: $was; now: ${now:-nothing})"
	done
}

# What the links of the sandbox lead to still holds its files: every build of
# the host, the ones behind a link the reset parked and dropped included, and
# the checkout behind the dev link. A reset moves and removes links, and
# deletes nothing through one.
assert_behind_links_intact() {
	local entry dir name build host file
	for entry in "${HOST_BUILDS[@]}"; do
		read -r dir name build <<<"$entry"
		for host in "$SOURCE_HOST" "$SANDBOX_HOST"; do
			if [ "$dir" = plugins ]; then
				file="$host/$dir/$name/$build/$name.php"
			else
				file="$host/$dir/$name/$build/style.css"
			fi
			grep -qF "RL $name ($build)" "$file" 2>/dev/null || fail "the build $dir/$name/$build of the host lost its files: $file is not what the seed wrote"
		done
	done
	grep -qF 'RL rl-dev (checkout)' "$WORK/checkouts/rl-dev/rl-dev.php" 2>/dev/null || fail 'the checkout plugins/rl-dev links to lost its files'
}

# expect_link <plugins|themes>/<name> <build>: a managed link to that build,
# which is on this host.
expect_link() {
	local entry="$1" text
	text="$(link_text "${entry%%/*}" "${entry#*/}" "$2")"
	[ -L "$SANDBOX_CONTENT/$entry" ] || fail "$entry is not a link"
	[ "$(readlink "$SANDBOX_CONTENT/$entry")" = "$text" ] || fail "$entry points at $(readlink "$SANDBOX_CONTENT/$entry"), not at $text"
	[ -d "$SANDBOX_CONTENT/$entry/" ] || fail "$entry does not lead to a build"
}

# expect_live_folder <plugins|themes>/<name>: a real folder with live's files.
expect_live_folder() {
	local entry="$1"
	if [ -L "$SANDBOX_CONTENT/$entry" ] || [ ! -d "$SANDBOX_CONTENT/$entry" ]; then
		fail "$entry is not a real folder"
	fi
	[ "$(cat "$SANDBOX_CONTENT/$entry/BUILD" 2>/dev/null)" = 'live build' ] || fail "$entry does not hold live's files"
}

# A reset parks what it replaces in side directories of wp-content, and
# removes them once it is final or taken back.
assert_no_side_directories() {
	local left
	left="$(find "$SANDBOX_CONTENT" -maxdepth 1 -name '.sandbox-sync-links-*' -print)"
	[ -z "$left" ] || fail "a side directory of a reset is still there: $left"
}

# status <php expression over $s>: the expression, with $s the decoded
# `wp sandbox-sync status --format=json`. A boolean prints as yes or no.
status() {
	local json
	json="$(wp sandbox-sync status --format=json --path="$SANDBOX" 2>/dev/null)" || fail 'the status of the sandbox could not be read'
	# The status is the last line that is JSON: a site with debug output on
	# prints notices ahead of it.
	JSON="$json" EXPRESSION="$1" php -r '
		$s = null;
		foreach ( array_reverse( preg_split( "/\\R/", trim( (string) getenv( "JSON" ) ) ) ) as $line ) {
			$decoded = json_decode( $line, true );
			if ( is_array( $decoded ) ) {
				$s = $decoded;
				break;
			}
		}
		$value = eval( "return " . getenv( "EXPRESSION" ) . ";" );
		echo is_bool( $value ) ? ( $value ? "yes" : "no" ) : ( is_scalar( $value ) ? $value : json_encode( $value ) );
	'
}

# record_has <option> <name>: whether the record of synced entries lists <name>.
record_has() {
	wp option get "$1" --format=json --path="$SANDBOX" | NAME="$2" php -r '$names = json_decode( stream_get_contents( STDIN ), true ); exit( is_array( $names ) && in_array( getenv( "NAME" ), $names, true ) ? 0 : 1 );'
}

# Runs a command on the sandbox that leaves WordPress's own cron alone. Any
# other command sends a wp-cron request once the worker of a job in the
# background is due, and that worker takes every step it has time for.
wp_without_cron() {
	wp --exec='define( "DISABLE_WP_CRON", true );' --path="$SANDBOX" "$@"
}

# Has the cron worker take the job in the background to its end, a slice per
# call, as the event it schedules does.
finish_job() {
	local attempt
	for attempt in $(seq 1 90); do
		if wp eval --path="$SANDBOX" 'SandboxSync\Sync_Runner::cron_worker(); exit( SandboxSync\Job::is_active( SandboxSync\Job::get() ) ? 1 : 0 );'; then
			return 0
		fi
		# Another worker holds the job, or the slice ran out of time.
		sleep 1
	done
	fail "the job in the background was still running after $attempt slices"
}

case "$PHASE" in
	seed)
		# Both sites start from nothing of this fixture, whatever a sync or a
		# reset made of it. A link is removed, never followed.
		rm -rf "$SOURCE_CONTENT"/plugins/rl-* "$SOURCE_CONTENT"/themes/rl-*
		rm -rf "$SANDBOX_CONTENT"/plugins/rl-* "$SANDBOX_CONTENT"/themes/rl-*
		rm -rf "$WORK"
		mkdir -p "$WORK"

		for entry in "${HOST_BUILDS[@]}"; do
			read -r dir name build <<<"$entry"
			host_build "$dir" "$name" "$build"
		done

		# The same link on both sites: nothing to do.
		managed_link "$SOURCE_CONTENT" plugins rl-same latest
		managed_link "$SANDBOX_CONTENT" plugins rl-same latest

		# A link to another build: re-pointed, to a channel and to a version.
		managed_link "$SOURCE_CONTENT" plugins rl-relink alpha
		managed_link "$SANDBOX_CONTENT" plugins rl-relink latest
		managed_link "$SOURCE_CONTENT" themes rl-theme-relink 2.0.1
		managed_link "$SANDBOX_CONTENT" themes rl-theme-relink latest

		# A folder where live has a link: replaced by the link. The link the
		# folder displaced, kept beside it, goes too.
		managed_link "$SOURCE_CONTENT" plugins rl-to-link latest
		sandbox_folder plugins rl-to-link
		ln -s "$(link_text plugins rl-to-link previous)" "$SANDBOX_CONTENT/plugins/rl-to-link--symlink"
		managed_link "$SOURCE_CONTENT" themes rl-theme-to-link latest
		sandbox_folder themes rl-theme-to-link

		# A link live has and the sandbox does not: created.
		managed_link "$SOURCE_CONTENT" plugins rl-new-link canary

		# A link where live has a folder: gives way to live's folder.
		live_folder plugins rl-to-folder
		managed_link "$SANDBOX_CONTENT" plugins rl-to-folder latest
		live_folder themes rl-theme-to-folder
		managed_link "$SANDBOX_CONTENT" themes rl-theme-to-folder latest

		# Left alone: a link to a checkout outside the host's builds, and a
		# folder that is a Git checkout.
		managed_link "$SOURCE_CONTENT" plugins rl-dev latest
		write_plugin "$WORK/checkouts/rl-dev" rl-dev 'RL rl-dev (checkout)'
		ln -s "$WORK/checkouts/rl-dev" "$SANDBOX_CONTENT/plugins/rl-dev"
		managed_link "$SOURCE_CONTENT" plugins rl-git latest
		sandbox_folder plugins rl-git
		mkdir -p "$SANDBOX_CONTENT/plugins/rl-git/.git"
		printf 'ref: refs/heads/trunk\n' >"$SANDBOX_CONTENT/plugins/rl-git/.git/HEAD"

		# Only the sandbox has it: kept, as by any sync with a record.
		sandbox_folder plugins rl-sandbox-only

		remember_layout
		;;

	verify-ordinary)
		assert_layout_unchanged 'an ordinary sync changed a link, or replaced a folder only the sandbox has'
		assert_no_side_directories
		[ "$(status '( $s["job"]["status"] ?? "" ) === "done"')" = yes ] || fail 'the ordinary sync did not complete'
		[ "$(status '! isset( $s["job"]["reset"] ) && ! isset( $s["job"]["reset_notices"] ) && ! isset( $s["last_report"]["reset"] )')" = yes ] || fail 'an ordinary sync reports as a reset'
		;;

	verify-refused)
		job_before="$(status '$s["job"]["id"] ?? ""')"
		if output="$(wp sandbox-sync run --path="$SANDBOX" --user=admin --reset --plugins=rl-relink --yes 2>&1)"; then
			fail '--reset was accepted together with --plugins'
		fi
		case "$output" in
			*'--reset cannot be combined with --plugins.'*) ;;
			*) fail "the refusal does not name the flag: $output" ;;
		esac
		[ "$(status '$s["job"]["id"] ?? ""')" = "$job_before" ] || fail 'a refused reset created a job'
		assert_layout_unchanged 'a refused reset changed a link or a folder'
		assert_no_side_directories
		;;

	verify-reset)
		[ "$(status '( $s["job"]["status"] ?? "" ) === "done" && ! empty( $s["job"]["reset"] )')" = yes ] || fail 'the last job is not a reset that completed'

		expect_link plugins/rl-same latest
		expect_link plugins/rl-relink alpha
		expect_link themes/rl-theme-relink 2.0.1
		expect_link plugins/rl-to-link latest
		if [ -e "$SANDBOX_CONTENT/plugins/rl-to-link--symlink" ] || [ -L "$SANDBOX_CONTENT/plugins/rl-to-link--symlink" ]; then
			fail 'plugins/rl-to-link--symlink is still beside the link that replaced the folder'
		fi
		expect_link themes/rl-theme-to-link latest
		expect_link plugins/rl-new-link canary
		expect_live_folder plugins/rl-to-folder
		expect_live_folder themes/rl-theme-to-folder

		assert_untouched plugins/rl-dev plugins/rl-git plugins/rl-sandbox-only
		[ -f "$SANDBOX_CONTENT/plugins/rl-git/.git/HEAD" ] || fail 'the Git checkout lost its .git'
		assert_no_side_directories
		# The parked folder and links are deleted by now: nothing went with them.
		assert_behind_links_intact

		# The folder the sync wrote is on record; the one only the sandbox has is not.
		record_has sandbox_sync_synced_plugins rl-to-folder || fail 'the plugins record does not list the folder that replaced a link'
		record_has sandbox_sync_synced_themes rl-theme-to-folder || fail 'the themes record does not list the folder that replaced a link'
		! record_has sandbox_sync_synced_plugins rl-sandbox-only || fail 'the plugins record lists a sandbox-only plugin'

		# What the reset reports: its counts, and why it left an entry alone.
		[ "$(status '$s["last_report"]["reset"]["counts"]["relinked"] ?? -1')" = 2 ] || fail 'the report does not count 2 links re-pointed'
		[ "$(status '$s["last_report"]["reset"]["counts"]["folders_to_links"] ?? -1')" = 2 ] || fail 'the report does not count 2 folders replaced by links'
		[ "$(status '$s["last_report"]["reset"]["counts"]["links_to_folders"] ?? -1')" = 2 ] || fail 'the report does not count 2 links replaced by folders'
		[ "$(status '$s["last_report"]["reset"]["counts"]["links_created"] ?? -1')" = 1 ] || fail 'the report does not count 1 link created'
		[ "$(status 'in_array( array( "dir" => "plugins", "name" => "rl-dev", "reason" => "sandbox_link_outside" ), $s["last_report"]["reset"]["left"] ?? array(), false )')" = yes ] || fail 'the report does not say why the link to a checkout was left alone'
		[ "$(status 'in_array( array( "dir" => "plugins", "name" => "rl-git", "reason" => "has_git" ), $s["last_report"]["reset"]["left"] ?? array(), false )')" = yes ] || fail 'the report does not say why the Git checkout was left alone'

		# A sync after this one is held to the layout the reset left.
		remember_layout
		;;

	work)
		finish_job
		;;

	cancel)
		# From the start to the request to cancel, no command lets the cron
		# worker in: the reset stops where this phase stops it.
		wp_without_cron eval-file "$FIXTURES/start-bg-job.php" reset --user=admin || fail 'the reset did not start'
		# One step per call (a slice with no time takes a single step), as far
		# as the step that puts the links of plugins/ in place.
		wp_without_cron eval '
			for ( $i = 0; $i < 5000; $i++ ) {
				$job = SandboxSync\Sync_Runner::process_slice( 0 );
				if ( ! SandboxSync\Job::is_active( $job ) ) {
					exit( 1 );
				}
				if ( isset( $job["reset_links"]["plugins"]["state"] ) && "applied" === $job["reset_links"]["plugins"]["state"] ) {
					exit( 0 );
				}
			}
			exit( 1 );
		' || fail 'the reset stopped before the links of plugins/ were in place'
		# Half way: the links of plugins/ are live's, and the content swap ran, so
		# live's folder holds the name of the link that gave way. The rollback
		# has to take that folder out before the link can return.
		expect_link plugins/rl-relink alpha
		expect_link plugins/rl-to-link latest
		expect_live_folder plugins/rl-to-folder
		# What plugins/ lost is parked under its own name. The side directories
		# of themes/ exist from the plan step on and prove nothing here.
		parked="$(find "$SANDBOX_CONTENT" -maxdepth 1 -name '.sandbox-sync-links-*-plugins-old' -print)"
		if [ -z "$parked" ] || [ ! -d "$parked" ]; then
			fail "the reset has no one side directory for what it moved out of plugins/: ${parked:-none}"
		fi
		if [ -L "$parked/rl-to-link" ] || [ ! -f "$parked/rl-to-link/SANDBOX" ]; then
			fail 'the sandbox folder plugins/rl-to-link is not parked beside plugins/'
		fi
		[ "plugins/rl-to-link sandbox-folder $(inode_of "$parked/rl-to-link")" = "$(awk '$1 == "plugins/rl-to-link"' "$WORK/layout")" ] || fail 'the parked plugins/rl-to-link is a copy, not the folder the sandbox had'
		[ -L "$parked/rl-to-folder" ] || fail 'the link plugins/rl-to-folder, which gave way to the folder of live, is not parked'
		[ "$(readlink "$parked/rl-to-folder")" = "$(link_text plugins rl-to-folder latest)" ] || fail "the parked plugins/rl-to-folder points at $(readlink "$parked/rl-to-folder")"
		[ -L "$parked/rl-to-link--symlink" ] || fail 'the backup link plugins/rl-to-link--symlink is not parked'
		[ "$(readlink "$parked/rl-to-link--symlink")" = "$(link_text plugins rl-to-link previous)" ] || fail "the parked plugins/rl-to-link--symlink points at $(readlink "$parked/rl-to-link--symlink")"

		wp_without_cron sandbox-sync cancel
		# The worker meets the request at its next checkpoint and rolls back.
		finish_job
		;;

	verify-restored)
		[ "$(status '$s["job"]["status"] ?? ""')" = cancelled ] || fail 'the reset is not recorded as cancelled'
		[ "$(status 'in_array( "The plugin and theme layout is as it was before the reset.", $s["job"]["reset_notices"] ?? array(), true )')" = yes ] || fail 'the cancelled reset does not say that the layout is as it was'
		assert_layout_unchanged 'a cancelled reset did not put every link and folder back'
		assert_no_side_directories
		assert_behind_links_intact
		;;

	*)
		fail "unknown phase '$PHASE'"
		;;
esac

echo "reset-layout [$PHASE]: ok"
