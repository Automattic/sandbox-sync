<?php
/**
 * Reset_Layout tests: how a reset decides, per top-level entry of plugins/
 * and themes/, what to change so the sandbox is laid out like live.
 */

use SandboxSync\Admin_Page;
use SandboxSync\Auth;
use SandboxSync\Connections;
use SandboxSync\Disk_Space;
use SandboxSync\Error_Info;
use SandboxSync\Files;
use SandboxSync\Job;
use SandboxSync\Remembered_Options;
use SandboxSync\Reset_Layout;
use SandboxSync\Safety;
use SandboxSync\Source_Endpoints;
use SandboxSync\Start_Confirmation;
use SandboxSync\Sync_Runner;

/**
 * One top-level entry, as read_live() and local_entries() list them.
 *
 * @param string $name Entry name.
 * @param string $kind 'link', 'dir' or 'file'.
 * @param string $text Link text, '' for a folder or a file.
 * @param bool   $git  Whether a folder holds a .git.
 * @return array<string, mixed>
 */
function ss_layout_entry( $name, $kind, $text = '', $git = false ) {
	return array(
		'name' => $name,
		'kind' => $kind,
		'text' => $text,
		'git'  => $git,
	);
}

/**
 * The text of a managed link.
 *
 * @param string $slug    Entry name.
 * @param string $segment Build the link points at.
 * @param string $dir     'plugins' or 'themes'.
 * @return string
 */
function ss_layout_text( $slug, $segment, $dir = 'plugins' ) {
	return '../../../wordpress/' . $dir . '/' . $slug . '/' . $segment;
}

/**
 * One operation, as decide_dir() returns them.
 *
 * @param string      $name Path the operation changes.
 * @param string      $rule Rule name.
 * @param array       $was  Kind and text before.
 * @param array       $to   Kind and text after.
 * @param string|null $base Base entry name, when it is not $name.
 * @return array<string, mixed>
 */
function ss_layout_op( $name, $rule, $was, $to, $base = null ) {
	return array(
		'name' => $name,
		'rule' => $rule,
		'for'  => null === $base ? $name : $base,
		'was'  => array(
			'kind' => $was[0],
			'text' => $was[1],
		),
		'to'   => array(
			'kind' => $to[0],
			'text' => $to[1],
		),
	);
}

/**
 * Live's answer to the `plugins` action, reduced to what a reset reads.
 *
 * @param array[]  $links Pairs of name and link text in plugins/.
 * @param string[] $dirs  Real folders in plugins/.
 * @param string[] $files Files in plugins/.
 * @return array<string, mixed>
 */
function ss_layout_live_answer( array $links, array $dirs = array(), array $files = array() ) {
	$names = array();
	foreach ( $links as $pair ) {
		$names[] = $pair[0];
	}
	return array(
		'plugins'      => array(),
		'tops'         => array(
			'plugins' => array(
				'dirs'  => $dirs,
				'files' => $files,
				'links' => $names,
			),
			'themes'  => array(
				'dirs'  => array(),
				'files' => array(),
				'links' => array(),
			),
		),
		'reset_layout' => array(
			'release' => SANDBOX_SYNC_VERSION,
			'plugins' => $links,
			'themes'  => array(),
		),
	);
}

/**
 * The error code of a result, or '' when it is not an error.
 *
 * @param mixed $result Value a function returned.
 * @return string
 */
function ss_layout_code( $result ) {
	return is_wp_error( $result ) ? (string) $result->get_error_code() : '';
}

$rl_every_build = function () {
	return true;
};
$rl_no_build    = function () {
	return false;
};

ss_test_section( 'Reset layout: which link texts are managed links' );

ss_assert_same( array( 'plugins', 'themes' ), Reset_Layout::DIRS, 'a reset lays out plugins/ and themes/ only' );
ss_assert_same( '--symlink', Reset_Layout::BACKUP_SUFFIX, 'the backup link of an entry carries the suffix the plugin picker reads' );
ss_assert_same( '../../../wordpress/plugins/x/latest', Reset_Layout::canonical_text( 'plugins', 'x', 'latest' ), 'the text of a managed link is written from the directory, the entry name and the segment' );
ss_assert_same( '../../../wordpress/themes/a-theme/2.1.0', Reset_Layout::canonical_text( 'themes', 'a-theme', '2.1.0' ), 'a theme link names the themes tree' );

foreach ( array( 'latest', 'alpha', 'canary', 'previous', '6.62.2', '3.17.0-alpha.1' ) as $rl_segment ) {
	ss_assert_same( $rl_segment, Reset_Layout::segment( '../../../wordpress/plugins/x/' . $rl_segment, 'plugins', 'x' ), "a link to the {$rl_segment} build of its own entry is a managed link" );
}
ss_assert_same( '0' . str_repeat( '1', 63 ), Reset_Layout::segment( '../../../wordpress/plugins/x/0' . str_repeat( '1', 63 ), 'plugins', 'x' ), 'a version of 64 characters is still a segment' );
ss_assert_same( 'canary', Reset_Layout::segment( '../../../wordpress/themes/a-theme/canary', 'themes', 'a-theme' ), 'a theme link is read against the themes tree' );

ss_assert_same( null, Reset_Layout::segment( '/wordpress/plugins/x/latest', 'plugins', 'x' ), 'an absolute text is not a managed link' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/y/latest', 'plugins', 'x' ), 'a link into the tree of another entry is not a managed link' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/themes/x/latest', 'plugins', 'x' ), 'a themes text is not a managed link in plugins/' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/x/../y', 'plugins', 'x' ), 'a text that climbs out of the entry tree is not a managed link' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/x/..', 'plugins', 'x' ), 'a parent directory is not a segment' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/x/', 'plugins', 'x' ), 'an empty segment is not a managed link' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/x', 'plugins', 'x' ), 'a text with no segment is not a managed link' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/x/1' . str_repeat( '0', 64 ), 'plugins', 'x' ), 'a version of 65 characters is not a segment' );
ss_assert_same( null, Reset_Layout::segment( "../../../wordpress/plugins/x/latest\n", 'plugins', 'x' ), 'a trailing newline after a channel name is refused' );
ss_assert_same( null, Reset_Layout::segment( "../../../wordpress/plugins/x/6.62.2\n", 'plugins', 'x' ), 'a trailing newline after a version is refused' );
ss_assert_same( null, Reset_Layout::segment( './../../../wordpress/plugins/x/latest', 'plugins', 'x' ), 'a text that is not written exactly as the host writes it is refused' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/x/latest/', 'plugins', 'x' ), 'a trailing slash is refused' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/x/trunk', 'plugins', 'x' ), 'a name that is neither a channel nor a version is not a segment' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/x/v1.2.0', 'plugins', 'x' ), 'a version starts with a digit' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/mu-plugins/x/latest', 'mu-plugins', 'x' ), 'no link in another directory is a managed link' );
ss_assert_same( null, Reset_Layout::segment( '../../../wordpress/plugins/a/b/latest', 'plugins', 'a/b' ), 'an entry name with a slash has no managed link' );
ss_assert_same( null, Reset_Layout::segment( false, 'plugins', 'x' ), 'a link that could not be read is not a managed link' );

ss_assert_same( true, Reset_Layout::name_is_safe( 'newspack-plugin' ), 'a plugin slug is a safe name' );
ss_assert_same( true, Reset_Layout::name_is_safe( 'hello.php' ), 'a name with a dot is safe' );
ss_assert_same( true, Reset_Layout::name_is_safe( '2024' ), 'a name made of digits is safe' );
ss_assert_same( true, Reset_Layout::name_is_safe( 'Under_score' ), 'letters of both cases and an underscore are safe' );
ss_assert_same( false, Reset_Layout::name_is_safe( '.' ), 'the directory itself is not an entry name' );
ss_assert_same( false, Reset_Layout::name_is_safe( '..' ), 'the parent directory is not an entry name' );
ss_assert_same( false, Reset_Layout::name_is_safe( '' ), 'an empty name is not safe' );
ss_assert_same( false, Reset_Layout::name_is_safe( 'a/b' ), 'a name with a slash is not safe' );
ss_assert_same( false, Reset_Layout::name_is_safe( 'two words' ), 'a name with a space is not safe' );
ss_assert_same( false, Reset_Layout::name_is_safe( "name\n" ), 'a name with a trailing newline is not safe' );
ss_assert_same( false, Reset_Layout::name_is_safe( 2024 ), 'only a string is a name' );

ss_test_section( 'Reset layout: what live reports about its links' );

$rl_root    = sys_get_temp_dir() . '/ss-reset-layout-' . bin2hex( random_bytes( 4 ) );
$rl_content = $rl_root . '/htdocs/wp-content';
$rl_plugins = $rl_content . '/plugins';
$rl_themes  = $rl_content . '/themes';
$rl_host    = $rl_root . '/wordpress';

// The host tree: every build of a package, and the links that name a channel.
foreach ( array( 'plugins/newspack-blocks/4.0.0', 'plugins/newspack-plugin/6.20.1', 'plugins/newspack-plugin/6.21.0-alpha.1', 'plugins/branch-build/1.0.0', 'plugins/2025/1.0.0', 'themes/newspack-theme/2.0.0' ) as $rl_build ) {
	mkdir( $rl_host . '/' . $rl_build, 0755, true );
}
symlink( '4.0.0', $rl_host . '/plugins/newspack-blocks/latest' );
symlink( '6.20.1', $rl_host . '/plugins/newspack-plugin/latest' );
symlink( '6.21.0-alpha.1', $rl_host . '/plugins/newspack-plugin/alpha' );
symlink( '1.0.0', $rl_host . '/plugins/branch-build/latest' );
symlink( '1.0.0', $rl_host . '/plugins/2025/latest' );
symlink( '2.0.0', $rl_host . '/themes/newspack-theme/latest' );

// A site: two managed links, a branch build with its backup link, a checkout,
// a plain folder, a file, and a link whose name JSON could read as a number.
mkdir( $rl_plugins . '/2024', 0755, true );
mkdir( $rl_plugins . '/branch-build', 0755, true );
mkdir( $rl_plugins . '/checkout/.git', 0755, true );
mkdir( $rl_themes, 0755, true );
mkdir( $rl_root . '/elsewhere', 0755, true );
file_put_contents( $rl_plugins . '/hello.php', '<?php' );
symlink( ss_layout_text( '2025', 'latest' ), $rl_plugins . '/2025' );
symlink( ss_layout_text( 'branch-build', 'latest' ), $rl_plugins . '/branch-build--symlink' );
symlink( ss_layout_text( 'newspack-blocks', 'latest' ), $rl_plugins . '/newspack-blocks' );
symlink( ss_layout_text( 'newspack-plugin', 'alpha' ), $rl_plugins . '/newspack-plugin' );
symlink( ss_layout_text( 'newspack-theme', 'latest', 'themes' ), $rl_themes . '/newspack-theme' );

ss_assert( is_dir( $rl_plugins . '/newspack-plugin' ) && '6.21.0-alpha.1' === basename( (string) realpath( $rl_plugins . '/newspack-plugin' ) ), 'the fixture link resolves to a build in the host tree beside the docroot' );

$rl_plugin_pairs = array(
	array( '2025', ss_layout_text( '2025', 'latest' ) ),
	array( 'branch-build--symlink', ss_layout_text( 'branch-build', 'latest' ) ),
	array( 'newspack-blocks', ss_layout_text( 'newspack-blocks', 'latest' ) ),
	array( 'newspack-plugin', ss_layout_text( 'newspack-plugin', 'alpha' ) ),
);
ss_assert_same( $rl_plugin_pairs, Reset_Layout::link_texts( $rl_plugins ), 'every top-level link is listed with its text as written, in name order, the backup link included; folders and files are not' );
ss_assert_same( array(), Reset_Layout::link_texts( $rl_root . '/missing' ), 'a missing directory has no links' );
symlink( $rl_plugins, $rl_root . '/plugins-link' );
ss_assert_same( array(), Reset_Layout::link_texts( $rl_root . '/plugins-link' ), 'a directory that is itself a link is not listed, as in the layout live already reports' );

$rl_payload = Reset_Layout::live_payload( $rl_content );
ss_assert_same(
	array(
		'release' => SANDBOX_SYNC_VERSION,
		'plugins' => $rl_plugin_pairs,
		'themes'  => array( array( 'newspack-theme', ss_layout_text( 'newspack-theme', 'latest', 'themes' ) ) ),
	),
	$rl_payload,
	'live reports its release and, per directory, each link as a pair of name and text'
);
$rl_listing = Files::top_level_listing( $rl_plugins );
ss_assert_same( $rl_listing['links'], array_column( $rl_payload['plugins'], 0 ), 'the links reported for a reset are the links the layout report already names' );

// A site whose links are no managed links. What live sends is each text as
// written, so a text is whatever the link holds. The sandbox reads a name and
// a segment from it, and writes no link from a text it was sent.
$rl_dev_content = $rl_root . '/dev/htdocs/wp-content';
mkdir( $rl_dev_content . '/plugins', 0755, true );
mkdir( $rl_dev_content . '/themes', 0755, true );
symlink( $rl_root . '/elsewhere', $rl_dev_content . '/plugins/checkout-link' );
symlink( '../../../wordpress/plugins/newspack-plugin/alpha/../../../../elsewhere', $rl_dev_content . '/plugins/newspack-plugin' );
$rl_dev_pairs = array(
	array( 'checkout-link', $rl_root . '/elsewhere' ),
	array( 'newspack-plugin', '../../../wordpress/plugins/newspack-plugin/alpha/../../../../elsewhere' ),
);
ss_assert_same( $rl_dev_pairs, Reset_Layout::live_payload( $rl_dev_content )['plugins'], 'a link that is no managed link is reported with its text as written too: an absolute path, or a path that leaves the builds of its entry' );
$rl_dev_read = Reset_Layout::read_live( ss_layout_live_answer( $rl_dev_pairs ) );
ss_assert_same( $rl_dev_pairs, is_array( $rl_dev_read ) ? array_map( null, array_column( $rl_dev_read['plugins'], 'name' ), array_column( $rl_dev_read['plugins'], 'text' ) ) : $rl_dev_read, 'the sandbox reads both texts as they were sent' );
$rl_dev_decided = Reset_Layout::decide_dir( 'plugins', is_array( $rl_dev_read ) ? $rl_dev_read['plugins'] : array(), array(), array(), $rl_every_build );
ss_assert_same( array(), $rl_dev_decided['ops'], 'and writes no link from either: a text that is not exactly a managed link gives no operation' );
ss_assert_same( array( 'live_target_outside', 'live_target_outside' ), array_column( $rl_dev_decided['left'], 'reason' ), 'both entries are left alone, as links that do not point at the host\'s builds of the entry' );

$rl_is_root = function_exists( 'posix_geteuid' ) && 0 === posix_geteuid();
if ( $rl_is_root ) {
	echo "  SKIPPED: running as root, for whom an unreadable directory lists all the same.\n";
} else {
	mkdir( $rl_root . '/closed/plugins', 0755, true );
	mkdir( $rl_root . '/closed/themes', 0755, true );
	chmod( $rl_root . '/closed/plugins', 0000 );
	$rl_thrown = false;
	try {
		Reset_Layout::live_payload( $rl_root . '/closed' );
	} catch ( \Throwable $rl_error ) {
		$rl_thrown = true;
	}
	chmod( $rl_root . '/closed/plugins', 0755 );
	ss_assert( $rl_thrown, 'a directory that cannot be listed stops the report instead of reading as a directory with no links' );
}

ss_test_section( 'Reset layout: reading what live reported' );

// The sandbox reads the answer after it travelled as JSON.
$rl_answer = json_decode(
	(string) json_encode(
		array(
			'plugins'      => array(),
			'tops'         => array(
				'plugins' => $rl_listing,
				'themes'  => Files::top_level_listing( $rl_themes ),
			),
			'reset_layout' => $rl_payload,
		)
	),
	true
);
$rl_read   = Reset_Layout::read_live( $rl_answer );
ss_assert_same(
	array(
		'plugins' => array(
			ss_layout_entry( '2024', 'dir' ),
			ss_layout_entry( '2025', 'link', ss_layout_text( '2025', 'latest' ) ),
			ss_layout_entry( 'branch-build', 'dir' ),
			ss_layout_entry( 'branch-build--symlink', 'link', ss_layout_text( 'branch-build', 'latest' ) ),
			ss_layout_entry( 'checkout', 'dir' ),
			ss_layout_entry( 'hello.php', 'file' ),
			ss_layout_entry( 'newspack-blocks', 'link', ss_layout_text( 'newspack-blocks', 'latest' ) ),
			ss_layout_entry( 'newspack-plugin', 'link', ss_layout_text( 'newspack-plugin', 'alpha' ) ),
		),
		'themes'  => array(
			ss_layout_entry( 'newspack-theme', 'link', ss_layout_text( 'newspack-theme', 'latest', 'themes' ) ),
		),
	),
	$rl_read,
	'a usable answer gives, per directory, every entry by name with its kind and link text; a name like 2024 stays a string and live never reports a checkout'
);

$rl_good = ss_layout_live_answer( array( array( 'a', ss_layout_text( 'a', 'latest' ) ) ), array( 'b' ), array( 'c.php' ) );
ss_assert_same( '', ss_layout_code( Reset_Layout::read_live( $rl_good ) ), 'an answer built like live builds it is usable' );

$rl_older = $rl_good;
unset( $rl_older['reset_layout'] );
ss_assert_same( 'reset_needs_newer_live', ss_layout_code( Reset_Layout::read_live( $rl_older ) ), 'a live release that does not report its links cannot be reset from' );

$rl_other                            = $rl_good;
$rl_other['reset_layout']['release'] = SANDBOX_SYNC_VERSION . '.1';
ss_assert_same( 'reset_release_differs', ss_layout_code( Reset_Layout::read_live( $rl_other ) ), 'another release on live refuses the reset' );
unset( $rl_other['reset_layout']['release'] );
ss_assert_same( 'reset_release_differs', ss_layout_code( Reset_Layout::read_live( $rl_other ) ), 'an answer that names no release is not this release' );

$rl_failed = new WP_Error( 'http_500', 'Live answered with an error.' );
ss_assert_same( $rl_failed, Reset_Layout::read_live( $rl_failed ), 'a request that failed is passed on as it is' );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( 'not an answer' ) ), 'an answer that is not a list of keys cannot be used' );

$rl_bad                 = $rl_good;
$rl_bad['reset_layout'] = 'none';
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a layout that is not a list of keys is refused' );

$rl_bad                            = $rl_good;
$rl_bad['reset_layout']['plugins'] = array( array( 'a', 7 ) );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a pair that holds something other than two strings is refused' );

$rl_bad                            = $rl_good;
$rl_bad['reset_layout']['plugins'] = array( array( 'a', ss_layout_text( 'a', 'latest' ), 'extra' ) );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a pair with a third value is refused' );

$rl_bad                            = $rl_good;
$rl_bad['reset_layout']['plugins'] = array( 'a' => ss_layout_text( 'a', 'latest' ) );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'links keyed by name are refused: a key like 2024 would arrive as a number' );

$rl_bad = $rl_good;
unset( $rl_bad['reset_layout']['themes'] );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a layout that leaves a directory out is refused' );

$rl_bad                            = $rl_good;
$rl_bad['reset_layout']['plugins'] = array( array( 'a', str_repeat( 'x', 256 ) ) );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a link text of 256 bytes is refused' );
$rl_bad['reset_layout']['plugins'] = array( array( 'a', str_repeat( 'x', 255 ) ) );
ss_assert_same( '', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a link text of 255 bytes is read' );

$rl_long_name = str_repeat( 'n', 256 );
$rl_bad       = ss_layout_live_answer( array( array( $rl_long_name, ss_layout_text( 'a', 'latest' ) ) ) );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'an entry name of 256 bytes is refused' );

$rl_many = array();
for ( $rl_i = 0; $rl_i < 2001; $rl_i++ ) {
	$rl_many[] = array( 'p' . $rl_i, ss_layout_text( 'p' . $rl_i, 'latest' ) );
}
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( ss_layout_live_answer( $rl_many ) ) ), 'more than 2000 links in a directory are refused' );
array_pop( $rl_many );
ss_assert_same( '', ss_layout_code( Reset_Layout::read_live( ss_layout_live_answer( $rl_many ) ) ), '2000 links in a directory are read' );

$rl_bad                             = $rl_good;
$rl_bad['tops']['plugins']['links'] = array( 'a', 'unreported' );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a link the layout names without its text refuses the reset' );

$rl_bad                             = $rl_good;
$rl_bad['tops']['plugins']['links'] = array();
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a link text for a name the layout does not list as a link refuses the reset' );

$rl_bad                            = $rl_good;
$rl_bad['reset_layout']['plugins'] = array( array( 'a', ss_layout_text( 'a', 'latest' ) ), array( 'a', ss_layout_text( 'a', 'alpha' ) ) );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a link reported twice is refused' );

$rl_bad                            = $rl_good;
$rl_bad['tops']['plugins']['dirs'] = array( 'a', 'b' );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a name reported as a link and as a folder is refused' );

$rl_bad = $rl_good;
unset( $rl_bad['tops']['themes'] );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'an answer with no layout for a directory is refused' );

$rl_bad                             = $rl_good;
$rl_bad['tops']['plugins']['files'] = array( 12 );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Reset_Layout::read_live( $rl_bad ) ), 'a layout that names something other than strings is refused' );

ss_test_section( 'Reset layout: what the sandbox holds' );

$rl_local = Reset_Layout::local_entries( $rl_plugins );
ss_assert_same(
	array(
		ss_layout_entry( '2024', 'dir' ),
		ss_layout_entry( '2025', 'link', ss_layout_text( '2025', 'latest' ) ),
		ss_layout_entry( 'branch-build', 'dir' ),
		ss_layout_entry( 'branch-build--symlink', 'link', ss_layout_text( 'branch-build', 'latest' ) ),
		ss_layout_entry( 'checkout', 'dir', '', true ),
		ss_layout_entry( 'hello.php', 'file' ),
		ss_layout_entry( 'newspack-blocks', 'link', ss_layout_text( 'newspack-blocks', 'latest' ) ),
		ss_layout_entry( 'newspack-plugin', 'link', ss_layout_text( 'newspack-plugin', 'alpha' ) ),
	),
	$rl_local,
	'the sandbox lists every top-level entry with its kind, its link text as written, and whether a folder holds a .git'
);
ss_assert_same( array(), Reset_Layout::local_entries( $rl_root . '/missing' ), 'a missing directory holds nothing' );
ss_assert_same( array(), Reset_Layout::local_entries( $rl_root . '/plugins-link' ), 'a directory that is itself a link is not read' );

// A second site, whose folders hold a .git of every kind Git or a person writes:
// a file in a linked worktree or a submodule, a link, and none.
$rl_worktrees = $rl_root . '/worktrees/htdocs/wp-content/plugins';
foreach ( array( 'git-file', 'git-link', 'no-git' ) as $rl_folder ) {
	mkdir( $rl_worktrees . '/' . $rl_folder, 0755, true );
}
file_put_contents( $rl_worktrees . '/git-file/.git', "gitdir: /home/dev/repo/.git/worktrees/git-file\n" );
symlink( $rl_root . '/no-such-repo/.git', $rl_worktrees . '/git-link/.git' );
file_put_contents( $rl_worktrees . '/no-git/.gitignore', "node_modules\n" );
ss_assert( is_link( $rl_worktrees . '/git-link/.git' ) && ! file_exists( $rl_worktrees . '/git-link/.git' ), 'the fixture .git link points at nothing' );

$rl_worktree_entries = Reset_Layout::local_entries( $rl_worktrees );
ss_assert_same(
	array(
		ss_layout_entry( 'git-file', 'dir', '', true ),
		ss_layout_entry( 'git-link', 'dir', '', true ),
		ss_layout_entry( 'no-git', 'dir' ),
	),
	$rl_worktree_entries,
	'a folder holds a .git when that is a file, as in a linked worktree, or a link, even one that points at nothing; a .gitignore is no .git'
);
$rl_worktree_live = array();
foreach ( array( 'git-file', 'git-link', 'no-git' ) as $rl_folder ) {
	$rl_worktree_live[] = ss_layout_entry( $rl_folder, 'link', ss_layout_text( $rl_folder, 'latest' ) );
}
$rl_worktree_decided = Reset_Layout::decide_dir( 'plugins', $rl_worktree_live, $rl_worktree_entries, array(), $rl_every_build );
ss_assert_same(
	array(
		array(
			'name'   => 'git-file',
			'reason' => 'has_git',
		),
		array(
			'name'   => 'git-link',
			'reason' => 'has_git',
		),
	),
	$rl_worktree_decided['left'],
	'a linked worktree and a folder with a .git link are checkouts: neither is replaced by a link like live\'s'
);
ss_assert_same( array( 'no-git' ), array_column( $rl_worktree_decided['ops'], 'name' ), 'the folder beside them with no .git is the only one replaced' );
// A .git protects a folder from live's link, not from live's folder.
$rl_worktree_live = array();
foreach ( array( 'git-file', 'git-link', 'no-git' ) as $rl_folder ) {
	$rl_worktree_live[] = ss_layout_entry( $rl_folder, 'dir' );
}
ss_assert_same(
	array(
		'ops'  => array(),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', $rl_worktree_live, $rl_worktree_entries, array(), $rl_every_build ),
	'where live holds a real folder of the same name, a checkout gets no rule and is not reported as left alone: the sync replaces it with live\'s copy, as it does any folder'
);

// A name held by something that is neither a link, a folder nor a regular
// file. A FIFO stands for every such entry; not every PHP build can make one.
ss_assert( function_exists( 'posix_mkfifo' ) || false === getenv( 'CI' ), 'CI has the posix extension, so the FIFO below is made there' );
if ( ! function_exists( 'posix_mkfifo' ) ) {
	echo "  SKIPPED: this PHP has no posix extension, so no FIFO can be made.\n";
} else {
	$rl_special = $rl_root . '/special/htdocs/wp-content/plugins';
	mkdir( $rl_special . '/folder', 0755, true );
	file_put_contents( $rl_special . '/plain.php', '<?php' );
	posix_mkfifo( $rl_special . '/pipe', 0644 );
	clearstatcache( true );
	ss_assert( file_exists( $rl_special . '/pipe' ) && ! is_file( $rl_special . '/pipe' ) && ! is_dir( $rl_special . '/pipe' ) && ! is_link( $rl_special . '/pipe' ), 'the fixture holds a FIFO: it exists, and is no link, no folder and no regular file' );
	$rl_special_entries = Reset_Layout::local_entries( $rl_special );
	ss_assert_same(
		array(
			ss_layout_entry( 'folder', 'dir' ),
			ss_layout_entry( 'pipe', 'file' ),
			ss_layout_entry( 'plain.php', 'file' ),
		),
		$rl_special_entries,
		'an entry that is neither a link nor a folder is listed as a file, whether it is a regular file or not: its name is taken'
	);
	$rl_special_live    = array(
		ss_layout_entry( 'pipe', 'link', ss_layout_text( 'pipe', 'latest' ) ),
		ss_layout_entry( 'plain.php', 'link', ss_layout_text( 'plain.php', 'latest' ) ),
	);
	$rl_special_decided = Reset_Layout::decide_dir( 'plugins', $rl_special_live, $rl_special_entries, array(), $rl_every_build );
	ss_assert_same( array(), $rl_special_decided['ops'], 'where live holds a managed link under the name of a FIFO, no link is planned over it' );
	ss_assert_same(
		array(
			array(
				'name'   => 'pipe',
				'reason' => 'not_a_directory',
			),
			array(
				'name'   => 'plain.php',
				'reason' => 'not_a_directory',
			),
		),
		$rl_special_decided['left'],
		'the FIFO is left alone and reported before the reset starts, for the reason a regular file is'
	);
	// ss_test_rmrf() removes links, folders and regular files only.
	unlink( $rl_special . '/pipe' );
}

ss_test_section( 'Reset layout: the rule for each entry' );

$rl_latest = ss_layout_text( 'pkg', 'latest' );
$rl_alpha  = ss_layout_text( 'pkg', 'alpha' );
$rl_none   = array( 'none', '' );
$rl_empty  = array(
	'ops'  => array(),
	'left' => array(),
);

ss_assert_same(
	$rl_empty,
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array(), $rl_every_build ),
	'a managed link with the same text on both sites is left as it is, and not reported'
);

$rl_asked  = array();
$rl_record = function ( $text ) use ( &$rl_asked ) {
	$rl_asked[] = $text;
	return true;
};
ss_assert_same(
	array(
		'ops'  => array( ss_layout_op( 'pkg', 'relink', array( 'link', $rl_latest ), array( 'link', $rl_alpha ) ) ),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ) ), array(), $rl_record ),
	'a managed link on another segment than live is re-pointed to live\'s segment'
);
ss_assert_same( array( $rl_alpha ), $rl_asked, 'the build is looked for through the link text the sandbox would write' );
ss_assert_same(
	array(
		'ops'  => array( ss_layout_op( 'pkg', 'relink', array( 'link', $rl_latest ), array( 'link', $rl_alpha ) ) ),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ), ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ), array(), $rl_every_build ),
	'a re-pointed link is only re-pointed: the managed backup link beside it stays'
);

ss_assert_same(
	array(
		'ops'  => array( ss_layout_op( 'pkg', 'folder_to_link', array( 'dir', '' ), array( 'link', $rl_alpha ) ) ),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'dir' ) ), array(), $rl_every_build ),
	'a real folder where live has a managed link is replaced by a link like live\'s'
);
ss_assert_same(
	array(
		'ops'  => array(
			ss_layout_op( 'pkg', 'folder_to_link', array( 'dir', '' ), array( 'link', $rl_alpha ) ),
			ss_layout_op( 'pkg--symlink', 'remove_backup', array( 'link', $rl_latest ), $rl_none, 'pkg' ),
		),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ), array(), $rl_every_build ),
	'the managed backup link beside a folder that becomes a link is removed with it'
);
ss_assert_same(
	array(
		'ops'  => array(
			ss_layout_op( 'pkg', 'folder_to_link', array( 'dir', '' ), array( 'link', $rl_alpha ) ),
			ss_layout_op( 'pkg--symlink', 'remove_backup', array( 'link', $rl_latest ), $rl_none, 'pkg' ),
		),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ), ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ), array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ), array(), $rl_every_build ),
	'that backup link goes even when live has one beside its link'
);

ss_assert_same(
	array(
		'ops'  => array( ss_layout_op( 'pkg', 'create_link', $rl_none, array( 'link', $rl_alpha ) ) ),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array(), array(), $rl_every_build ),
	'a managed link live has and the sandbox lacks is created'
);
ss_assert_same(
	array(
		'ops'  => array( ss_layout_op( 'pkg', 'create_link', $rl_none, array( 'link', $rl_alpha ) ) ),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ), array(), $rl_every_build ),
	'a backup link with no entry beside it does not stand in for the entry'
);

ss_assert_same(
	array(
		'ops'  => array( ss_layout_op( 'pkg', 'link_to_folder', array( 'link', $rl_latest ), array( 'dir', '' ) ) ),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'dir' ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ) ), array(), $rl_no_build ),
	'a managed link where live has a real folder gives way to live\'s folder, whatever builds the host holds'
);
ss_assert_same(
	array(
		'ops'  => array(
			ss_layout_op( 'pkg', 'link_to_folder', array( 'link', $rl_latest ), array( 'dir', '' ) ),
			ss_layout_op( 'pkg--symlink', 'remove_backup', array( 'link', $rl_alpha ), $rl_none, 'pkg' ),
		),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'dir' ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ), ss_layout_entry( 'pkg--symlink', 'link', $rl_alpha ) ), array(), $rl_every_build ),
	'a managed backup link beside the sandbox link is removed when live has none'
);
ss_assert_same(
	array(
		'ops'  => array( ss_layout_op( 'pkg', 'link_to_folder', array( 'link', $rl_latest ), array( 'dir', '' ) ) ),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ), ss_layout_entry( 'pkg--symlink', 'link', '/somewhere/else' ) ), array(), $rl_every_build ),
	'the sandbox backup link stays when live has a branch build with its own, and no backup link is created or re-pointed'
);
ss_assert_same(
	array(
		'ops'  => array( ss_layout_op( 'pkg', 'link_to_folder', array( 'link', $rl_latest ), array( 'dir', '' ) ) ),
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ) ), array(), $rl_every_build ),
	'live\'s backup link is never an entry of its own: the sandbox gets no link under that name'
);

foreach (
	array(
		'a real folder on both sites'            => array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg', 'dir', '', true ) ),
		'a file on both sites'                   => array( ss_layout_entry( 'pkg', 'file' ), ss_layout_entry( 'pkg', 'file' ) ),
		'a folder on live, a file here'          => array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg', 'file' ) ),
		'a folder only live has'                 => array( ss_layout_entry( 'pkg', 'dir' ), null ),
		'a file only live has'                   => array( ss_layout_entry( 'pkg', 'file' ), null ),
		'a folder only the sandbox has'          => array( null, ss_layout_entry( 'pkg', 'dir' ) ),
		'a managed link only the sandbox has'    => array( null, ss_layout_entry( 'pkg', 'link', $rl_latest ) ),
		'a checkout link only the sandbox has'   => array( null, ss_layout_entry( 'pkg', 'link', '/home/dev/pkg' ) ),
		'the same checkout link on both sites'   => array( ss_layout_entry( 'pkg', 'link', '/srv/shared/pkg' ), ss_layout_entry( 'pkg', 'link', '/srv/shared/pkg' ) ),
		'a backup link only live has'            => array( ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ), null ),
		'a backup link only the sandbox has'     => array( null, ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ),
		'a real folder named like a backup link' => array( ss_layout_entry( 'pkg--symlink', 'dir' ), ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ),
	) as $rl_case => $rl_sides
) {
	ss_assert_same(
		$rl_empty,
		Reset_Layout::decide_dir( 'plugins', array_values( array_filter( array( $rl_sides[0] ) ) ), array_values( array_filter( array( $rl_sides[1] ) ) ), array(), $rl_every_build ),
		"{$rl_case} gets no rule and is not reported: the ordinary sync handles it"
	);
}

ss_test_section( 'Reset layout: entries a reset leaves alone, and why' );

/**
 * The reason decide_dir() gives for leaving the one entry it was asked about.
 *
 * @param array[]  $live         Live's entries.
 * @param array[]  $local        The sandbox's entries.
 * @param callable $build_exists Whether a build exists on the sandbox host.
 * @param string   $dir          'plugins' or 'themes'.
 * @return mixed The reason, or the whole result when it is not a single left-alone entry.
 */
function ss_layout_reason( array $live, array $local, callable $build_exists, $dir = 'plugins' ) {
	$decided = Reset_Layout::decide_dir( $dir, $live, $local, array(), $build_exists );
	if ( array() === $decided['ops'] && 1 === count( $decided['left'] ) && array( 'name', 'reason' ) === array_keys( $decided['left'][0] ) ) {
		return $decided['left'][0]['reason'];
	}
	return $decided;
}

ss_assert_same(
	array(
		'ops'  => array(),
		'left' => array(
			array(
				'name'   => 'pkg',
				'reason' => 'sandbox_link_outside',
			),
		),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'link', '/home/dev/pkg' ) ), array(), $rl_every_build ),
	'a sandbox link to a development checkout is never re-pointed: it is left alone and named with the reason'
);
ss_assert_same( 'sandbox_link_outside', ss_layout_reason( array( ss_layout_entry( 'pkg', 'dir' ) ), array( ss_layout_entry( 'pkg', 'link', '../../dev/pkg' ) ), $rl_every_build ), 'a sandbox link to a development checkout never gives way to live\'s folder' );
ss_assert_same( 'sandbox_link_outside', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'link', ss_layout_text( 'other', 'latest' ) ) ), $rl_every_build ), 'a sandbox link into the host tree of another entry is not a managed link' );
ss_assert_same( 'sandbox_link_outside', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg--symlink', 'link', '/home/dev/pkg' ) ), $rl_every_build ), 'a folder whose backup link is not a managed link stays, with its backup link' );
ss_assert_same( 'sandbox_link_outside', ss_layout_reason( array( ss_layout_entry( 'pkg', 'dir' ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ), ss_layout_entry( 'pkg--symlink', 'link', '/home/dev/pkg' ) ), $rl_every_build ), 'a link whose backup link would be removed and is not a managed link stays' );

ss_assert_same( 'live_target_outside', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', '/srv/builds/pkg' ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ) ), $rl_every_build ), 'a link live points outside the host tree is not followed' );
ss_assert_same( 'live_target_outside', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', ss_layout_text( 'other', 'latest' ) ) ), array( ss_layout_entry( 'pkg', 'dir' ) ), $rl_every_build ), 'a link live points at the builds of another entry replaces no folder' );
ss_assert_same( 'live_target_outside', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', ss_layout_text( 'pkg', 'latest', 'themes' ) ) ), array(), $rl_every_build ), 'a link live points at the tree of the other directory is not created' );
ss_assert_same( 'live_target_outside', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', ss_layout_text( 'pkg', 'latest' ) ) ), array(), $rl_every_build, 'themes' ), 'a plugins text is not a managed link in themes/' );

ss_assert_same( 'build_missing', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ) ), $rl_no_build ), 'a link is not re-pointed to a build the sandbox host does not hold' );
ss_assert_same( 'build_missing', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'dir' ) ), $rl_no_build ), 'a folder is not replaced by a link to a build the sandbox host does not hold' );
ss_assert_same( 'build_missing', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array(), $rl_no_build ), 'no link is created to a build the sandbox host does not hold' );
ss_assert_same( 'build_missing', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'dir', '', true ) ), $rl_no_build ), 'a checkout whose build is missing is reported for the build: removing its .git would change nothing' );

ss_assert_same( 'has_git', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'dir', '', true ) ), $rl_every_build ), 'a folder that holds a .git is a checkout and is refused, not replaced' );

ss_assert_same( 'not_a_directory', ss_layout_reason( array( ss_layout_entry( 'pkg.php', 'link', ss_layout_text( 'pkg.php', 'latest' ) ) ), array( ss_layout_entry( 'pkg.php', 'file' ) ), $rl_every_build ), 'a file where live has a link is left alone' );
ss_assert_same( 'not_a_directory', ss_layout_reason( array( ss_layout_entry( 'pkg.php', 'file' ) ), array( ss_layout_entry( 'pkg.php', 'link', ss_layout_text( 'pkg.php', 'latest' ) ) ), $rl_every_build ), 'a link where live has a file is left alone' );

ss_assert_same( 'backup_not_a_link', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg--symlink', 'dir' ) ), $rl_every_build ), 'a folder whose backup name is a real folder on the sandbox is left alone' );
ss_assert_same( 'backup_not_a_link', ss_layout_reason( array( ss_layout_entry( 'pkg', 'link', $rl_alpha ), ss_layout_entry( 'pkg--symlink', 'dir' ) ), array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg--symlink', 'link', $rl_latest ) ), $rl_every_build ), 'a backup link is not removed where live holds a real folder under that name: live\'s files would land there' );
ss_assert_same( 'backup_not_a_link', ss_layout_reason( array( ss_layout_entry( 'pkg', 'dir' ), ss_layout_entry( 'pkg--symlink', 'file' ) ), array( ss_layout_entry( 'pkg', 'link', $rl_latest ) ), $rl_every_build ), 'a link does not give way to live\'s folder while live holds a file under the backup name' );

ss_assert_same( 'name_unsafe', ss_layout_reason( array( ss_layout_entry( 'two words', 'link', ss_layout_text( 'two words', 'latest' ) ) ), array( ss_layout_entry( 'two words', 'dir' ) ), $rl_every_build ), 'an entry whose name a reset does not handle is left alone' );
ss_assert_same(
	array(
		'ops'  => array(),
		'left' => array(
			array(
				'name'   => 'bad?name?',
				'reason' => 'name_unsafe',
			),
		),
	),
	Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( "bad\nname\x07", 'link', '/x' ) ), array(), array(), $rl_every_build ),
	'a name live reports with control characters is reported without them'
);
$rl_markup = Reset_Layout::decide_dir( 'plugins', array( ss_layout_entry( '<img src=x onerror="a(1)">&\'', 'link', '/x' ) ), array(), array(), $rl_every_build );
ss_assert_same(
	array(
		'ops'  => array(),
		'left' => array(
			array(
				'name'   => '?img src=x onerror=?a(1)????',
				'reason' => 'name_unsafe',
			),
		),
	),
	$rl_markup,
	'a name live reports with the characters that open a tag, an entity or an attribute value is reported without them'
);

ss_assert_same(
	$rl_empty,
	Reset_Layout::decide_dir(
		'plugins',
		array( ss_layout_entry( Sync_Runner::PROTECTED_PLUGINS[0], 'link', ss_layout_text( Sync_Runner::PROTECTED_PLUGINS[0], 'latest' ) ) ),
		array( ss_layout_entry( Sync_Runner::PROTECTED_PLUGINS[0], 'dir' ) ),
		Sync_Runner::PROTECTED_PLUGINS,
		$rl_every_build
	),
	'a protected plugin gets no rule and is not reported'
);
ss_assert_same(
	$rl_empty,
	Reset_Layout::decide_dir( 'mu-plugins', array( ss_layout_entry( 'pkg', 'link', $rl_alpha ) ), array( ss_layout_entry( 'pkg', 'dir' ) ), array(), $rl_every_build ),
	'a directory other than plugins/ and themes/ gets no rule'
);

ss_test_section( 'Reset layout: a whole directory' );

// The sandbox tree built above, against a live site that differs per rule.
$rl_live_answer = json_decode(
	(string) json_encode(
		ss_layout_live_answer(
			array(
				array( '2024', ss_layout_text( '2024', 'latest' ) ),
				array( '2025', ss_layout_text( '2025', '1.0.0' ) ),
				array( 'branch-build', ss_layout_text( 'branch-build', 'latest' ) ),
				array( 'checkout', ss_layout_text( 'checkout', 'latest' ) ),
				array( 'newcomer', ss_layout_text( 'newcomer', 'latest' ) ),
				array( 'newspack-plugin', ss_layout_text( 'newspack-plugin', 'latest' ) ),
			),
			array( 'newspack-blocks' ),
			array( 'hello.php' )
		)
	),
	true
);
$rl_live        = Reset_Layout::read_live( $rl_live_answer );
$rl_on_disk     = function ( $text ) use ( $rl_plugins ) {
	return is_dir( $rl_plugins . '/' . $text );
};
$rl_decided     = Reset_Layout::decide_dir( 'plugins', $rl_live['plugins'], $rl_local, Sync_Runner::PROTECTED_PLUGINS, $rl_on_disk );
ss_assert_same(
	array(
		'ops'  => array(
			ss_layout_op( '2025', 'relink', array( 'link', ss_layout_text( '2025', 'latest' ) ), array( 'link', ss_layout_text( '2025', '1.0.0' ) ) ),
			ss_layout_op( 'branch-build', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'branch-build', 'latest' ) ) ),
			ss_layout_op( 'branch-build--symlink', 'remove_backup', array( 'link', ss_layout_text( 'branch-build', 'latest' ) ), $rl_none, 'branch-build' ),
			ss_layout_op( 'newspack-blocks', 'link_to_folder', array( 'link', ss_layout_text( 'newspack-blocks', 'latest' ) ), array( 'dir', '' ) ),
			ss_layout_op( 'newspack-plugin', 'relink', array( 'link', ss_layout_text( 'newspack-plugin', 'alpha' ) ), array( 'link', ss_layout_text( 'newspack-plugin', 'latest' ) ) ),
		),
		'left' => array(
			array(
				'name'   => '2024',
				'reason' => 'build_missing',
			),
			array(
				'name'   => 'checkout',
				'reason' => 'build_missing',
			),
			array(
				'name'   => 'newcomer',
				'reason' => 'build_missing',
			),
		),
	),
	$rl_decided,
	'every entry is decided by name against the builds on disk, in name order, a backup link right after its entry; a name like 2025 stays a string'
);

mkdir( $rl_host . '/plugins/checkout/1.0.0', 0755, true );
symlink( '1.0.0', $rl_host . '/plugins/checkout/latest' );
$rl_with_build = Reset_Layout::decide_dir( 'plugins', $rl_live['plugins'], $rl_local, Sync_Runner::PROTECTED_PLUGINS, $rl_on_disk );
ss_assert_same(
	array(
		array(
			'name'   => '2024',
			'reason' => 'build_missing',
		),
		array(
			'name'   => 'checkout',
			'reason' => 'has_git',
		),
		array(
			'name'   => 'newcomer',
			'reason' => 'build_missing',
		),
	),
	$rl_with_build['left'],
	'once the host holds the build, the checkout is refused for its .git'
);
ss_assert_same( $rl_decided['ops'], $rl_with_build['ops'], 'an entry left alone for another reason changes no operation' );

// A sandbox with no host tree at all: every build is missing.
$rl_bare_live  = array();
$rl_bare_local = array();
for ( $rl_i = 0; $rl_i < 40; $rl_i++ ) {
	$rl_bare_name    = sprintf( 'pkg-%02d', $rl_i );
	$rl_bare_live[]  = ss_layout_entry( $rl_bare_name, 'link', ss_layout_text( $rl_bare_name, 'latest' ) );
	$rl_bare_local[] = ss_layout_entry( $rl_bare_name, 'dir' );
}
$rl_bare = Reset_Layout::decide_dir( 'plugins', $rl_bare_live, $rl_bare_local, array(), $rl_no_build );
ss_assert_same( array(), $rl_bare['ops'], 'a sandbox whose host holds no build changes no entry' );
ss_assert_same( 40, count( $rl_bare['left'] ), 'and every entry live runs as a link is left alone' );
ss_assert_same( array( 'build_missing' ), array_values( array_unique( array_column( $rl_bare['left'], 'reason' ) ) ), 'all for the one reason' );

ss_test_section( 'Reset layout: the fingerprint of a directory\'s operations' );

$rl_ops = $rl_decided['ops'];
ss_assert( 1 === preg_match( '/^[0-9a-f]{64}\z/', Reset_Layout::fingerprint( $rl_ops ) ), 'the fingerprint is a SHA-256 in hexadecimal' );
ss_assert_same( Reset_Layout::fingerprint( $rl_ops ), Reset_Layout::fingerprint( array_reverse( $rl_ops ) ), 'the same operations in another order have the same fingerprint' );
$rl_changed                  = $rl_ops;
$rl_changed[0]['to']['text'] = ss_layout_text( '2025', 'latest' );
ss_assert( Reset_Layout::fingerprint( $rl_ops ) !== Reset_Layout::fingerprint( $rl_changed ), 'one link text that differs changes the fingerprint' );
$rl_changed                   = $rl_ops;
$rl_changed[0]['was']['text'] = ss_layout_text( '2025', 'alpha' );
ss_assert( Reset_Layout::fingerprint( $rl_ops ) !== Reset_Layout::fingerprint( $rl_changed ), 'so does the text an entry had before' );
$rl_changed            = $rl_ops;
$rl_changed[1]['rule'] = 'create_link';
ss_assert( Reset_Layout::fingerprint( $rl_ops ) !== Reset_Layout::fingerprint( $rl_changed ), 'so does another rule for the same entry' );
ss_assert( Reset_Layout::fingerprint( $rl_ops ) !== Reset_Layout::fingerprint( array_slice( $rl_ops, 1 ) ), 'so does an operation fewer' );
ss_assert( Reset_Layout::fingerprint( array() ) !== Reset_Layout::fingerprint( $rl_ops ), 'no operation at all has a fingerprint of its own' );
ss_assert_same( hash( 'sha256', '' ), Reset_Layout::fingerprint( array() ), 'which is the SHA-256 of no text at all' );

ss_test_section( 'Reset layout: editing the plan of an ordinary sync' );

$rl_plan = array(
	'candidates'  => array( 'akismet', 'dev-tool', 'folder-here', 'with-backup' ),
	'record'      => array( 'akismet' ),
	'selection'   => null,
	'protected'   => array( 'stop-emails' ),
	'live_links'  => array( 'folder-here', 'newcomer', 're-pointed', 'with-backup' ),
	'local_links' => array( 'dev-link', 're-pointed', 'to-folder', 'with-backup--symlink' ),
	'planned'     => array( 'akismet', 'dev-tool', 'folder-here', 'stop-emails', 'with-backup' ),
	'set_aside'   => array( 'dev-tool', 'folder-here', 'with-backup' ),
	'settled'     => array( 'stop-emails' ),
	'staged_tops' => array( 'akismet', 'dev-link', 're-pointed', 'to-folder', 'with-backup--symlink' ),
);
ss_assert_same( $rl_plan, Reset_Layout::edit_plan( $rl_plan, array() ), 'a plan with no operations is returned as it came' );

$rl_link = array( 'link', 'text' );
$rl_dir  = array( 'dir', '' );

$rl_edited = Reset_Layout::edit_plan( $rl_plan, array( ss_layout_op( 're-pointed', 'relink', $rl_link, $rl_link ) ) );
ss_assert_same( array( 'akismet', 'dev-link', 'to-folder', 'with-backup--symlink' ), $rl_edited['staged_tops'], 'a re-pointed link is not staged: it is neither cloned nor protected as a link the sync must not cross' );
ss_assert_same( array_diff_key( $rl_plan, array( 'staged_tops' => true ) ), array_diff_key( $rl_edited, array( 'staged_tops' => true ) ), 'and nothing else in the plan changes for it' );

$rl_edited = Reset_Layout::edit_plan( $rl_plan, array( ss_layout_op( 'newcomer', 'create_link', $rl_none, $rl_link ) ) );
ss_assert_same( $rl_plan, $rl_edited, 'a link to create changes nothing in the plan: the sandbox holds no entry of that name' );

$rl_edited = Reset_Layout::edit_plan(
	$rl_plan,
	array(
		ss_layout_op( 'folder-here', 'folder_to_link', $rl_dir, $rl_link ),
		ss_layout_op( 'with-backup', 'folder_to_link', $rl_dir, $rl_link ),
		ss_layout_op( 'with-backup--symlink', 'remove_backup', $rl_link, $rl_none, 'with-backup' ),
	)
);
ss_assert_same( array( 'akismet', 'dev-tool' ), $rl_edited['candidates'], 'a folder that becomes a link is no longer a candidate to keep' );
ss_assert_same( array( 'dev-tool' ), $rl_edited['set_aside'], 'nor set aside' );
ss_assert_same( $rl_plan['planned'], $rl_edited['planned'], 'it stays among the entries that existed when the plan was made' );
ss_assert_same( array( 'akismet', 'dev-link', 're-pointed', 'to-folder' ), $rl_edited['staged_tops'], 'the backup link that goes with it is not staged' );
ss_assert_same( $rl_plan['local_links'], $rl_edited['local_links'], 'the sandbox link names are unchanged by it' );

$rl_edited = Reset_Layout::edit_plan( $rl_plan, array( ss_layout_op( 'to-folder', 'link_to_folder', $rl_link, $rl_dir ) ) );
ss_assert_same( array( 'dev-link', 're-pointed', 'with-backup--symlink' ), $rl_edited['local_links'], 'a link that gives way to live\'s folder is no longer a sandbox link, so the folder is recorded as synced' );
ss_assert_same( array( 'akismet', 'dev-link', 're-pointed', 'with-backup--symlink' ), $rl_edited['staged_tops'], 'and is not staged, so live\'s files under that name are in scope' );
ss_assert_same( $rl_plan['candidates'], $rl_edited['candidates'], 'the candidates to keep are unchanged by it' );
ss_assert_same( $rl_plan['set_aside'], $rl_edited['set_aside'], 'so are the entries set aside' );
ss_assert_same( $rl_plan['live_links'], $rl_edited['live_links'], 'live\'s link names are never edited' );

// The plan an ordinary sync makes of the tree above, edited with its decisions.
ss_test_reset_options();
update_option( Sync_Runner::OPT_SYNCED_PLUGINS, array( '2024', 'hello.php' ) );
$rl_real_plan = Sync_Runner::set_aside_plan( 'plugins', $rl_plugins, array( '2024', '2025', 'branch-build', 'checkout', 'newcomer', 'newspack-plugin' ), null );
ss_assert_same( array( '2025', 'branch-build--symlink', 'hello.php', 'newspack-blocks', 'newspack-plugin' ), $rl_real_plan['staged_tops'], 'an ordinary sync stages the links to protect them, and sets aside the folders live runs as links' );
ss_assert_same( array( '2024', 'branch-build', 'checkout' ), $rl_real_plan['set_aside'], 'the folders live runs as links are set aside to be kept' );
$rl_real_edit = Reset_Layout::edit_plan( $rl_real_plan, $rl_decided['ops'] );
ss_assert_same( array( 'hello.php' ), $rl_real_edit['staged_tops'], 'under a reset no entry with an operation is staged' );
ss_assert_same( array( '2024', 'checkout' ), $rl_real_edit['set_aside'], 'the folder that becomes a link is not kept; the ones left alone still are' );
ss_assert_same( array( '2024', 'checkout', 'hello.php' ), $rl_real_edit['candidates'], 'and it is no candidate to keep' );
ss_assert_same( array( '2025', 'branch-build--symlink', 'newspack-plugin' ), $rl_real_edit['local_links'], 'the link that gives way to live\'s folder leaves the sandbox link names' );
ss_assert_same( $rl_real_plan['planned'], $rl_real_edit['planned'], 'the entries that existed at the plan are the same' );
ss_assert( '2024' === $rl_real_edit['set_aside'][0] && '2024' === $rl_real_edit['candidates'][0], 'a name like 2024 is still a string in the lists the edit wrote again' );
ss_test_reset_options();

ss_test_section( 'Reset layout: settling the operations against what live delivers' );

$rl_settle_ops = array(
	ss_layout_op( 'created', 'create_link', $rl_none, $rl_link ),
	ss_layout_op( 'folder-here', 'folder_to_link', $rl_dir, $rl_link ),
	ss_layout_op( 'folder-here--symlink', 'remove_backup', $rl_link, $rl_none, 'folder-here' ),
	ss_layout_op( 're-pointed', 'relink', $rl_link, $rl_link ),
	ss_layout_op( 'to-folder', 'link_to_folder', $rl_link, $rl_dir ),
	ss_layout_op( 'to-folder--symlink', 'remove_backup', $rl_link, $rl_none, 'to-folder' ),
);
ss_assert_same(
	array(
		'ops'   => $rl_settle_ops,
		'left'  => array(),
		'error' => null,
	),
	Reset_Layout::settle( $rl_settle_ops, array( 'akismet', 'index.php', 'to-folder' ) ),
	'operations stand when live delivers files for each folder it reported and none for a link'
);
ss_assert_same(
	array(
		'ops'   => array_slice( $rl_settle_ops, 0, 4 ),
		'left'  => array(
			array(
				'name'   => 'to-folder',
				'reason' => 'live_delivers_nothing',
			),
		),
		'error' => null,
	),
	Reset_Layout::settle( $rl_settle_ops, array( 'akismet', 'index.php' ) ),
	'a link stays, with its backup link, when live reports a folder but delivers no file for it'
);
foreach ( array( 'created', 'folder-here', 'folder-here--symlink', 're-pointed', 'to-folder--symlink' ) as $rl_delivered ) {
	$rl_settled = Reset_Layout::settle( $rl_settle_ops, array( 'akismet', $rl_delivered, 'to-folder' ) );
	ss_assert_same( $rl_delivered, $rl_settled['error'], "files live delivers under {$rl_delivered}, which it reported as a link or would be freed, stop the reset" );
}
ss_assert_same(
	'to-folder--symlink',
	Reset_Layout::settle( $rl_settle_ops, array( 'to-folder--symlink' ) )['error'],
	'files under a backup name stop the reset even when live delivers nothing for the entry beside it'
);
ss_assert_same(
	array(
		'ops'   => array(),
		'left'  => array(),
		'error' => null,
	),
	Reset_Layout::settle( array(), array( 'akismet' ) ),
	'no operations settle to none'
);
$rl_numeric = array( ss_layout_op( '2024', 'link_to_folder', $rl_link, $rl_dir ) );
ss_assert_same( $rl_numeric, Reset_Layout::settle( $rl_numeric, Files::top_level_names( array( array( 'p' => '2024/2024.php' ) ) ) )['ops'], 'a name like 2024 is matched as a string against live\'s manifest' );

ss_test_section( 'Reset layout: the summary of a reset' );

$rl_counts = Reset_Layout::counts( $rl_decided['ops'], $rl_decided['left'] );
ss_assert_same(
	array(
		'relinked'         => 2,
		'folders_to_links' => 1,
		'links_to_folders' => 1,
		'links_created'    => 0,
		'left'             => 3,
	),
	$rl_counts,
	'operations are counted per rule, a removed backup link with its entry, and left-alone entries apart'
);
ss_assert_same( 'Reset: 2 re-pointed, 1 folder to link, 1 link to folder, 3 left alone', Reset_Layout::describe( $rl_counts ), 'a count of zero is left out of the summary' );
ss_assert_same(
	'Reset: 12 re-pointed, 2 folders to links, 1 link to folder, 1 link created, 3 left alone',
	Reset_Layout::describe(
		array(
			'relinked'         => 12,
			'folders_to_links' => 2,
			'links_to_folders' => 1,
			'links_created'    => 1,
			'left'             => 3,
		)
	),
	'the summary names each count in a fixed order'
);
ss_assert_same(
	'Reset: 1 re-pointed, 1 folder to link, 2 links to folders, 2 links created, 1 left alone',
	Reset_Layout::describe(
		array(
			'relinked'         => 1,
			'folders_to_links' => 1,
			'links_to_folders' => 2,
			'links_created'    => 2,
			'left'             => 1,
		)
	),
	'each count is worded for one or for several'
);
// The counts are of links and of folders that change into links or back. A
// reset that has none of those to do still replaces what differs from live, so
// the sentence speaks of the links alone.
ss_assert_same( 'Reset: no plugin or theme link to change', Reset_Layout::describe( Reset_Layout::counts( array(), array() ) ), 'a reset with no link to change says that, and not that nothing changes in plugins or themes' );
ss_assert_same( 'Reset: no plugin or theme link to change', Reset_Layout::describe( array() ), 'counts that are missing read as zero' );
// A reset that failed or was cancelled and whose layout is back changed none
// of the entries it counts: its counts are worded as what it had planned.
ss_assert_same( 'Reset planned: 2 re-pointed, 1 folder to link, 1 link to folder, 3 left alone', Reset_Layout::describe( $rl_counts, true ), 'the counts of a reset that was taken back say what it had planned' );
ss_assert_same( 'Reset: 2 re-pointed, 1 folder to link, 1 link to folder, 3 left alone', Reset_Layout::describe( $rl_counts, false ), 'and read as before for any other reset' );
ss_assert_same( 'Reset: no plugin or theme link to change', Reset_Layout::describe( array(), true ), 'a reset with no link to change says the same either way' );

$rl_sentences = Reset_Layout::left_sentences( $rl_bare['left'] );
ss_assert_same( 1, count( $rl_sentences ), 'forty entries left alone for one reason give one sentence, not forty' );
ss_assert( false !== strpos( $rl_sentences[0], 'pkg-00, pkg-01, pkg-02, pkg-03, pkg-04, pkg-05, pkg-06, pkg-07, pkg-08, pkg-09 and 30 more' ), 'the sentence names the first ten and counts the rest' );
ss_assert( false === strpos( $rl_sentences[0], 'pkg-10' ), 'the eleventh name is not listed' );

$rl_sentences = Reset_Layout::left_sentences( $rl_with_build['left'] );
ss_assert_same( 2, count( $rl_sentences ), 'entries left alone for two reasons give two sentences' );
ss_assert( false !== strpos( $rl_sentences[0], '2024, newcomer.' ) && false === strpos( $rl_sentences[0], 'more' ), 'a short list is named in full' );
ss_assert( false !== strpos( $rl_sentences[1], 'checkout' ) && false !== strpos( $rl_sentences[1], '.git' ), 'the sentence about a checkout says what lets a reset replace it' );

$rl_all_reasons = array();
foreach ( array( 'live_delivers_nothing', 'name_unsafe', 'backup_not_a_link', 'not_a_directory', 'has_git', 'build_missing', 'live_target_outside', 'sandbox_link_outside' ) as $rl_reason ) {
	$rl_all_reasons[] = array(
		'name'   => 'pkg',
		'reason' => $rl_reason,
	);
}
$rl_sentences = Reset_Layout::left_sentences( $rl_all_reasons );
ss_assert_same( 8, count( array_unique( $rl_sentences ) ), 'each reason has a sentence of its own' );
ss_assert_same( $rl_sentences, Reset_Layout::left_sentences( array_reverse( $rl_all_reasons ) ), 'the sentences come in a fixed order, whatever order the entries came in' );
ss_assert_same(
	Reset_Layout::left_sentences(
		array(
			array(
				'name'   => 'pkg',
				'reason' => 'sandbox_link_outside',
			),
		)
	),
	array_slice( $rl_sentences, 0, 1 ),
	'a sandbox link that is no managed link comes first'
);
foreach ( $rl_sentences as $rl_sentence ) {
	ss_assert( 1 === preg_match( '/^Left alone, because [^\n]+ pkg\.( [A-Z][^\n]+\.)?\z/', $rl_sentence ), 'a sentence says the entries were left alone, why, and which: ' . $rl_sentence );
}
ss_assert_same( array(), Reset_Layout::left_sentences( array() ), 'nothing left alone gives no sentence' );
$rl_sentences = Reset_Layout::left_sentences(
	array(
		array(
			'name'   => "odd\nname",
			'reason' => 'from_a_later_release',
		),
	)
);
ss_assert( 1 === count( $rl_sentences ) && false !== strpos( $rl_sentences[0], 'odd?name' ) && false === strpos( $rl_sentences[0], "\n" ), 'an unknown reason still names its entries, without control characters' );
$rl_sentences = Reset_Layout::left_sentences(
	array(
		array(
			'name'   => '<b>&amp;</b>',
			'reason' => 'build_missing',
		),
	)
);
ss_assert( 1 === count( $rl_sentences ) && false !== strpos( $rl_sentences[0], '?b??amp;?/b?' ) && 0 === preg_match( '/[<>&"]/', $rl_sentences[0] ), 'a sentence names an entry from any record without the characters that open a tag or an entity' );

ss_test_rmrf( $rl_root );
ss_assert( ! file_exists( $rl_root ), 'the reset layout fixture is removed' );

// -- Parked entries, and the renames that apply and undo a reset -------------------

/**
 * A sandbox whose plugins/ holds an entry for every rule, beside the host
 * tree its managed links point into. Every package has two builds there.
 *
 * @param string $root Directory to build; removed first when it exists.
 * @return void
 */
function ss_layout_fs_seed( $root ) {
	ss_test_rmrf( $root );
	clearstatcache( true );
	$plugins = $root . '/htdocs/wp-content/plugins';
	mkdir( $plugins, 0755, true );
	mkdir( $root . '/elsewhere', 0755, true );
	file_put_contents( $root . '/elsewhere/dev.php', 'a development checkout' );
	foreach ( array( '2024', 'folder-here', 'newcomer', 're-pointed', 'to-folder', 'with-backup' ) as $slug ) {
		$builds = $root . '/wordpress/plugins/' . $slug;
		mkdir( $builds . '/1.0.0', 0755, true );
		mkdir( $builds . '/2.0.0-alpha.1', 0755, true );
		file_put_contents( $builds . '/1.0.0/' . $slug . '.php', 'the latest build' );
		file_put_contents( $builds . '/2.0.0-alpha.1/' . $slug . '.php', 'the alpha build' );
		symlink( '1.0.0', $builds . '/latest' );
		symlink( '2.0.0-alpha.1', $builds . '/alpha' );
	}
	symlink( ss_layout_text( '2024', 'alpha' ), $plugins . '/2024' );
	symlink( ss_layout_text( 're-pointed', 'latest' ), $plugins . '/re-pointed' );
	symlink( ss_layout_text( 'to-folder', 'latest' ), $plugins . '/to-folder' );
	symlink( ss_layout_text( 'with-backup', 'alpha' ), $plugins . '/with-backup--symlink' );
	symlink( $root . '/elsewhere', $plugins . '/dev-link' );
	foreach ( array( 'akismet', 'folder-here', 'with-backup' ) as $slug ) {
		mkdir( $plugins . '/' . $slug, 0755 );
		file_put_contents( $plugins . '/' . $slug . '/' . $slug . '.php', 'a sandbox folder' );
	}
}

/**
 * What one path holds: a link with its text, a folder, a file, or nothing.
 *
 * @param string $path Path to read.
 * @return string 'link <text>', 'dir', 'file' or 'none'.
 */
function ss_layout_fs_at( $path ) {
	clearstatcache( true );
	if ( is_link( $path ) ) {
		return 'link ' . readlink( $path );
	}
	if ( is_dir( $path ) ) {
		return 'dir';
	}
	return file_exists( $path ) ? 'file' : 'none';
}

/**
 * The top-level entries of a directory: each link with its text, and each
 * folder with its inode, so that a folder moved away and back reads the same
 * and a copy of it does not.
 *
 * @param string $dir Directory to list.
 * @return array<int|string, string>|null Entry name => what it is; null when there is no such directory.
 */
function ss_layout_fs_listing( $dir ) {
	clearstatcache( true );
	if ( is_link( $dir ) || ! is_dir( $dir ) ) {
		return null;
	}
	$listing = array();
	foreach ( scandir( $dir ) as $name ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		$path = $dir . '/' . $name;
		if ( is_link( $path ) ) {
			$listing[ $name ] = 'link ' . readlink( $path );
		} elseif ( is_dir( $path ) ) {
			$listing[ $name ] = 'dir ' . fileinode( $path );
		} else {
			$listing[ $name ] = 'file';
		}
	}
	return $listing;
}

/**
 * The directory of a journal and its two side directories, as listed above.
 *
 * @param array $journal Journal.
 * @return array<string, array<int|string, string>|null>
 */
function ss_layout_fs_snapshot( array $journal ) {
	return array(
		'target' => ss_layout_fs_listing( $journal['target'] ),
		'new'    => ss_layout_fs_listing( $journal['new'] ),
		'old'    => ss_layout_fs_listing( $journal['old'] ),
	);
}

/**
 * The state of every operation of a journal, in its order.
 *
 * @param array $journal Journal.
 * @return string[]
 */
function ss_layout_fs_states( array $journal ) {
	$states = array();
	foreach ( $journal['ops'] as $op ) {
		$states[] = Reset_Layout::op_state( $journal, $op );
	}
	return $states;
}

ss_test_section( 'Reset layout: where a reset parks entries' );

$rf_root    = sys_get_temp_dir() . '/ss-reset-fs-' . bin2hex( random_bytes( 4 ) );
$rf_content = $rf_root . '/htdocs/wp-content';
$rf_plugins = $rf_content . '/plugins';
$rf_host    = $rf_root . '/wordpress/plugins';
$rf_sides   = Reset_Layout::side_paths( $rf_content, 'job-AB_12', 'plugins' );
$rf_new     = $rf_content . '/.sandbox-sync-links-jobAB12-plugins-new';
$rf_old     = $rf_content . '/.sandbox-sync-links-jobAB12-plugins-old';
ss_assert_same(
	array(
		'new' => $rf_new,
		'old' => $rf_old,
	),
	$rf_sides,
	'a reset parks entries in two directories named after the job and the directory, the job id reduced to letters and digits'
);
ss_assert( dirname( $rf_sides['new'] ) === dirname( $rf_plugins ) && dirname( $rf_sides['old'] ) === dirname( $rf_plugins ), 'both sit beside the directory, at the depth of its entries' );
ss_assert_same(
	array(
		'new' => $rf_content . '/.sandbox-sync-links-jobAB12-themes-new',
		'old' => $rf_content . '/.sandbox-sync-links-jobAB12-themes-old',
	),
	Reset_Layout::side_paths( $rf_content, 'jobAB12', 'themes' ),
	'themes/ has side directories of its own'
);

ss_layout_fs_seed( $rf_root );
$rf_seeded       = ss_layout_fs_listing( $rf_plugins );
$rf_build_exists = function ( $text ) use ( $rf_plugins ) {
	clearstatcache( true );
	return is_dir( $rf_plugins . '/' . $text );
};
$rf_live         = array(
	ss_layout_entry( '2024', 'link', ss_layout_text( '2024', 'latest' ) ),
	ss_layout_entry( 'akismet', 'dir' ),
	ss_layout_entry( 'folder-here', 'link', ss_layout_text( 'folder-here', 'alpha' ) ),
	ss_layout_entry( 'newcomer', 'link', ss_layout_text( 'newcomer', 'alpha' ) ),
	ss_layout_entry( 're-pointed', 'link', ss_layout_text( 're-pointed', 'alpha' ) ),
	ss_layout_entry( 'to-folder', 'dir' ),
	ss_layout_entry( 'with-backup', 'link', ss_layout_text( 'with-backup', 'latest' ) ),
);
$rf_ops          = array(
	ss_layout_op( '2024', 'relink', array( 'link', ss_layout_text( '2024', 'alpha' ) ), array( 'link', ss_layout_text( '2024', 'latest' ) ) ),
	ss_layout_op( 'folder-here', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'folder-here', 'alpha' ) ) ),
	ss_layout_op( 'newcomer', 'create_link', array( 'none', '' ), array( 'link', ss_layout_text( 'newcomer', 'alpha' ) ) ),
	ss_layout_op( 're-pointed', 'relink', array( 'link', ss_layout_text( 're-pointed', 'latest' ) ), array( 'link', ss_layout_text( 're-pointed', 'alpha' ) ) ),
	ss_layout_op( 'to-folder', 'link_to_folder', array( 'link', ss_layout_text( 'to-folder', 'latest' ) ), array( 'dir', '' ) ),
	ss_layout_op( 'with-backup', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'with-backup', 'latest' ) ) ),
	ss_layout_op( 'with-backup--symlink', 'remove_backup', array( 'link', ss_layout_text( 'with-backup', 'alpha' ) ), array( 'none', '' ), 'with-backup' ),
);
$rf_names        = array( '2024', 'folder-here', 'newcomer', 're-pointed', 'to-folder', 'with-backup', 'with-backup--symlink' );
ss_assert_same(
	array(
		'ops'  => $rf_ops,
		'left' => array(),
	),
	Reset_Layout::decide_dir( 'plugins', $rf_live, Reset_Layout::local_entries( $rf_plugins ), array(), $rf_build_exists ),
	'the fixture sandbox differs from live by an entry for every rule, and by nothing a reset leaves alone'
);

$rf_left = array();
for ( $rf_i = 0; $rf_i < 60; $rf_i++ ) {
	$rf_left[] = array(
		'name'   => 'left-' . $rf_i,
		'reason' => 'build_missing',
	);
}
$rf_journal = Reset_Layout::new_journal( $rf_plugins, $rf_sides, $rf_ops, $rf_left );
ss_assert_same(
	array(
		'state'   => 'planned',
		'release' => SANDBOX_SYNC_VERSION,
		'target'  => $rf_plugins,
		'new'     => $rf_new,
		'old'     => $rf_old,
		'ops'     => $rf_ops,
		'left'    => array_slice( $rf_left, 0, 50 ),
	),
	$rf_journal,
	'the journal of a directory starts as planned and holds the release that wrote it, the three paths, the operations, and at most 50 left-alone entries'
);
ss_assert( ! file_exists( $rf_new ) && ! file_exists( $rf_old ), 'writing the journal creates nothing on disk' );
ss_assert_same( array_fill( 0, 7, 'was' ), ss_layout_fs_states( $rf_journal ), 'before anything is parked, every entry reads as the reset found it' );

ss_test_section( 'Reset layout: parking the links of a reset' );

ss_assert_same( true, Reset_Layout::stage_links( $rf_journal ), 'the links of a reset are parked' );
$rf_staged = ss_layout_fs_snapshot( $rf_journal );
ss_assert_same( $rf_seeded, $rf_staged['target'], 'parking moves nothing in the directory itself' );
ss_assert_same(
	array(
		'2024'        => 'link ' . ss_layout_text( '2024', 'latest' ),
		'folder-here' => 'link ' . ss_layout_text( 'folder-here', 'alpha' ),
		'newcomer'    => 'link ' . ss_layout_text( 'newcomer', 'alpha' ),
		're-pointed'  => 'link ' . ss_layout_text( 're-pointed', 'alpha' ),
		'with-backup' => 'link ' . ss_layout_text( 'with-backup', 'latest' ),
	),
	$rf_staged['new'],
	'every link a reset will put in place is made ahead, under the entry name, with the text the sandbox writes'
);
ss_assert_same(
	array(
		'2024'       => 'link ' . ss_layout_text( '2024', 'alpha' ),
		're-pointed' => 'link ' . ss_layout_text( 're-pointed', 'latest' ),
	),
	$rf_staged['old'],
	'a link to re-point has a spare of its present text, so that putting it back is a rename too'
);
ss_assert(
	is_dir( $rf_new . '/re-pointed' ) && realpath( $rf_host . '/re-pointed/2.0.0-alpha.1' ) === realpath( $rf_new . '/re-pointed' ),
	'a parked link resolves to the build it names: the side directory is as deep as the directory itself'
);
ss_assert( realpath( $rf_plugins . '/re-pointed' ) === realpath( $rf_old . '/re-pointed' ), 'the spare resolves to the build the entry runs now' );
ss_assert_same( array_fill( 0, 7, 'was' ), ss_layout_fs_states( $rf_journal ), 'with the links parked, no operation is applied yet' );
ss_assert_same( true, Reset_Layout::check( $rf_journal, $rf_build_exists ), 'a directory nobody touched since the plan passes the check before the renames' );
$rf_by_reference = array();
foreach ( array( 'stage_links', 'op_state', 'check', 'apply', 'undo', 'discard_sides' ) as $rf_method ) {
	$rf_reflected = new ReflectionMethod( Reset_Layout::class, $rf_method );
	foreach ( $rf_reflected->getParameters() as $rf_parameter ) {
		if ( $rf_parameter->isPassedByReference() ) {
			$rf_by_reference[] = $rf_method . '( $' . $rf_parameter->getName() . ' )';
		}
	}
}
ss_assert_same( array(), $rf_by_reference, 'parking, checking, applying and undoing take the journal by value: its state is the runner\'s alone to change' );

// A plan that runs again starts the side directories over.
unlink( $rf_new . '/newcomer' );
symlink( ss_layout_text( 'newcomer', 'latest' ), $rf_old . '/stray' );
ss_assert_same( true, Reset_Layout::stage_links( $rf_journal ), 'parking again goes through' );
ss_assert_same( $rf_staged, ss_layout_fs_snapshot( $rf_journal ), 'and leaves exactly the parked links of the journal, whatever links the side directories held' );

$rf_bad                      = $rf_journal;
$rf_bad['ops'][2]['to']['text'] = $rf_root . '/elsewhere';
ss_layout_fs_seed( $rf_root );
$rf_seeded = ss_layout_fs_listing( $rf_plugins );
ss_assert( is_wp_error( Reset_Layout::stage_links( $rf_bad ) ), 'a journal that asks for a link out of the host tree is refused' );
ss_assert( ! file_exists( $rf_new ) && ! file_exists( $rf_old ), 'and nothing is parked for it' );
$rf_bad                      = $rf_journal;
$rf_bad['ops'][2]['to']['text'] = ss_layout_text( 're-pointed', 'alpha' );
ss_assert( is_wp_error( Reset_Layout::stage_links( $rf_bad ) ), 'so is a journal that asks for a link to the builds of another entry' );
ss_assert_same( 'unknown', Reset_Layout::op_state( $rf_bad, $rf_bad['ops'][2] ), 'such an operation has no state a reset acts on' );
$rf_bad        = $rf_journal;
$rf_bad['old'] = $rf_root . '/elsewhere';
ss_assert( is_wp_error( Reset_Layout::stage_links( $rf_bad ) ), 'a journal whose side directory is not the one beside its directory is refused' );
ss_assert( is_wp_error( Reset_Layout::apply( $rf_bad ) ), 'no rename is made for it' );
ss_assert_same( false, Reset_Layout::discard_sides( $rf_bad ), 'and nothing is deleted for it' );
ss_assert_same( 'a development checkout', @file_get_contents( $rf_root . '/elsewhere/dev.php' ), 'the directory it named is untouched' );
ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), 'no refused journal changed the directory' );

ss_test_section( 'Reset layout: a journal, a side directory or a directory a reset does not act on' );

$rf_invalid = array(
	'a removed backup link that is not the one of its own entry' => array( 6, ss_layout_op( 'with-backup--symlink', 'remove_backup', array( 'link', ss_layout_text( 'folder-here', 'alpha' ) ), array( 'none', '' ), 'folder-here' ) ),
	'an operation that changes another path than its entry'      => array( 3, ss_layout_op( 'dev-link', 'relink', array( 'link', ss_layout_text( 're-pointed', 'latest' ) ), array( 'link', ss_layout_text( 're-pointed', 'alpha' ) ), 're-pointed' ) ),
	'a link re-pointed to the text it already has'               => array( 3, ss_layout_op( 're-pointed', 'relink', array( 'link', ss_layout_text( 're-pointed', 'latest' ) ), array( 'link', ss_layout_text( 're-pointed', 'latest' ) ) ) ),
	// Each of the two is a usable operation: the journal that holds both is not.
	'a journal with two operations for one name'                 => array( 7, $rf_ops[3] ),
);
foreach ( $rf_invalid as $rf_case => $rf_replace ) {
	$rf_bad                          = $rf_journal;
	$rf_bad['ops'][ $rf_replace[0] ] = $rf_replace[1];
	ss_assert_same( 'reset_journal_invalid', ss_layout_code( Reset_Layout::stage_links( $rf_bad ) ), "{$rf_case} is refused as a record that cannot be used" );
	ss_assert( ! file_exists( $rf_new ) && ! file_exists( $rf_old ), "nothing is parked: {$rf_case}" );
	ss_assert_same( 'reset_journal_invalid', ss_layout_code( Reset_Layout::check( $rf_bad, $rf_build_exists ) ), "the check before the renames refuses it too: {$rf_case}" );
	ss_assert_same( 'reset_journal_invalid', ss_layout_code( Reset_Layout::apply( $rf_bad ) ), "and so does applying: {$rf_case}" );
	if ( 7 !== $rf_replace[0] ) {
		ss_assert_same( 'unknown', Reset_Layout::op_state( $rf_bad, $rf_replace[1] ), "the operation has no state a reset acts on: {$rf_case}" );
	}
}
ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), 'none of those journals changed the directory' );

// A link sits where a side directory goes, and points at a directory with a file in it.
symlink( $rf_root . '/elsewhere', $rf_new );
ss_assert_same( 'reset_stage_refused', ss_layout_code( Reset_Layout::stage_links( $rf_journal ) ), 'parking is refused when a link sits where a side directory goes' );
ss_assert_same( 'a development checkout', @file_get_contents( $rf_root . '/elsewhere/dev.php' ), 'nothing is deleted through that link' );
ss_assert_same( array( 'dev.php' => 'file' ), ss_layout_fs_listing( $rf_root . '/elsewhere' ), 'and no link is parked through it' );
ss_assert( 'link ' . $rf_root . '/elsewhere' === ss_layout_fs_at( $rf_new ) && ! file_exists( $rf_old ), 'the link is left as it is, and the other side directory is not created' );
unlink( $rf_new );
file_put_contents( $rf_old, 'not a directory' );
ss_assert_same( 'reset_stage_refused', ss_layout_code( Reset_Layout::stage_links( $rf_journal ) ), 'a file where a side directory goes refuses the parking too' );
ss_assert( 'not a directory' === @file_get_contents( $rf_old ) && ! file_exists( $rf_new ), 'the file is left as it is, and the other side directory is not created' );
unlink( $rf_old );

// The directory itself was replaced by a link once the links were parked. It
// was moved to the same depth, so every build still resolves through that link.
Reset_Layout::stage_links( $rf_journal );
$rf_staged = ss_layout_fs_snapshot( $rf_journal );
$rf_moved  = $rf_root . '/htdocs/moved/plugins';
mkdir( dirname( $rf_moved ) );
rename( $rf_plugins, $rf_moved );
symlink( $rf_moved, $rf_plugins );
ss_assert( call_user_func( $rf_build_exists, ss_layout_text( '2024', 'latest' ) ), 'a directory that became a link to one as deep still reaches every build' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Reset_Layout::check( $rf_journal, $rf_build_exists ) ), 'a directory that became a link fails the check before the renames' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Reset_Layout::apply( $rf_journal ) ), 'nothing is applied through it' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Reset_Layout::stage_links( $rf_journal ) ), 'and nothing is parked for it again' );
unlink( $rf_plugins );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Reset_Layout::check( $rf_journal, $rf_build_exists ) ), 'a directory that is gone fails the check as well' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Reset_Layout::apply( $rf_journal ) ), 'and nothing is applied for it' );
rename( $rf_moved, $rf_plugins );
ss_assert_same( $rf_staged, ss_layout_fs_snapshot( $rf_journal ), 'the entries and the parked links are where they were, once the directory is back' );
Reset_Layout::discard_sides( $rf_journal );
rename( $rf_plugins, $rf_moved );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Reset_Layout::stage_links( $rf_journal ) ), 'no link is parked for a directory that is gone' );
ss_assert( ! file_exists( $rf_new ) && ! file_exists( $rf_old ), 'and no side directory is created for it' );
rename( $rf_moved, $rf_plugins );

ss_test_section( 'Reset layout: each rule applied, replayed and undone' );

foreach ( $rf_ops as $rf_op ) {
	$rf_what = $rf_op['rule'] . ' of ' . $rf_op['name'];
	$rf_here = $rf_plugins . '/' . $rf_op['name'];
	$rf_goal = 'link' === $rf_op['to']['kind'] ? 'link ' . $rf_op['to']['text'] : 'none';
	ss_layout_fs_seed( $rf_root );
	$rf_seeded = ss_layout_fs_listing( $rf_plugins );
	$rf_one    = Reset_Layout::new_journal( $rf_plugins, $rf_sides, array( $rf_op ), array() );

	ss_assert_same( true, Reset_Layout::stage_links( $rf_one ), "{$rf_what}: what the rule needs is parked" );
	$rf_parked = ss_layout_fs_snapshot( $rf_one );
	ss_assert_same( $rf_seeded, $rf_parked['target'], "{$rf_what}: parking moves nothing in the directory" );
	if ( 'link' === $rf_op['to']['kind'] ) {
		ss_assert( is_dir( $rf_new . '/' . $rf_op['name'] ) && realpath( $rf_plugins . '/' . $rf_op['to']['text'] ) === realpath( $rf_new . '/' . $rf_op['name'] ), "{$rf_what}: the parked link resolves to the build live uses" );
	} else {
		ss_assert_same( array(), $rf_parked['new'], "{$rf_what}: no link is parked for a rule that only moves one away" );
	}
	ss_assert_same( 'was', Reset_Layout::op_state( $rf_one, $rf_op ), "{$rf_what}: the entry reads as the reset found it" );
	ss_assert_same( true, Reset_Layout::check( $rf_one, $rf_build_exists ), "{$rf_what}: the check before the renames passes" );

	ss_assert_same(
		array(
			'restored'   => 0,
			'incomplete' => array(),
		),
		Reset_Layout::undo( $rf_one ),
		"{$rf_what}: undoing what was never applied restores nothing"
	);
	ss_assert_same( $rf_parked, ss_layout_fs_snapshot( $rf_one ), "{$rf_what}: and moves nothing" );

	ss_assert_same( true, Reset_Layout::apply( $rf_one ), "{$rf_what}: the rule is applied" );
	$rf_applied = ss_layout_fs_snapshot( $rf_one );
	ss_assert_same( $rf_goal, ss_layout_fs_at( $rf_here ), "{$rf_what}: the directory holds what live has, or is free for the folder live delivers" );
	ss_assert_same( 'to', Reset_Layout::op_state( $rf_one, $rf_op ), "{$rf_what}: the entry reads as applied by this reset" );
	ss_assert_same( array(), $rf_applied['new'], "{$rf_what}: no parked link is left over" );
	ss_assert_same( true, Reset_Layout::check( $rf_one, $rf_build_exists ), "{$rf_what}: an applied rule passes the check of a replayed step" );
	ss_assert_same( true, Reset_Layout::apply( $rf_one ), "{$rf_what}: applying again goes through" );
	ss_assert_same( $rf_applied, ss_layout_fs_snapshot( $rf_one ), "{$rf_what}: and moves nothing" );

	ss_assert_same(
		array(
			'restored'   => 1,
			'incomplete' => array(),
		),
		Reset_Layout::undo( $rf_one ),
		"{$rf_what}: the rule is undone"
	);
	$rf_undone = ss_layout_fs_snapshot( $rf_one );
	ss_assert_same( $rf_seeded, $rf_undone['target'], "{$rf_what}: every link is back with its text, and every folder is the same folder" );
	ss_assert_same( array(), $rf_undone['old'], "{$rf_what}: nothing the reset moved away is left parked" );
	ss_assert_same( 'was', Reset_Layout::op_state( $rf_one, $rf_op ), "{$rf_what}: the entry reads as the reset found it again" );
	ss_assert_same(
		array(
			'restored'   => 0,
			'incomplete' => array(),
		),
		Reset_Layout::undo( $rf_one ),
		"{$rf_what}: undoing again restores nothing and reports nothing"
	);
	ss_assert_same( $rf_undone, ss_layout_fs_snapshot( $rf_one ), "{$rf_what}: and moves nothing" );
	ss_assert( true === Reset_Layout::discard_sides( $rf_one ) && ! file_exists( $rf_new ) && ! file_exists( $rf_old ), "{$rf_what}: the side directories are removed" );
	ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), "{$rf_what}: removing them leaves the directory as it was" );
}

ss_test_section( 'Reset layout: a whole directory applied and undone' );

// Builds the sandbox again and parks the links of the whole directory. Returns
// the directory as the reset finds it: folders get new inodes with each build.
$rf_stage = function () use ( $rf_root, $rf_plugins, $rf_journal ) {
	ss_layout_fs_seed( $rf_root );
	$found = ss_layout_fs_listing( $rf_plugins );
	Reset_Layout::stage_links( $rf_journal );
	return $found;
};

$rf_seeded = $rf_stage();
$rf_staged = ss_layout_fs_snapshot( $rf_journal );
ss_assert_same( $rf_seeded, $rf_staged['target'], 'a fresh sandbox is prepared, and nothing in the directory has moved' );
ss_assert_same( true, Reset_Layout::apply( $rf_journal ), 'every operation of the directory is applied' );
$rf_applied = ss_layout_fs_snapshot( $rf_journal );
ss_assert_same(
	array(
		'2024'        => 'link ' . ss_layout_text( '2024', 'latest' ),
		'akismet'     => $rf_seeded['akismet'],
		'dev-link'    => 'link ' . $rf_root . '/elsewhere',
		'folder-here' => 'link ' . ss_layout_text( 'folder-here', 'alpha' ),
		'newcomer'    => 'link ' . ss_layout_text( 'newcomer', 'alpha' ),
		're-pointed'  => 'link ' . ss_layout_text( 're-pointed', 'alpha' ),
		'with-backup' => 'link ' . ss_layout_text( 'with-backup', 'latest' ),
	),
	$rf_applied['target'],
	'the directory is laid out like live: links re-pointed, folders replaced by links, a link created, a link and a backup link moved away; the development link and the plain folder are as they were'
);
ss_assert_same(
	array(
		'2024'                 => 'link ' . ss_layout_text( '2024', 'alpha' ),
		'folder-here'          => $rf_seeded['folder-here'],
		're-pointed'           => 'link ' . ss_layout_text( 're-pointed', 'latest' ),
		'to-folder'            => 'link ' . ss_layout_text( 'to-folder', 'latest' ),
		'with-backup'          => $rf_seeded['with-backup'],
		'with-backup--symlink' => 'link ' . ss_layout_text( 'with-backup', 'alpha' ),
	),
	$rf_applied['old'],
	'everything the reset moved out is parked under its own name, each folder the very folder the sandbox had'
);
ss_assert_same( array(), $rf_applied['new'], 'every parked link went into the directory' );
ss_assert_same( 'the alpha build', @file_get_contents( $rf_plugins . '/folder-here/folder-here.php' ), 'the link that replaced a folder serves the build live uses' );
ss_assert_same( 'a sandbox folder', @file_get_contents( $rf_old . '/folder-here/folder-here.php' ), 'the folder it replaced is whole where it is parked' );
ss_assert_same( array_fill( 0, 7, 'to' ), ss_layout_fs_states( $rf_journal ), 'every operation reads as applied by this reset' );
ss_assert_same( true, Reset_Layout::check( $rf_journal, $rf_build_exists ), 'an applied directory passes the check of a replayed step' );
ss_assert_same( true, Reset_Layout::apply( $rf_journal ), 'applying the directory again goes through' );
ss_assert_same( $rf_applied, ss_layout_fs_snapshot( $rf_journal ), 'and moves nothing' );

// Live's folder arrives where the link was, as the content swap puts it.
mkdir( $rf_plugins . '/to-folder' );
file_put_contents( $rf_plugins . '/to-folder/to-folder.php', 'from live' );
ss_assert_same( 'to', Reset_Layout::op_state( $rf_journal, $rf_ops[4] ), 'a link that gave way still reads as applied once live\'s folder is in its place' );
ss_assert_same( true, Reset_Layout::check( $rf_journal, $rf_build_exists ), 'and the directory still passes the check' );
ss_test_rmrf( $rf_plugins . '/to-folder' );

ss_assert_same(
	array(
		'restored'   => 7,
		'incomplete' => array(),
	),
	Reset_Layout::undo( $rf_journal ),
	'every operation of the directory is undone'
);
$rf_undone = ss_layout_fs_snapshot( $rf_journal );
ss_assert_same( $rf_seeded, $rf_undone['target'], 'the directory is as the reset found it: each link with its text, each folder the same folder' );
ss_assert_same( array(), $rf_undone['old'], 'nothing is left where the reset parked what it moved out' );
ss_assert_same( array( 'folder-here', 'newcomer', 'with-backup' ), array_map( 'strval', array_keys( $rf_undone['new'] ) ), 'the links that had replaced a folder or filled a free name are parked again, out of the directory' );
ss_assert_same( array_fill( 0, 7, 'was' ), ss_layout_fs_states( $rf_journal ), 'no operation reads as applied' );
ss_assert_same(
	array(
		'restored'   => 0,
		'incomplete' => array(),
	),
	Reset_Layout::undo( $rf_journal ),
	'undoing the directory again restores nothing and reports nothing'
);
ss_assert_same( $rf_undone, ss_layout_fs_snapshot( $rf_journal ), 'and moves nothing' );

ss_test_section( 'Reset layout: a worker stopped between the two renames of a folder' );

// Applying stopped after the folder left the directory, before its link arrived.
$rf_seeded = $rf_stage();
$rf_folder = $rf_seeded['folder-here'];
rename( $rf_plugins . '/folder-here', $rf_old . '/folder-here' );
ss_assert_same( 'mid', Reset_Layout::op_state( $rf_journal, $rf_ops[1] ), 'a folder that left the directory while its link is still parked is half way, not unknown' );
ss_assert_same( true, Reset_Layout::check( $rf_journal, $rf_build_exists ), 'a replayed step passes the check from that state' );
ss_assert_same( true, Reset_Layout::apply( $rf_journal ), 'and applying continues from it' );
ss_assert_same( 'link ' . ss_layout_text( 'folder-here', 'alpha' ), ss_layout_fs_at( $rf_plugins . '/folder-here' ), 'the link is in place' );
ss_assert_same( $rf_folder, ss_layout_fs_listing( $rf_old )['folder-here'], 'the folder is parked, the same folder' );
ss_assert_same( array_fill( 0, 7, 'to' ), ss_layout_fs_states( $rf_journal ), 'and every other operation was applied with it' );

$rf_stage();
$rf_folder = ss_layout_fs_listing( $rf_plugins )['folder-here'];
rename( $rf_plugins . '/folder-here', $rf_old . '/folder-here' );
ss_assert_same(
	array(
		'restored'   => 1,
		'incomplete' => array(),
	),
	Reset_Layout::undo( $rf_journal ),
	'a rollback restores the folder from that state'
);
ss_assert_same( $rf_folder, ss_layout_fs_listing( $rf_plugins )['folder-here'], 'the folder is back in the directory, the same folder' );
ss_assert_same( 'a sandbox folder', @file_get_contents( $rf_plugins . '/folder-here/folder-here.php' ), 'with its files' );
ss_assert_same( 'link ' . ss_layout_text( 'folder-here', 'alpha' ), ss_layout_fs_at( $rf_new . '/folder-here' ), 'its link stays parked' );
ss_assert_same( array_fill( 0, 7, 'was' ), ss_layout_fs_states( $rf_journal ), 'nothing reads as applied' );

// Undoing stopped after the link left the directory, before the folder returned.
$rf_seeded = $rf_stage();
$rf_folder = $rf_seeded['folder-here'];
Reset_Layout::apply( $rf_journal );
rename( $rf_plugins . '/folder-here', $rf_new . '/folder-here' );
ss_assert_same( 'mid', Reset_Layout::op_state( $rf_journal, $rf_ops[1] ), 'a rollback stopped between its two renames leaves the same half-way state' );
ss_assert_same(
	array(
		'restored'   => 7,
		'incomplete' => array(),
	),
	Reset_Layout::undo( $rf_journal ),
	'a rollback that runs again finishes from it'
);
ss_assert_same( $rf_folder, ss_layout_fs_listing( $rf_plugins )['folder-here'], 'the folder is back, the same folder' );
ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), 'and the directory is as the reset found it' );

// Applying stopped between two entries: the first three are applied, the rest are not.
$rf_seeded = $rf_stage();
$rf_part   = Reset_Layout::new_journal( $rf_plugins, $rf_sides, array_slice( $rf_ops, 0, 3 ), array() );
ss_assert_same( true, Reset_Layout::apply( $rf_part ), 'the first entries of a directory are applied' );
ss_assert_same( array( 'to', 'to', 'to', 'was', 'was', 'was', 'was' ), ss_layout_fs_states( $rf_journal ), 'a worker stopped between two entries leaves each of them applied or as the reset found it' );
ss_assert_same( true, Reset_Layout::check( $rf_journal, $rf_build_exists ), 'a replayed step passes the check with some entries applied' );
ss_assert_same( true, Reset_Layout::apply( $rf_journal ), 'and applies the rest' );
ss_assert_same( array_fill( 0, 7, 'to' ), ss_layout_fs_states( $rf_journal ), 'every operation is applied in the end' );

$rf_seeded = $rf_stage();
Reset_Layout::apply( $rf_part );
ss_assert_same(
	array(
		'restored'   => 3,
		'incomplete' => array(),
	),
	Reset_Layout::undo( $rf_journal ),
	'a rollback from that point takes back the entries that were applied and reports none of the others'
);
ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), 'and the directory is as the reset found it' );

ss_test_section( 'Reset layout: an entry changed since the plan stops the reset before anything moves' );

$rf_changes = array(
	'a link someone re-pointed'                      => array(
		're-pointed',
		function () use ( $rf_plugins ) {
			unlink( $rf_plugins . '/re-pointed' );
			symlink( ss_layout_text( 're-pointed', '1.0.0' ), $rf_plugins . '/re-pointed' );
		},
		true,
	),
	'a folder that became a link like live\'s'       => array(
		'folder-here',
		function () use ( $rf_plugins ) {
			ss_test_rmrf( $rf_plugins . '/folder-here' );
			symlink( ss_layout_text( 'folder-here', 'alpha' ), $rf_plugins . '/folder-here' );
		},
		true,
	),
	'a link that became a folder'                    => array(
		'to-folder',
		function () use ( $rf_plugins ) {
			unlink( $rf_plugins . '/to-folder' );
			mkdir( $rf_plugins . '/to-folder' );
		},
		true,
	),
	'a link that is gone'                            => array(
		'2024',
		function () use ( $rf_plugins ) {
			unlink( $rf_plugins . '/2024' );
		},
		true,
	),
	'a link someone created where the reset creates one' => array(
		'newcomer',
		function () use ( $rf_plugins ) {
			symlink( ss_layout_text( 'newcomer', 'alpha' ), $rf_plugins . '/newcomer' );
		},
		true,
	),
	'a backup link someone re-pointed'               => array(
		'with-backup--symlink',
		function () use ( $rf_plugins ) {
			unlink( $rf_plugins . '/with-backup--symlink' );
			symlink( ss_layout_text( 'with-backup', 'latest' ), $rf_plugins . '/with-backup--symlink' );
		},
		true,
	),
	'a link someone re-pointed to the build live uses' => array(
		're-pointed',
		function () use ( $rf_plugins ) {
			unlink( $rf_plugins . '/re-pointed' );
			symlink( ss_layout_text( 're-pointed', 'alpha' ), $rf_plugins . '/re-pointed' );
		},
		true,
	),
	'a folder that left the directory with no link parked to replace it' => array(
		'folder-here',
		function () use ( $rf_plugins, $rf_new, $rf_old ) {
			rename( $rf_plugins . '/folder-here', $rf_old . '/folder-here' );
			unlink( $rf_new . '/folder-here' );
		},
		true,
	),
	'a link someone made where a folder was half way out' => array(
		'folder-here',
		function () use ( $rf_plugins, $rf_old ) {
			rename( $rf_plugins . '/folder-here', $rf_old . '/folder-here' );
			symlink( ss_layout_text( 'folder-here', 'alpha' ), $rf_plugins . '/folder-here' );
		},
		true,
	),
	'a folder that became a Git checkout'            => array(
		'folder-here',
		function () use ( $rf_plugins ) {
			mkdir( $rf_plugins . '/folder-here/.git' );
			file_put_contents( $rf_plugins . '/folder-here/.git/HEAD', "ref: refs/heads/trunk\n" );
		},
		true,
	),
	'a folder that became a linked worktree, whose .git is a file' => array(
		'folder-here',
		function () use ( $rf_plugins ) {
			file_put_contents( $rf_plugins . '/folder-here/.git', "gitdir: /home/dev/repo/.git/worktrees/folder-here\n" );
		},
		true,
	),
	'a folder that got a .git link, even one that points at nothing' => array(
		'with-backup',
		function () use ( $rf_root, $rf_plugins ) {
			symlink( $rf_root . '/no-such-repo/.git', $rf_plugins . '/with-backup/.git' );
		},
		true,
	),
	'a parked link that is missing'                  => array(
		're-pointed',
		function () use ( $rf_new ) {
			unlink( $rf_new . '/re-pointed' );
		},
		true,
	),
	'a spare link that is missing'                   => array(
		'2024',
		function () use ( $rf_old ) {
			unlink( $rf_old . '/2024' );
		},
		true,
	),
	'a build the host no longer holds'               => array(
		'newcomer',
		function () use ( $rf_host ) {
			ss_test_rmrf( $rf_host . '/newcomer/2.0.0-alpha.1' );
		},
		false,
	),
);
foreach ( $rf_changes as $rf_case => $rf_change ) {
	$rf_stage();
	call_user_func( $rf_change[1] );
	$rf_then  = ss_layout_fs_snapshot( $rf_journal );
	$rf_check = Reset_Layout::check( $rf_journal, $rf_build_exists );
	ss_assert_same( 'reset_layout_changed', ss_layout_code( $rf_check ), "{$rf_case} fails the check before the renames" );
	ss_assert( is_wp_error( $rf_check ) && false !== strpos( $rf_check->get_error_message(), 'plugins/' . $rf_change[0] ), "the error names the entry: {$rf_case}" );
	if ( $rf_change[2] ) {
		ss_assert_same( 'reset_layout_changed', ss_layout_code( Reset_Layout::apply( $rf_journal ) ), "applying refuses on its own account: {$rf_case}" );
	}
	ss_assert_same( $rf_then, ss_layout_fs_snapshot( $rf_journal ), "nothing was moved, not even an entry decided before that one: {$rf_case}" );
}

$rf_stage();
Reset_Layout::apply( $rf_journal );
ss_test_rmrf( $rf_host . '/newcomer/2.0.0-alpha.1' );
ss_assert_same( true, Reset_Layout::check( $rf_journal, $rf_build_exists ), 'a build that goes missing after its link is in place does not fail a replayed step: the rollback needs no build' );

// A .git keeps a folder from leaving the directory. It does not keep a folder
// the reset already parked from coming back.
$rf_found = $rf_stage();
Reset_Layout::apply( $rf_journal );
mkdir( $rf_old . '/folder-here/.git' );
ss_assert_same( true, Reset_Layout::check( $rf_journal, $rf_build_exists ), 'a .git that appears in a folder the reset already moved out does not fail a replayed step' );
ss_assert_same(
	array(
		'restored'   => 7,
		'incomplete' => array(),
	),
	Reset_Layout::undo( $rf_journal ),
	'and a rollback puts that folder back with the others'
);
ss_assert( $rf_found === ss_layout_fs_listing( $rf_plugins ) && is_dir( $rf_plugins . '/folder-here/.git' ), 'the directory is as the reset found it, and the folder holds its .git' );

// The .git test reads a folder the reset replaces by a link, and nothing
// else: an entry that is a link is followed to its build, and a .git in a build
// says nothing of the sandbox's own work.
$rf_stage();
file_put_contents( $rf_host . '/re-pointed/1.0.0/.git', "gitdir: /srv/builds/.git/worktrees/re-pointed\n" );
ss_assert( file_exists( $rf_plugins . '/re-pointed/.git' ), 'the link to re-point leads to a build that holds a .git file' );
ss_assert_same( true, Reset_Layout::check( $rf_journal, $rf_build_exists ), 'a link whose current build holds a .git passes the check: only a folder to replace by a link is read for one' );
ss_assert_same( true, Reset_Layout::apply( $rf_journal ), 'and the directory is applied' );
ss_assert_same( 'link ' . ss_layout_text( 're-pointed', 'alpha' ), ss_layout_fs_at( $rf_plugins . '/re-pointed' ), 'the link is re-pointed to the build live uses' );

// The side directories themselves. An entry is moved into one, or a link out
// of one, only while it is a directory of its own.
$rf_pair         = Reset_Layout::new_journal( $rf_plugins, $rf_sides, array( $rf_ops[2], $rf_ops[4] ), array() );
$rf_side_changes = array(
	'a side directory that is gone while a link is still to move into it' => array(
		$rf_pair,
		'to-folder',
		function () use ( $rf_plugins, $rf_new, $rf_old ) {
			rmdir( $rf_old );
			return array( $rf_plugins, $rf_new );
		},
	),
	'a file where the side directory of the moved entries was' => array(
		$rf_pair,
		'to-folder',
		function () use ( $rf_plugins, $rf_new, $rf_old ) {
			rmdir( $rf_old );
			file_put_contents( $rf_old, 'not a directory' );
			return array( $rf_plugins, $rf_new );
		},
	),
	'a link where the side directory of the parked links was' => array(
		$rf_journal,
		'2024',
		function () use ( $rf_root, $rf_plugins, $rf_new, $rf_old ) {
			rename( $rf_new, $rf_root . '/moved-side' );
			symlink( $rf_root . '/moved-side', $rf_new );
			return array( $rf_plugins, $rf_root . '/moved-side', $rf_old );
		},
	),
	'a link where the side directory of the moved entries was' => array(
		$rf_journal,
		'2024',
		function () use ( $rf_root, $rf_plugins, $rf_new, $rf_old ) {
			rename( $rf_old, $rf_root . '/moved-side' );
			symlink( $rf_root . '/moved-side', $rf_old );
			return array( $rf_plugins, $rf_new, $rf_root . '/moved-side' );
		},
	),
);
foreach ( $rf_side_changes as $rf_case => $rf_change ) {
	ss_layout_fs_seed( $rf_root );
	Reset_Layout::stage_links( $rf_change[0] );
	$rf_dirs  = call_user_func( $rf_change[2] );
	$rf_then  = array_map( 'ss_layout_fs_listing', $rf_dirs );
	$rf_check = Reset_Layout::check( $rf_change[0], $rf_build_exists );
	ss_assert_same( 'reset_layout_changed', ss_layout_code( $rf_check ), "{$rf_case} fails the check before the renames" );
	ss_assert( is_wp_error( $rf_check ) && false !== strpos( $rf_check->get_error_message(), 'plugins/' . $rf_change[1] ), "the error names the first entry that needs it: {$rf_case}" );
	ss_assert_same( 'reset_layout_changed', ss_layout_code( Reset_Layout::apply( $rf_change[0] ) ), "applying refuses on its own account: {$rf_case}" );
	ss_assert_same( $rf_then, array_map( 'ss_layout_fs_listing', $rf_dirs ), "nothing was moved, not even an entry that needs no such directory: {$rf_case}" );
}

// A side directory that is gone once nothing more is to move through it.
ss_layout_fs_seed( $rf_root );
$rf_one = Reset_Layout::new_journal( $rf_plugins, $rf_sides, array( $rf_ops[2] ), array() );
Reset_Layout::stage_links( $rf_one );
rmdir( $rf_old );
ss_assert_same( true, Reset_Layout::check( $rf_one, $rf_build_exists ), 'a link that only moves out of one side directory passes the check without the other' );
ss_assert_same( true, Reset_Layout::apply( $rf_one ), 'and is applied' );
ss_assert_same( 1, Reset_Layout::undo( $rf_one )['restored'], 'and undone' );

// Someone gave an entry the very link the reset was going to give it.
$rf_stage();
unlink( $rf_plugins . '/re-pointed' );
symlink( ss_layout_text( 're-pointed', 'alpha' ), $rf_plugins . '/re-pointed' );
$rf_then = ss_layout_fs_snapshot( $rf_journal );
ss_assert_same( 'unknown', Reset_Layout::op_state( $rf_journal, $rf_ops[3] ), 'a link that has live\'s text while the reset\'s own link is still parked was not re-pointed by the reset' );
ss_assert_same(
	array(
		'restored'   => 0,
		'incomplete' => array( 're-pointed' ),
	),
	Reset_Layout::undo( $rf_journal ),
	'a rollback does not put the old text back over a change the reset never made, and names the entry'
);
ss_assert_same( $rf_then, ss_layout_fs_snapshot( $rf_journal ), 'their link, the parked link and the spare are where they were' );

// An applied entry reads as applied only while what undoing it needs is parked.
$rf_stage();
Reset_Layout::apply( $rf_journal );
unlink( $rf_old . '/re-pointed' );
ss_test_rmrf( $rf_old . '/folder-here' );
ss_assert_same( 'unknown', Reset_Layout::op_state( $rf_journal, $rf_ops[3] ), 'a re-pointed link whose spare is gone does not read as applied' );
ss_assert_same( 'unknown', Reset_Layout::op_state( $rf_journal, $rf_ops[1] ), 'nor does a link in place of a folder that is parked nowhere' );
$rf_check = Reset_Layout::check( $rf_journal, $rf_build_exists );
ss_assert( 'reset_layout_changed' === ss_layout_code( $rf_check ) && false !== strpos( $rf_check->get_error_message(), 'plugins/folder-here' ), 'a replayed step does not pass the check with such an entry' );
ss_assert_same(
	array(
		'restored'   => 5,
		'incomplete' => array( 'folder-here', 're-pointed' ),
	),
	Reset_Layout::undo( $rf_journal ),
	'a rollback takes back the other entries and names those two'
);
ss_assert_same( 'link ' . ss_layout_text( 'folder-here', 'alpha' ), ss_layout_fs_at( $rf_plugins . '/folder-here' ), 'the link stays in the directory: nothing is parked to take its place' );
ss_assert_same( 'none', ss_layout_fs_at( $rf_new . '/folder-here' ), 'and is not parked again' );
ss_assert_same( 'link ' . ss_layout_text( 're-pointed', 'alpha' ), ss_layout_fs_at( $rf_plugins . '/re-pointed' ), 'the re-pointed link keeps the text it has' );

ss_test_section( 'Reset layout: a rollback never touches what the reset did not leave there' );

$rf_stage();
Reset_Layout::apply( $rf_journal );
// Live's folder landed where a link gave way, and the content rollback left it.
mkdir( $rf_plugins . '/to-folder' );
file_put_contents( $rf_plugins . '/to-folder/to-folder.php', 'from live' );
// Someone replaced the link the reset put in place with a folder of their own.
unlink( $rf_plugins . '/folder-here' );
mkdir( $rf_plugins . '/folder-here' );
file_put_contents( $rf_plugins . '/folder-here/folder-here.php', 'put here by hand' );
// Someone re-pointed a link the reset had re-pointed.
unlink( $rf_plugins . '/re-pointed' );
symlink( ss_layout_text( 're-pointed', '1.0.0' ), $rf_plugins . '/re-pointed' );
ss_assert_same( array( 'to', 'unknown', 'to', 'unknown', 'to', 'to', 'to' ), ss_layout_fs_states( $rf_journal ), 'an entry that is neither as the reset found it nor as it left it has no known state' );
ss_assert_same(
	array(
		'restored'   => 4,
		'incomplete' => array( 'folder-here', 're-pointed', 'to-folder' ),
	),
	Reset_Layout::undo( $rf_journal ),
	'a rollback restores what it can and names the entries it could not, in the order of the journal'
);
ss_assert_same( 'from live', @file_get_contents( $rf_plugins . '/to-folder/to-folder.php' ), 'a name occupied by something else is left as it is' );
ss_assert_same( 'link ' . ss_layout_text( 'to-folder', 'latest' ), ss_layout_fs_at( $rf_old . '/to-folder' ), 'and the link that belongs there stays parked' );
ss_assert_same( 'put here by hand', @file_get_contents( $rf_plugins . '/folder-here/folder-here.php' ), 'a folder someone put in place of the reset\'s link is not touched' );
ss_assert_same( 'a sandbox folder', @file_get_contents( $rf_old . '/folder-here/folder-here.php' ), 'the sandbox folder stays parked, whole' );
ss_assert_same( 'link ' . ss_layout_text( 're-pointed', '1.0.0' ), ss_layout_fs_at( $rf_plugins . '/re-pointed' ), 'a link someone re-pointed after the reset keeps their text' );
ss_assert_same( 'link ' . ss_layout_text( 're-pointed', 'latest' ), ss_layout_fs_at( $rf_old . '/re-pointed' ), 'and its spare stays parked' );
ss_assert_same( 'link ' . ss_layout_text( '2024', 'alpha' ), ss_layout_fs_at( $rf_plugins . '/2024' ), 'the other re-pointed link is back on its text' );
ss_assert( 'dir' === ss_layout_fs_at( $rf_plugins . '/with-backup' ) && 'link ' . ss_layout_text( 'with-backup', 'alpha' ) === ss_layout_fs_at( $rf_plugins . '/with-backup--symlink' ), 'the other folder is back, with its backup link' );
ss_assert_same( 'none', ss_layout_fs_at( $rf_plugins . '/newcomer' ), 'the link the reset created is out of the directory' );

ss_test_rmrf( $rf_plugins . '/to-folder' );
ss_assert_same(
	array(
		'restored'   => 1,
		'incomplete' => array( 'folder-here', 're-pointed' ),
	),
	Reset_Layout::undo( $rf_journal ),
	'once the name is free, a later rollback returns the link and still names the rest'
);
ss_assert_same( 'link ' . ss_layout_text( 'to-folder', 'latest' ), ss_layout_fs_at( $rf_plugins . '/to-folder' ), 'the link is back in the directory' );

// A backup link someone made again under the name the reset freed.
$rf_stage();
Reset_Layout::apply( $rf_journal );
symlink( $rf_root . '/elsewhere', $rf_plugins . '/with-backup--symlink' );
$rf_result = Reset_Layout::undo( $rf_journal );
ss_assert_same( array( 'with-backup--symlink' ), $rf_result['incomplete'], 'a backup name someone filled since is reported, not overwritten' );
ss_assert_same( 'link ' . $rf_root . '/elsewhere', ss_layout_fs_at( $rf_plugins . '/with-backup--symlink' ), 'their link stays' );
ss_assert_same( 'link ' . ss_layout_text( 'with-backup', 'alpha' ), ss_layout_fs_at( $rf_old . '/with-backup--symlink' ), 'and the sandbox\'s backup link stays parked' );

// A link that gave way to live's folder returns only to a free name, whatever holds it.
$rf_occupants = array(
	'a file'          => function ( $path ) {
		file_put_contents( $path, 'put here by hand' );
	},
	'a link'          => function ( $path ) use ( $rf_root ) {
		symlink( $rf_root . '/elsewhere', $path );
	},
	'an empty folder' => function ( $path ) {
		mkdir( $path );
	},
);
foreach ( $rf_occupants as $rf_case => $rf_occupy ) {
	$rf_stage();
	Reset_Layout::apply( $rf_journal );
	call_user_func( $rf_occupy, $rf_plugins . '/to-folder' );
	$rf_then = ss_layout_fs_at( $rf_plugins . '/to-folder' );
	ss_assert_same(
		array(
			'restored'   => 6,
			'incomplete' => array( 'to-folder' ),
		),
		Reset_Layout::undo( $rf_journal ),
		"{$rf_case} under the name of a link that gave way is reported, not overwritten"
	);
	ss_assert_same( $rf_then, ss_layout_fs_at( $rf_plugins . '/to-folder' ), "{$rf_case} someone put there is left as it is" );
	ss_assert_same( 'link ' . ss_layout_text( 'to-folder', 'latest' ), ss_layout_fs_at( $rf_old . '/to-folder' ), "and the link that belongs there stays parked: {$rf_case}" );
}

// A rollback that runs once the side directories are gone, as after a finished reset.
$rf_stage();
Reset_Layout::apply( $rf_journal );
Reset_Layout::discard_sides( $rf_journal );
$rf_then   = ss_layout_fs_listing( $rf_plugins );
$rf_result = Reset_Layout::undo( $rf_journal );
ss_assert_same( 0, $rf_result['restored'], 'with the side directories gone, a rollback restores nothing' );
ss_assert_same( $rf_then, ss_layout_fs_listing( $rf_plugins ), 'it moves nothing out of the directory: nothing is there to take the place' );
ss_assert( ! file_exists( $rf_new ) && ! file_exists( $rf_old ), 'and it never creates a side directory' );
ss_assert_same( $rf_names, $rf_result['incomplete'], 'every operation is reported, a name like 2024 as a string' );

ss_test_section( 'Reset layout: a rename the filesystem refuses' );

if ( $rl_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	$rf_stage();
	$rf_then = ss_layout_fs_snapshot( $rf_journal );
	chmod( $rf_plugins, 0555 );
	$rf_refused = Reset_Layout::apply( $rf_journal );
	chmod( $rf_plugins, 0755 );
	ss_assert_same( 'reset_link_rename', ss_layout_code( $rf_refused ), 'a rename the filesystem refuses stops applying, with an error of its own' );
	ss_assert_same( $rf_then, ss_layout_fs_snapshot( $rf_journal ), 'applying stopped at the first refusal: nothing moved' );

	// The folder leaves the directory, then its link cannot leave the side directory.
	ss_layout_fs_seed( $rf_root );
	$rf_one    = Reset_Layout::new_journal( $rf_plugins, $rf_sides, array( $rf_ops[1] ), array() );
	$rf_folder = ss_layout_fs_listing( $rf_plugins )['folder-here'];
	Reset_Layout::stage_links( $rf_one );
	chmod( $rf_new, 0555 );
	$rf_refused = Reset_Layout::apply( $rf_one );
	chmod( $rf_new, 0755 );
	ss_assert_same( 'reset_link_rename', ss_layout_code( $rf_refused ), 'a refusal between the two renames of a folder is reported' );
	ss_assert_same( 'mid', Reset_Layout::op_state( $rf_one, $rf_ops[1] ), 'the folder is half way' );
	ss_assert_same(
		array(
			'restored'   => 1,
			'incomplete' => array(),
		),
		Reset_Layout::undo( $rf_one ),
		'the rollback puts it back'
	);
	ss_assert_same( $rf_folder, ss_layout_fs_listing( $rf_plugins )['folder-here'], 'the same folder' );

	$rf_seeded = $rf_stage();
	Reset_Layout::apply( $rf_journal );
	$rf_then = ss_layout_fs_snapshot( $rf_journal );
	chmod( $rf_plugins, 0555 );
	$rf_result = Reset_Layout::undo( $rf_journal );
	chmod( $rf_plugins, 0755 );
	ss_assert_same(
		array(
			'restored'   => 0,
			'incomplete' => $rf_names,
		),
		$rf_result,
		'a rollback whose renames are refused reports every entry it could not restore'
	);
	ss_assert_same( $rf_then, ss_layout_fs_snapshot( $rf_journal ), 'and leaves each where it was, parked entries included' );
	ss_assert_same(
		array(
			'restored'   => 7,
			'incomplete' => array(),
		),
		Reset_Layout::undo( $rf_journal ),
		'a later rollback, once the directory can be written, restores them all'
	);
	ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), 'and the directory is as the reset found it' );
}

ss_test_section( 'Reset layout: a journal another release wrote' );

$rf_foreign            = $rf_journal;
$rf_foreign['release'] = SANDBOX_SYNC_VERSION . '.1';
$rf_stage();
$rf_then = ss_layout_fs_snapshot( $rf_journal );
ss_assert_same( 'reset_release_differs', ss_layout_code( Reset_Layout::apply( $rf_foreign ) ), 'a journal written by another release is not applied' );
ss_assert_same( 'reset_release_differs', ss_layout_code( Reset_Layout::check( $rf_foreign, $rf_build_exists ) ), 'nor does it pass the check before the renames' );
ss_assert_same( $rf_then, ss_layout_fs_snapshot( $rf_journal ), 'nothing was moved for it' );
Reset_Layout::apply( $rf_journal );
$rf_then = ss_layout_fs_snapshot( $rf_journal );
ss_assert_same(
	array(
		'restored'   => 0,
		'incomplete' => $rf_names,
	),
	Reset_Layout::undo( $rf_foreign ),
	'a rollback does not act on such a journal: every operation is reported as not restored'
);
unset( $rf_foreign['release'] );
ss_assert_same(
	array(
		'restored'   => 0,
		'incomplete' => $rf_names,
	),
	Reset_Layout::undo( $rf_foreign ),
	'a journal that names no release is treated the same'
);
ss_assert_same( 'reset_release_differs', ss_layout_code( Reset_Layout::apply( $rf_foreign ) ), 'and is not applied either' );
ss_assert_same( $rf_then, ss_layout_fs_snapshot( $rf_journal ), 'the directory and the parked entries are untouched' );
ss_assert_same( 7, Reset_Layout::undo( $rf_journal )['restored'], 'the release that wrote the journal still restores it' );

ss_test_section( 'Reset layout: parking again never destroys what a reset moved out' );

$rf_stage();
Reset_Layout::apply( $rf_journal );
$rf_then    = ss_layout_fs_snapshot( $rf_journal );
$rf_refused = Reset_Layout::stage_links( $rf_journal );
ss_assert_same( 'reset_stage_refused', ss_layout_code( $rf_refused ), 'parking is refused while a side directory holds a folder the reset moved out' );
ss_assert_same( $rf_then, ss_layout_fs_snapshot( $rf_journal ), 'nothing is cleared: every parked entry is still there' );
ss_assert_same( 'a sandbox folder', @file_get_contents( $rf_old . '/folder-here/folder-here.php' ), 'the folder is whole' );

ss_layout_fs_seed( $rf_root );
$rf_one = Reset_Layout::new_journal( $rf_plugins, $rf_sides, array( $rf_ops[4] ), array() );
Reset_Layout::stage_links( $rf_one );
Reset_Layout::apply( $rf_one );
ss_assert_same( 'reset_stage_refused', ss_layout_code( Reset_Layout::stage_links( $rf_one ) ), 'parking is refused too while a side directory holds a link the reset moved out' );
ss_assert_same( 'link ' . ss_layout_text( 'to-folder', 'latest' ), ss_layout_fs_at( $rf_old . '/to-folder' ), 'the link is still parked' );

ss_layout_fs_seed( $rf_root );
mkdir( $rf_old . '/left-by-hand', 0755, true );
file_put_contents( $rf_old . '/left-by-hand/notes.txt', 'not the reset\'s' );
ss_assert_same( 'reset_stage_refused', ss_layout_code( Reset_Layout::stage_links( $rf_journal ) ), 'a folder of any name in a side directory refuses the parking' );
ss_assert_same( 'not the reset\'s', @file_get_contents( $rf_old . '/left-by-hand/notes.txt' ), 'and is not deleted' );
ss_assert( ! file_exists( $rf_new ), 'the other side directory is not created for a parking that is refused' );

ss_test_section( 'Reset layout: removing the side directories' );

$rf_stage();
Reset_Layout::apply( $rf_journal );
mkdir( $rf_root . '/outside/kept', 0755, true );
file_put_contents( $rf_root . '/outside/keep.txt', 'outside the sandbox folder' );
file_put_contents( $rf_root . '/outside/kept/inner.txt', 'inside a linked directory' );
mkdir( $rf_old . '/folder-here/vendor/deep', 0755, true );
file_put_contents( $rf_old . '/folder-here/vendor/deep/file.php', 'nested' );
symlink( $rf_root . '/outside/keep.txt', $rf_old . '/folder-here/linked-file.txt' );
symlink( $rf_root . '/outside/kept', $rf_old . '/folder-here/vendor/linked-dir' );
$rf_then = ss_layout_fs_listing( $rf_plugins );
ss_assert_same( true, Reset_Layout::discard_sides( $rf_journal ), 'the side directories of a finished reset are removed' );
ss_assert( ! file_exists( $rf_new ) && ! is_link( $rf_new ) && ! file_exists( $rf_old ) && ! is_link( $rf_old ), 'neither is left, with the folders and links parked in them' );
ss_assert_same( 'outside the sandbox folder', @file_get_contents( $rf_root . '/outside/keep.txt' ), 'a file a parked folder linked to survives: the link is removed, not what it points at' );
ss_assert_same( 'inside a linked directory', @file_get_contents( $rf_root . '/outside/kept/inner.txt' ), 'a directory a parked folder linked to is never descended into' );
ss_assert_same( 'the latest build', @file_get_contents( $rf_host . '/to-folder/1.0.0/to-folder.php' ), 'the build a parked link pointed at is untouched' );
ss_assert_same( $rf_then, ss_layout_fs_listing( $rf_plugins ), 'the directory itself is untouched' );
ss_assert_same( true, Reset_Layout::discard_sides( $rf_journal ), 'removing side directories that are already gone succeeds' );

$rf_seeded = $rf_stage();
ss_assert_same( true, Reset_Layout::discard_sides( $rf_journal ), 'the side directories of a reset that never applied are removed' );
ss_assert( ! file_exists( $rf_new ) && ! file_exists( $rf_old ), 'with the links parked in them' );
ss_assert_same( 'the alpha build', @file_get_contents( $rf_host . '/re-pointed/2.0.0-alpha.1/re-pointed.php' ), 'the builds those links pointed at are untouched' );
ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), 'and the directory is as the reset found it' );

ss_test_section( 'Reset layout: whether anything of a directory is moved, read from disk' );

// The journal says 'planned' throughout: what is on disk is the answer.
ss_layout_fs_seed( $rf_root );
ss_assert_same( 'planned', $rf_journal['state'], 'the journal read here is stored as planned' );
ss_assert_same( false, Reset_Layout::moved( $rf_journal ), 'before anything is parked, nothing of the directory is moved' );
Reset_Layout::stage_links( $rf_journal );
ss_assert_same( false, Reset_Layout::moved( $rf_journal ), 'nor with the links of the reset parked: every one of them was made by the plan' );
Reset_Layout::apply( $rf_journal );
$rf_then = ss_layout_fs_snapshot( $rf_journal );
ss_assert_same( true, Reset_Layout::moved( $rf_journal ), 'once the operations are applied on disk, entries are moved, whatever state the journal is stored with' );
ss_assert_same( $rf_then, ss_layout_fs_snapshot( $rf_journal ), 'reading that moves nothing, in the directory or beside it' );
Reset_Layout::undo( $rf_journal );
ss_assert_same( false, Reset_Layout::moved( $rf_journal ), 'and taken back, they no longer are' );
// A worker stopped between the two renames of a folder.
$rf_stage();
rename( $rf_plugins . '/folder-here', $rf_old . '/folder-here' );
ss_assert_same( true, Reset_Layout::moved( $rf_journal ), 'a folder parked half way is moved' );
rename( $rf_old . '/folder-here', $rf_plugins . '/folder-here' );
ss_assert_same( false, Reset_Layout::moved( $rf_journal ), 'back in the directory, it is not' );
// Someone changed entries after the plan, before the reset touched them.
unlink( $rf_plugins . '/2024' );
symlink( ss_layout_text( '2024', 'latest' ), $rf_plugins . '/2024' );
unlink( $rf_plugins . '/to-folder' );
mkdir( $rf_plugins . '/to-folder' );
ss_assert_same( array( 'unknown', 'was', 'was', 'was', 'unknown', 'was', 'was' ), ss_layout_fs_states( $rf_journal ), 'two entries someone changed since the plan have no known state' );
ss_assert_same( false, Reset_Layout::moved( $rf_journal ), 'they are not moved: the reset parked nothing of theirs, and the spare of the link is the plan\'s' );

// An entry in no known state that left something beside the directory.
$rf_unknown = array(
	'a folder that became a link, which someone then replaced'  => array(
		$rf_ops[1],
		function () use ( $rf_plugins ) {
			unlink( $rf_plugins . '/folder-here' );
			symlink( ss_layout_text( 'folder-here', 'latest' ), $rf_plugins . '/folder-here' );
		},
	),
	'a link the reset re-pointed, which someone re-pointed again' => array(
		$rf_ops[0],
		function () use ( $rf_plugins ) {
			unlink( $rf_plugins . '/2024' );
			symlink( ss_layout_text( '2024', '1.0.0' ), $rf_plugins . '/2024' );
		},
	),
	'a backup link the reset removed, whose name someone filled'  => array(
		$rf_ops[6],
		function () use ( $rf_plugins, $rf_root ) {
			symlink( $rf_root . '/elsewhere', $rf_plugins . '/with-backup--symlink' );
		},
	),
);
foreach ( $rf_unknown as $rf_case => $rf_how ) {
	ss_layout_fs_seed( $rf_root );
	$rf_one = Reset_Layout::new_journal( $rf_plugins, $rf_sides, array( $rf_how[0] ), array() );
	Reset_Layout::stage_links( $rf_one );
	Reset_Layout::apply( $rf_one );
	call_user_func( $rf_how[1] );
	ss_assert_same( 'unknown', Reset_Layout::op_state( $rf_one, $rf_how[0] ), "{$rf_case} has no known state" );
	ss_assert_same( true, Reset_Layout::moved( $rf_one ), "and still counts as moved, for what the reset parked of it: {$rf_case}" );
}

// A journal this release does not act on.
$rf_seeded = $rf_stage();
ss_assert( ! isset( $rf_foreign['release'] ) && $rf_journal['old'] === $rf_foreign['old'], 'a journal that names no release, beside the same directory, is not one this release acts on' );
ss_assert_same( false, Reset_Layout::moved( $rf_foreign ), 'for such a journal, parked links alone are not entries that were moved' );
Reset_Layout::apply( $rf_journal );
ss_assert_same( true, Reset_Layout::moved( $rf_foreign ), 'a folder in a side directory is: a reset parks links only, so the folder left the directory' );
Reset_Layout::undo( $rf_journal );
$rf_bad        = $rf_journal;
$rf_bad['old'] = $rf_root . '/elsewhere';
ss_assert_same( false, Reset_Layout::moved( $rf_bad ), 'nothing is read for a journal whose side directory is not the one beside its directory' );
ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), 'and the directory is as the reset found it' );

ss_test_section( 'Reset layout: a wp-content path written with a trailing slash' );

ss_layout_fs_seed( $rf_root );
$rf_seeded        = ss_layout_fs_listing( $rf_plugins );
$rf_slashed       = $rf_content . '/';
$rf_slash_sides   = Reset_Layout::side_paths( $rf_slashed, 'jobAB12', 'plugins' );
$rf_slash_journal = Reset_Layout::new_journal( $rf_slashed . '/plugins', $rf_slash_sides, $rf_ops, array() );
ss_assert_same( $rf_content . '//plugins', $rf_slash_journal['target'], 'a content directory written with a trailing slash gives paths with a doubled slash, as plain concatenation does' );
ss_assert_same( true, Reset_Layout::stage_links( $rf_slash_journal ), 'the links of a reset are parked for such a journal' );
ss_assert_same( array_fill( 0, 7, 'was' ), ss_layout_fs_states( $rf_slash_journal ), 'every operation has a state' );
ss_assert_same( true, Reset_Layout::check( $rf_slash_journal, $rf_build_exists ), 'the check before the renames passes' );
ss_assert_same( true, Reset_Layout::apply( $rf_slash_journal ), 'the operations are applied' );
ss_assert_same( array_fill( 0, 7, 'to' ), ss_layout_fs_states( $rf_slash_journal ), 'and read as applied' );
ss_assert_same( 7, Reset_Layout::undo( $rf_slash_journal )['restored'], 'and are undone' );
ss_assert_same( $rf_seeded, ss_layout_fs_listing( $rf_plugins ), 'the directory is as the reset found it' );
ss_assert( true === Reset_Layout::discard_sides( $rf_slash_journal ) && ! file_exists( $rf_new ) && ! file_exists( $rf_old ), 'the side directories are removed' );
$rf_bad = Reset_Layout::new_journal( $rf_plugins, $rf_slash_sides, $rf_ops, array() );
ss_assert_same( 'reset_journal_invalid', ss_layout_code( Reset_Layout::stage_links( $rf_bad ) ), 'side directories written from another spelling of the path than the directory are not the ones beside it' );
ss_assert( false === Reset_Layout::discard_sides( $rf_bad ) && ! file_exists( $rf_new ) && ! file_exists( $rf_old ), 'nothing is parked or deleted for them' );
$rf_bad = Reset_Layout::new_journal( '/plugins', Reset_Layout::side_paths( '', 'jobAB12', 'plugins' ), array(), array() );
ss_assert( 'reset_journal_invalid' === ss_layout_code( Reset_Layout::stage_links( $rf_bad ) ) && false === Reset_Layout::discard_sides( $rf_bad ), 'a directory with no content directory above it is not acted on' );

ss_test_section( 'Reset layout: the same renames in themes/' );

$rf_themes = $rf_content . '/themes';
mkdir( $rf_themes, 0755, true );
mkdir( $rf_root . '/wordpress/themes/a-theme/1.0.0', 0755, true );
mkdir( $rf_root . '/wordpress/themes/a-theme/2.0.0', 0755, true );
symlink( '1.0.0', $rf_root . '/wordpress/themes/a-theme/previous' );
symlink( '2.0.0', $rf_root . '/wordpress/themes/a-theme/latest' );
symlink( ss_layout_text( 'a-theme', 'previous', 'themes' ), $rf_themes . '/a-theme' );
$rf_theme_op      = ss_layout_op( 'a-theme', 'relink', array( 'link', ss_layout_text( 'a-theme', 'previous', 'themes' ) ), array( 'link', ss_layout_text( 'a-theme', 'latest', 'themes' ) ) );
$rf_theme_journal = Reset_Layout::new_journal( $rf_themes, Reset_Layout::side_paths( $rf_content, 'jobAB12', 'themes' ), array( $rf_theme_op ), array() );
ss_assert_same( true, Reset_Layout::stage_links( $rf_theme_journal ), 'the link of a theme is parked' );
ss_assert( realpath( $rf_root . '/wordpress/themes/a-theme/2.0.0' ) === realpath( $rf_theme_journal['new'] . '/a-theme' ), 'and resolves into the themes tree of the host' );
ss_assert_same( true, Reset_Layout::apply( $rf_theme_journal ), 'a theme link is re-pointed' );
ss_assert_same( 'link ' . ss_layout_text( 'a-theme', 'latest', 'themes' ), ss_layout_fs_at( $rf_themes . '/a-theme' ), 'to the build live uses' );
ss_assert_same( 1, Reset_Layout::undo( $rf_theme_journal )['restored'], 'and put back' );
ss_assert_same( 'link ' . ss_layout_text( 'a-theme', 'previous', 'themes' ), ss_layout_fs_at( $rf_themes . '/a-theme' ), 'on the build it ran' );
ss_assert_same( true, Reset_Layout::discard_sides( $rf_theme_journal ), 'its side directories are removed' );
$rf_bad = Reset_Layout::new_journal( $rf_themes, Reset_Layout::side_paths( $rf_content, 'jobAB12', 'themes' ), array( ss_layout_op( 'a-theme', 'relink', array( 'link', ss_layout_text( 'a-theme', 'previous', 'themes' ) ), array( 'link', ss_layout_text( 'a-theme', 'latest' ) ) ) ), array() );
ss_assert( is_wp_error( Reset_Layout::stage_links( $rf_bad ) ), 'a theme link into the plugins tree is never parked' );
$rf_bad = Reset_Layout::new_journal( $rf_content . '/mu-plugins', Reset_Layout::side_paths( $rf_content, 'jobAB12', 'mu-plugins' ), array(), array() );
ss_assert( is_wp_error( Reset_Layout::stage_links( $rf_bad ) ) && is_wp_error( Reset_Layout::apply( $rf_bad ) ) && false === Reset_Layout::discard_sides( $rf_bad ), 'no journal is acted on for a directory other than plugins/ and themes/' );

ss_test_rmrf( $rf_root );
ss_assert( ! file_exists( $rf_root ), 'the reset filesystem fixture is removed' );

ss_test_section( 'Reset layout: live adds where its links point to its answer to the plugins action' );

/**
 * Live's answer to the `plugins` action without the links a reset reads: the
 * installed plugins and the top-level layout of plugins/ and themes/, built
 * the way the answer was built before a reset existed.
 *
 * @return array<string, mixed>
 */
function ss_layout_answer_without_links() {
	$active = (array) get_option( 'active_plugins' );
	$rows   = array();
	foreach ( get_plugins() as $file => $data ) {
		$top    = strtok( $file, '/' );
		$rows[] = array(
			'file'    => $file,
			'top'     => $top,
			'name'    => $data['Name'],
			'version' => $data['Version'],
			'active'  => in_array( $file, $active, true ),
			'symlink' => is_link( WP_CONTENT_DIR . '/plugins/' . $top ),
		);
	}
	return array(
		'plugins' => $rows,
		'tops'    => array(
			'plugins' => Files::top_level_listing( WP_CONTENT_DIR . '/plugins' ),
			'themes'  => Files::top_level_listing( WP_CONTENT_DIR . '/themes' ),
		),
	);
}

$ra_answer = new ReflectionMethod( Source_Endpoints::class, 'plugins_answer' );
if ( PHP_VERSION_ID < 80100 ) {
	$ra_answer->setAccessible( true );
}

// Live's wp-content: two managed links, a branch build with its backup link,
// a link whose name JSON could read as a number, a plain folder and a file.
// No host tree stands beside this directory, so the links dangle: the answer
// reports a link as written and never follows it.
$ra_plugins = WP_CONTENT_DIR . '/plugins';
$ra_themes  = WP_CONTENT_DIR . '/themes';
ss_test_rmrf( $ra_plugins );
ss_test_rmrf( $ra_themes );
mkdir( $ra_plugins . '/akismet', 0755, true );
mkdir( $ra_plugins . '/branch-build', 0755, true );
mkdir( $ra_themes . '/own-theme', 0755, true );
file_put_contents( $ra_plugins . '/akismet/akismet.php', '<?php' );
file_put_contents( $ra_plugins . '/hello.php', '<?php' );
symlink( ss_layout_text( '2024', '1.2.0' ), $ra_plugins . '/2024' );
symlink( ss_layout_text( 'branch-build', 'latest' ), $ra_plugins . '/branch-build--symlink' );
symlink( ss_layout_text( 'newspack-blocks', 'alpha' ), $ra_plugins . '/newspack-blocks' );
symlink( ss_layout_text( 'newspack-theme', 'latest', 'themes' ), $ra_themes . '/newspack-theme' );

$ra_plugins_before          = $GLOBALS['ss_test_plugins'];
$GLOBALS['ss_test_plugins'] = array(
	'akismet/akismet.php'                 => array(
		'Name'    => 'Akismet',
		'Version' => '5.3',
	),
	'hello.php'                           => array(
		'Name'    => 'Hello Dolly',
		'Version' => '1.7.2',
	),
	'newspack-blocks/newspack-blocks.php' => array(
		'Name'    => 'Newspack Blocks',
		'Version' => '4.1.0-alpha.1',
	),
);
update_option( 'active_plugins', array( 'akismet/akismet.php', 'newspack-blocks/newspack-blocks.php' ) );

$ra_rows = array(
	array(
		'file'    => 'akismet/akismet.php',
		'top'     => 'akismet',
		'name'    => 'Akismet',
		'version' => '5.3',
		'active'  => true,
		'symlink' => false,
	),
	array(
		'file'    => 'hello.php',
		'top'     => 'hello.php',
		'name'    => 'Hello Dolly',
		'version' => '1.7.2',
		'active'  => false,
		'symlink' => false,
	),
	array(
		'file'    => 'newspack-blocks/newspack-blocks.php',
		'top'     => 'newspack-blocks',
		'name'    => 'Newspack Blocks',
		'version' => '4.1.0-alpha.1',
		'active'  => true,
		'symlink' => true,
	),
);
$ra_tops = array(
	'plugins' => array(
		'dirs'  => array( 'akismet', 'branch-build' ),
		'files' => array( 'hello.php' ),
		'links' => array( '2024', 'branch-build--symlink', 'newspack-blocks' ),
	),
	'themes'  => array(
		'dirs'  => array( 'own-theme' ),
		'files' => array(),
		'links' => array( 'newspack-theme' ),
	),
);
ss_assert_same(
	array(
		'plugins' => $ra_rows,
		'tops'    => $ra_tops,
	),
	ss_layout_answer_without_links(),
	'the answer as it was before a reset existed holds the installed plugins and the layout of both directories'
);

$ra_got = $ra_answer->invoke( null );
ss_assert_same( array( 'plugins', 'tops', 'reset_layout' ), array_keys( $ra_got ), 'the answer to the plugins action carries the links for a reset after the two keys it already had' );
ss_assert_same( $ra_rows, $ra_got['plugins'], 'the installed plugins are reported as before' );
ss_assert_same( $ra_tops, $ra_got['tops'], 'the layout of plugins/ and themes/ is reported as before' );
ss_assert_same( Reset_Layout::live_payload( WP_CONTENT_DIR ), $ra_got['reset_layout'], 'the links for a reset are the ones read from this site\'s wp-content' );
ss_assert_same(
	array(
		'release' => SANDBOX_SYNC_VERSION,
		'plugins' => array(
			array( '2024', ss_layout_text( '2024', '1.2.0' ) ),
			array( 'branch-build--symlink', ss_layout_text( 'branch-build', 'latest' ) ),
			array( 'newspack-blocks', ss_layout_text( 'newspack-blocks', 'alpha' ) ),
		),
		'themes'  => array(
			array( 'newspack-theme', ss_layout_text( 'newspack-theme', 'latest', 'themes' ) ),
		),
	),
	$ra_got['reset_layout'],
	'they are this site\'s release and, per directory, every link with its text as written'
);

$ra_without = $ra_got;
unset( $ra_without['reset_layout'] );
ss_assert_same( wp_json_encode( ss_layout_answer_without_links() ), wp_json_encode( $ra_without ), 'without the new key the answer is, byte for byte, what a sandbox on an earlier release reads' );

// The sandbox reads the answer after it travelled as JSON.
$ra_read = Reset_Layout::read_live( json_decode( (string) wp_json_encode( $ra_got ), true ) );
ss_assert_same(
	array(
		'plugins' => array(
			ss_layout_entry( '2024', 'link', ss_layout_text( '2024', '1.2.0' ) ),
			ss_layout_entry( 'akismet', 'dir' ),
			ss_layout_entry( 'branch-build', 'dir' ),
			ss_layout_entry( 'branch-build--symlink', 'link', ss_layout_text( 'branch-build', 'latest' ) ),
			ss_layout_entry( 'hello.php', 'file' ),
			ss_layout_entry( 'newspack-blocks', 'link', ss_layout_text( 'newspack-blocks', 'alpha' ) ),
		),
		'themes'  => array(
			ss_layout_entry( 'newspack-theme', 'link', ss_layout_text( 'newspack-theme', 'latest', 'themes' ) ),
			ss_layout_entry( 'own-theme', 'dir' ),
		),
	),
	$ra_read,
	'a sandbox on the same release reads the whole answer as live\'s entries, a numeric-looking name included'
);

ss_test_rmrf( $ra_themes );
$ra_got = $ra_answer->invoke( null );
ss_assert_same( array(), $ra_got['reset_layout']['themes'], 'a site with no themes/ reports no theme link' );
ss_assert_same( $ra_got['tops']['plugins']['links'], array_column( $ra_got['reset_layout']['plugins'], 0 ), 'and still reports the links of plugins/' );
mkdir( $ra_themes . '/own-theme', 0755, true );
symlink( ss_layout_text( 'newspack-theme', 'latest', 'themes' ), $ra_themes . '/newspack-theme' );

if ( $rl_is_root ) {
	echo "  SKIPPED: running as root, for whom an unreadable directory lists all the same.\n";
} else {
	foreach ( array( $ra_plugins, $ra_themes ) as $ra_closed ) {
		// The layout report warns about a directory it cannot open, as it did
		// before this key: the warning is no part of what is compared here.
		// The directory is shared with the other test files and outlives the run,
		// so it is opened again whether or not the answer throws.
		chmod( $ra_closed, 0000 );
		// PHP 7.4 keeps what it knew of the entries of the directory across
		// the chmod: without this, the answer says a link is one from the
		// cache while the comparison below reads the disk.
		clearstatcache( true );
		try {
			$ra_got  = @$ra_answer->invoke( null );
			$ra_then = @ss_layout_answer_without_links();
		} finally {
			chmod( $ra_closed, 0755 );
		}
		$ra_label = basename( $ra_closed );
		ss_assert( is_array( $ra_got ) && ! array_key_exists( 'reset_layout', $ra_got ), 'with a ' . $ra_label . '/ that cannot be listed the answer carries no links for a reset, not a list that reads as a site without links' );
		ss_assert_same( $ra_then, $ra_got, 'and the rest of the answer is what it was before the key existed' );
		ss_assert_same( wp_json_encode( $ra_then ), wp_json_encode( $ra_got ), 'byte for byte' );
		$ra_refused = Reset_Layout::read_live( $ra_got );
		ss_assert_same( 'reset_needs_newer_live', ss_layout_code( $ra_refused ), 'a sandbox refuses to reset from such an answer' );
		// This live site runs the sandbox's release. The refusal blames no
		// earlier release for the missing report, and its next step covers a
		// live site that could not read its directories.
		$ra_said = is_wp_error( $ra_refused ) ? Sync_Runner::reset_error_text( $ra_refused ) : '';
		ss_assert( '' !== $ra_said && false === strpos( $ra_said, 'runs a Sandbox Sync release that does not report' ), 'the refusal does not say that live runs a release without the report: with a ' . $ra_label . '/ it cannot list, a live site on this release leaves it out too' );
		ss_assert( false !== strpos( $ra_said, 'If both run the same release' ) && false !== strpos( $ra_said, 'could not list its plugins/ or themes/' ), 'and its next step says what to check on a live site that runs the same release (' . $ra_label . '/)' );
		ss_assert( false !== strpos( $ra_said, 'earlier Sandbox Sync release' ) && false !== strpos( $ra_said, 'update it' ), 'beside the update an earlier release needs (' . $ra_label . '/)' );
	}
	$ra_got = $ra_answer->invoke( null );
	ss_assert( isset( $ra_got['reset_layout'] ) && $ra_tops === $ra_got['tops'], 'once both directories can be listed again the answer carries the links' );

	// A run killed between the two chmod above leaves the directory closed,
	// in a wp-content that outlives the run. The bootstrap opens it again
	// before any test file runs.
	chmod( $ra_plugins, 0000 );
	chmod( $ra_themes, 0000 );
	ss_test_repair_content_dir();
	ss_assert_same( array( 0755, 0755 ), array( fileperms( $ra_plugins ) & 0777, fileperms( $ra_themes ) & 0777 ), 'a plugins/ and a themes/ an earlier run left closed are opened again by what the bootstrap runs first' );
	ss_assert_same( $ra_got, $ra_answer->invoke( null ), 'and the answer is built from them as before' );
}

// A run killed while a reset had entries parked leaves its side directories
// in the same wp-content. The bootstrap removes them too, links included,
// and nothing else.
$ra_leftover = WP_CONTENT_DIR . '/.sandbox-sync-links-jobleftover-plugins-old';
mkdir( $ra_leftover . '/akismet', 0755, true );
file_put_contents( $ra_leftover . '/akismet/akismet.php', 'parked by a run that was killed' );
symlink( ss_layout_text( 'newspack-blocks', 'latest' ), $ra_leftover . '/newspack-blocks' );
$ra_before = ss_layout_fs_listing( $ra_plugins );
ss_test_repair_content_dir();
ss_assert_same( array(), glob( WP_CONTENT_DIR . '/.sandbox-sync-links-*' ), 'the side directories an earlier run left in wp-content are removed by what the bootstrap runs first' );
ss_assert_same( $ra_before, ss_layout_fs_listing( $ra_plugins ), 'plugins/ itself is left as it is' );

// A run killed while a sync held a directory swapped leaves the rollback
// copy, the stage and the work files of that sync there as well. A later
// test that looks for what its own syncs left would find them.
$ra_killed = array(
	WP_CONTENT_DIR . '/.sandbox-sync-bak-jobleftover-plugins',
	WP_CONTENT_DIR . '/.sandbox-sync-stage-jobleftover-plugins',
	WP_CONTENT_DIR . '/.sandbox-sync-work',
);
foreach ( $ra_killed as $ra_leftover ) {
	mkdir( $ra_leftover . '/jobleftover', 0755, true );
	file_put_contents( $ra_leftover . '/jobleftover/akismet.php', 'left by a run that was killed' );
}
ss_test_repair_content_dir();
clearstatcache( true );
ss_assert_same( array(), array_values( array_filter( $ra_killed, 'file_exists' ) ), 'the rollback copy, the stage and the work files an earlier run left in wp-content are removed by what the bootstrap runs first' );
ss_assert_same( $ra_before, ss_layout_fs_listing( $ra_plugins ), 'and plugins/ is left as it is' );
foreach ( $ra_killed as $ra_leftover ) {
	ss_test_rmrf( $ra_leftover );
}

$GLOBALS['ss_test_plugins'] = $ra_plugins_before;
delete_option( 'active_plugins' );
ss_test_rmrf( $ra_plugins );
ss_test_rmrf( $ra_themes );
ss_assert( ! file_exists( $ra_plugins ) && ! file_exists( $ra_themes ), 'the live answer fixture is removed' );

// -- Starting a reset ---------------------------------------------------------------

/**
 * Stands in for live: answers the `plugins` action with $answer, and counts
 * how often it was asked.
 *
 * @param array|WP_Error $answer Live's answer, or the error the request ends in.
 * @param int            $asked  Counter, raised by each request to the action.
 * @return void
 */
function ss_layout_live_stub( $answer, &$asked ) {
	$GLOBALS['ss_test_remote_get'] = function ( $url ) use ( $answer, &$asked ) {
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		if ( ! isset( $query['sandbox_sync'] ) || 'plugins' !== $query['sandbox_sync'] ) {
			return array(
				'response' => array( 'code' => 500 ),
				'body'     => '{"error":"unexpected"}',
			);
		}
		++$asked;
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( $answer ),
		);
	};
}

/**
 * Removes what a started job leaves behind: its log file and its record.
 *
 * @param mixed $job What start_job() returned.
 * @return void
 */
function ss_layout_forget_job( $job ) {
	if ( is_array( $job ) ) {
		$log = Job::log_path( $job['id'] );
		if ( is_string( $log ) && is_file( $log ) ) {
			unlink( $log );
		}
	}
	delete_option( Job::OPT );
}

/**
 * Stands in for the options table while a job starts: keeps every option
 * where the suite keeps them, and remembers each version of the job record
 * in the order it was saved. A request killed between two saves leaves the
 * earlier of them as the stored job. A test that sets $watch also learns what
 * was true at the moment of each save.
 */
final class SS_Layout_Job_Saves {
	/** @var array[] Every value saved as the job record, oldest first. */
	public $saves = array();

	/** @var callable|null Given a job record as it is saved, returns what to note of that moment. */
	public $watch = null;

	/** @var array What $watch returned for each save, oldest first. */
	public $seen = array();

	public function get( $name, $default_value ) {
		return array_key_exists( $name, $GLOBALS['ss_test_options'] ) ? $GLOBALS['ss_test_options'][ $name ] : $default_value;
	}

	public function update( $name, $value ) {
		if ( Job::OPT === $name ) {
			$this->saves[] = $value;
			if ( null !== $this->watch ) {
				$this->seen[] = call_user_func( $this->watch, $value );
			}
		}
		$GLOBALS['ss_test_options'][ $name ] = $value;
		return true;
	}

	public function delete( $name ) {
		unset( $GLOBALS['ss_test_options'][ $name ] );
		return true;
	}

	public function add( $name, $value ) {
		if ( array_key_exists( $name, $GLOBALS['ss_test_options'] ) ) {
			return false;
		}
		$GLOBALS['ss_test_options'][ $name ] = $value;
		return true;
	}
}

/**
 * Leaves a sync that activated plugins/ and then stopped: its record is of a
 * running job with a heartbeat too old to be alive, and holds an empty
 * rollback copy of plugins/ for the caller to fill. The next start takes
 * the job over and puts plugins/ back from that copy.
 *
 * @param array $how How the sync activated the directory: the keys step_dir_activate() adds
 *                   to the state of a directory it swapped by its contents, or none for a
 *                   directory it renamed into place.
 * @return array The stored job. The copy is at $job['working_dirs']['plugins']['backup'].
 */
function ss_layout_abandoned_sync( array $how = array() ) {
	$job    = Job::create( array( 'dirs' => array( 'plugins' ) ), 1, false );
	$backup = WP_CONTENT_DIR . '/.sandbox-sync-bak-' . $job['id'] . '-plugins';
	mkdir( $backup, 0755 );
	$job['working_dirs']['plugins'] = array_merge(
		array(
			'target'     => WP_CONTENT_DIR . '/plugins',
			'stage'      => WP_CONTENT_DIR . '/.sandbox-sync-work/' . $job['id'] . '/plugins',
			'backup'     => $backup,
			'activated'  => true,
			'had_target' => true,
		),
		$how
	);
	$job['heartbeat']               = $job['heartbeat'] - Sync_Runner::STALE_JOB_SECONDS - 5;
	Job::save( $job );
	return $job;
}

/**
 * A closed state, as a failed sync leaves it.
 *
 * @return array<string, mixed>
 */
function ss_layout_closed_state() {
	return array(
		'since'     => time(),
		'guard_job' => '',
		'error'     => 'The earlier tables could not be put back.',
		'kept'      => array(
			array(
				'job_id'  => 'aaaaaaaaaaaa',
				'mapping' => array(),
				'tables'  => array(),
			),
		),
	);
}

ss_test_section( 'Reset: the options a reset runs with' );
ss_test_reset_options();

$rs_options = Sync_Runner::options_for_reset();
ss_assert_same( true, $rs_options['db'], 'a reset syncs the database' );
ss_assert_same( Source_Endpoints::SYNCABLE_DIRS, $rs_options['dirs'], 'and all four directories' );
ss_assert_same( null, $rs_options['plugins'], 'every plugin' );
ss_assert_same( null, $rs_options['uploads_scope'], 'all uploads' );
ss_assert_same( array(), $rs_options['excluded_tables'], 'every table' );
ss_assert_same( Sync_Runner::DEFAULT_SCHEMA_ONLY_TABLES, $rs_options['schema_only_tables'], 'with the default schema-only list' );
ss_assert_same( Safety::default_keys(), $rs_options['safety'], 'a reset applies the default safety rules' );
ss_assert_same( Connections::keys(), $rs_options['connections'], 'and keeps every connection of the sandbox' );
ss_assert_same( array(), $rs_options['config_constants'], 'it replicates no constant from live' );
ss_assert_same( true, $rs_options['incremental'], 'unchanged tables and files are skipped' );
ss_assert_same( false, $rs_options['uploads_full_audit'], 'uploads are not scanned again in full' );
ss_assert_same( false, $rs_options['uploads_adopt'], 'and not adopted' );
ss_assert_same( Sync_Runner::clean_options( $rs_options ), $rs_options, 'the options are as a job keeps them: cleaning them changes nothing' );
ss_assert_same( array_keys( Sync_Runner::clean_options( array() ) ), array_keys( $rs_options ), 'they hold the keys of a job\'s options and no other' );

// The options of the last sync started on the page are no input to a reset.
update_option(
	Remembered_Options::OPT,
	array(
		'host'             => Connections::site_host(),
		'db'               => false,
		'dirs'             => array( 'uploads' ),
		'incremental'      => false,
		'plugins'          => array( 'akismet' ),
		'safety'           => array(),
		'connections'      => array(),
		'config_constants' => array( 'NEWSPACK_FOO' ),
		'excluded_tables'  => array( 'posts' ),
	)
);
ss_assert_same( $rs_options, Sync_Runner::options_for_reset(), 'the options remembered from the page change nothing in a reset' );
delete_option( Remembered_Options::OPT );

update_option( Sync_Runner::OPT_LEFT_SWAPPED, ss_layout_closed_state() );
$rs_closed_options = Sync_Runner::options_for_reset();
ss_assert_same( false, $rs_closed_options['incremental'], 'on a sandbox a failed sync left closed, a reset imports and fetches everything' );
ss_assert_same( array_merge( $rs_options, array( 'incremental' => false ) ), $rs_closed_options, 'and differs from any other reset in that alone' );
delete_option( Sync_Runner::OPT_LEFT_SWAPPED );

ss_test_section( 'Reset: what a reset decides for a directory of this sandbox' );

$rs_decide = new ReflectionMethod( Sync_Runner::class, 'reset_decide_dir' );
if ( PHP_VERSION_ID < 80100 ) {
	$rs_decide->setAccessible( true );
}

// A sandbox with the host tree its managed links point into, and an entry for
// every rule. On top of the fixture: the plugin the email block installs, held
// as a folder where live links it; a theme of that name; and a theme link.
$rs_root    = sys_get_temp_dir() . '/ss-reset-start-' . bin2hex( random_bytes( 4 ) );
$rs_plugins = $rs_root . '/htdocs/wp-content/plugins';
$rs_themes  = $rs_root . '/htdocs/wp-content/themes';
ss_layout_fs_seed( $rs_root );
mkdir( $rs_plugins . '/' . Safety::STOP_EMAILS_SLUG, 0755 );
mkdir( $rs_themes . '/' . Safety::STOP_EMAILS_SLUG, 0755, true );
symlink( ss_layout_text( 'a-theme', 'previous', 'themes' ), $rs_themes . '/a-theme' );
foreach ( array( 'plugins/' . Safety::STOP_EMAILS_SLUG, 'themes/' . Safety::STOP_EMAILS_SLUG, 'themes/a-theme' ) as $rs_package ) {
	mkdir( $rs_root . '/wordpress/' . $rs_package . '/1.0.0', 0755, true );
	mkdir( $rs_root . '/wordpress/' . $rs_package . '/0.9.0', 0755, true );
	symlink( '1.0.0', $rs_root . '/wordpress/' . $rs_package . '/latest' );
	symlink( '0.9.0', $rs_root . '/wordpress/' . $rs_package . '/previous' );
}
$rs_seeded = array( ss_layout_fs_listing( $rs_plugins ), ss_layout_fs_listing( $rs_themes ) );

$rs_live = array(
	ss_layout_entry( '2024', 'link', ss_layout_text( '2024', 'latest' ) ),
	ss_layout_entry( 'akismet', 'dir' ),
	ss_layout_entry( 'folder-here', 'link', ss_layout_text( 'folder-here', 'alpha' ) ),
	ss_layout_entry( 'newcomer', 'link', ss_layout_text( 'newcomer', 'alpha' ) ),
	ss_layout_entry( 'no-build-here', 'link', ss_layout_text( 'no-build-here', 'latest' ) ),
	ss_layout_entry( 're-pointed', 'link', ss_layout_text( 're-pointed', 'alpha' ) ),
	ss_layout_entry( Safety::STOP_EMAILS_SLUG, 'link', ss_layout_text( Safety::STOP_EMAILS_SLUG, 'latest' ) ),
	ss_layout_entry( 'to-folder', 'dir' ),
	ss_layout_entry( 'with-backup', 'link', ss_layout_text( 'with-backup', 'latest' ) ),
);
$rs_ops  = array(
	ss_layout_op( '2024', 'relink', array( 'link', ss_layout_text( '2024', 'alpha' ) ), array( 'link', ss_layout_text( '2024', 'latest' ) ) ),
	ss_layout_op( 'folder-here', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'folder-here', 'alpha' ) ) ),
	ss_layout_op( 'newcomer', 'create_link', array( 'none', '' ), array( 'link', ss_layout_text( 'newcomer', 'alpha' ) ) ),
	ss_layout_op( 're-pointed', 'relink', array( 'link', ss_layout_text( 're-pointed', 'latest' ) ), array( 'link', ss_layout_text( 're-pointed', 'alpha' ) ) ),
	ss_layout_op( 'to-folder', 'link_to_folder', array( 'link', ss_layout_text( 'to-folder', 'latest' ) ), array( 'dir', '' ) ),
	ss_layout_op( 'with-backup', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'with-backup', 'latest' ) ) ),
	ss_layout_op( 'with-backup--symlink', 'remove_backup', array( 'link', ss_layout_text( 'with-backup', 'alpha' ) ), array( 'none', '' ), 'with-backup' ),
);

$rs_decided = $rs_decide->invoke( null, 'plugins', $rs_plugins, $rs_live );
ss_assert_same( array( 'ops', 'left', 'fingerprint' ), array_keys( $rs_decided ), 'a directory is decided as its operations, the entries left alone and a fingerprint' );
ss_assert_same( $rs_ops, $rs_decided['ops'], 'every rule is decided from what the directory holds, each build looked up from that directory' );
ss_assert_same(
	array(
		array(
			'name'   => 'no-build-here',
			'reason' => 'build_missing',
		),
	),
	$rs_decided['left'],
	'a link to a build this host does not hold is left alone; the plugin of the email block is neither changed nor listed'
);
ss_assert_same( Reset_Layout::fingerprint( $rs_ops ), $rs_decided['fingerprint'], 'the fingerprint is that of the operations' );

$rs_theme_live    = array(
	ss_layout_entry( 'a-theme', 'link', ss_layout_text( 'a-theme', 'latest', 'themes' ) ),
	ss_layout_entry( Safety::STOP_EMAILS_SLUG, 'link', ss_layout_text( Safety::STOP_EMAILS_SLUG, 'latest', 'themes' ) ),
);
$rs_theme_decided = $rs_decide->invoke( null, 'themes', $rs_themes, $rs_theme_live );
ss_assert_same(
	array(
		ss_layout_op( 'a-theme', 'relink', array( 'link', ss_layout_text( 'a-theme', 'previous', 'themes' ) ), array( 'link', ss_layout_text( 'a-theme', 'latest', 'themes' ) ) ),
		ss_layout_op( Safety::STOP_EMAILS_SLUG, 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( Safety::STOP_EMAILS_SLUG, 'latest', 'themes' ) ) ),
	),
	$rs_theme_decided['ops'],
	'themes/ is decided against the theme builds of the host, and no theme name is protected'
);
ss_assert_same( array(), $rs_theme_decided['left'], 'with nothing left alone there' );

unlink( $rs_root . '/wordpress/plugins/re-pointed/alpha' );
$rs_decided = $rs_decide->invoke( null, 'plugins', $rs_plugins, $rs_live );
ss_assert( in_array( 're-pointed', array_column( $rs_decided['left'], 'name' ), true ) && ! in_array( 're-pointed', array_column( $rs_decided['ops'], 'name' ), true ), 'a build that is gone from the host turns its operation into an entry left alone' );
ss_assert( Reset_Layout::fingerprint( $rs_ops ) !== $rs_decided['fingerprint'], 'and changes the fingerprint' );
symlink( '2.0.0-alpha.1', $rs_root . '/wordpress/plugins/re-pointed/alpha' );

// A build is a directory. A file at the place the link text leads to is none.
unlink( $rs_root . '/wordpress/plugins/newcomer/alpha' );
file_put_contents( $rs_root . '/wordpress/plugins/newcomer/alpha', 'a file where the build would be' );
$rs_decided = $rs_decide->invoke( null, 'plugins', $rs_plugins, $rs_live );
ss_assert(
	in_array(
		array(
			'name'   => 'newcomer',
			'reason' => 'build_missing',
		),
		$rs_decided['left'],
		true
	),
	'a link whose build path holds a file is left alone like one whose build is missing'
);
ss_assert( ! in_array( 'newcomer', array_column( $rs_decided['ops'], 'name' ), true ), 'and no link to that file is created' );
unlink( $rs_root . '/wordpress/plugins/newcomer/alpha' );
symlink( '2.0.0-alpha.1', $rs_root . '/wordpress/plugins/newcomer/alpha' );
ss_assert_same( $rs_ops, $rs_decide->invoke( null, 'plugins', $rs_plugins, $rs_live )['ops'], 'with both builds back, every rule is decided as at first' );

ss_assert_same( array( ss_layout_fs_listing( $rs_plugins ), ss_layout_fs_listing( $rs_themes ) ), $rs_seeded, 'deciding changes nothing in either directory' );
ss_assert( array() === glob( $rs_root . '/htdocs/wp-content/.sandbox-sync-links-*' ), 'and parks nothing beside them' );

ss_test_rmrf( $rs_root );
ss_assert( ! file_exists( $rs_root ), 'the reset decision fixture is removed' );

ss_test_section( 'Reset: what a reset would do, said before it starts' );
ss_test_reset_options();

// This sandbox has no host tree beside its wp-content, like a local sandbox
// synced from a hosted live site: no build live links to exists here. Its
// plugins/ and themes/ each hold a managed link where live holds a folder,
// which a reset can act on without any build.
$rp_plugins = WP_CONTENT_DIR . '/plugins';
$rp_themes  = WP_CONTENT_DIR . '/themes';
ss_test_rmrf( $rp_plugins );
ss_test_rmrf( $rp_themes );
mkdir( $rp_plugins . '/own-plugin', 0755, true );
mkdir( $rp_themes, 0755, true );
symlink( ss_layout_text( 'gone-to-folder', 'latest' ), $rp_plugins . '/gone-to-folder' );
symlink( ss_layout_text( 'on-alpha', 'alpha' ), $rp_plugins . '/on-alpha' );
symlink( ss_layout_text( 'same', 'latest' ), $rp_plugins . '/same' );
symlink( ss_layout_text( 'a-theme', 'latest', 'themes' ), $rp_themes . '/a-theme' );

$rp_links = array(
	array( 'on-alpha', ss_layout_text( 'on-alpha', 'latest' ) ),
	array( 'same', ss_layout_text( 'same', 'latest' ) ),
);
$rp_left  = array(
	array(
		'name'   => 'on-alpha',
		'reason' => 'build_missing',
	),
);
for ( $rp_i = 0; $rp_i < 12; $rp_i++ ) {
	$rp_name    = sprintf( 'pkg-%02d', $rp_i );
	$rp_links[] = array( $rp_name, ss_layout_text( $rp_name, 'latest' ) );
	$rp_left[]  = array(
		'name'   => $rp_name,
		'reason' => 'build_missing',
	);
}
$rp_answer                           = ss_layout_live_answer( $rp_links, array( 'gone-to-folder' ) );
$rp_answer['tops']['themes']['dirs'] = array( 'a-theme' );
$rp_plugin_ops                       = array(
	ss_layout_op( 'gone-to-folder', 'link_to_folder', array( 'link', ss_layout_text( 'gone-to-folder', 'latest' ) ), array( 'dir', '' ) ),
);
$rp_theme_ops                        = array(
	ss_layout_op( 'a-theme', 'link_to_folder', array( 'link', ss_layout_text( 'a-theme', 'latest', 'themes' ) ), array( 'dir', '' ) ),
);
$rp_safety_line                      = 'A reset applies the default safety rules and keeps this sandbox\'s own connections.';
$rp_closed_line                      = 'A failed sync left this sandbox closed: this reset erases every connection and imports everything in full.';
$rp_first_sync                       = 'No earlier sync is recorded for plugins/, so this one still removes the plugins only this sandbox has: own-plugin.';

$rp_preview = Sync_Runner::reset_preview( $rp_answer );
ss_assert( is_array( $rp_preview ), 'a reset is previewed from live\'s answer and this sandbox\'s directories' );
ss_assert_same( array( 'dirs', 'fingerprint', 'counts', 'closed', 'first_sync', 'lines' ), array_keys( $rp_preview ), 'the preview holds the decisions per directory, a fingerprint, the counts, the closed state, the first-sync removals and the lines to print' );
ss_assert_same( Reset_Layout::DIRS, array_keys( $rp_preview['dirs'] ), 'plugins/ and themes/ are decided, and no other directory' );
ss_assert_same(
	array(
		'ops'         => $rp_plugin_ops,
		'left'        => $rp_left,
		'fingerprint' => Reset_Layout::fingerprint( $rp_plugin_ops ),
	),
	$rp_preview['dirs']['plugins'],
	'plugins/: the link live holds as a folder gives way, every link to a build this host lacks is left alone, and an equal link and a sandbox-only folder get no rule'
);
ss_assert_same(
	array(
		'ops'         => $rp_theme_ops,
		'left'        => array(),
		'fingerprint' => Reset_Layout::fingerprint( $rp_theme_ops ),
	),
	$rp_preview['dirs']['themes'],
	'themes/ is decided the same way'
);
ss_assert_same(
	array(
		'relinked'         => 0,
		'folders_to_links' => 0,
		'links_to_folders' => 2,
		'links_created'    => 0,
		'left'             => 13,
	),
	$rp_preview['counts'],
	'the counts cover both directories'
);
ss_assert_same( false, $rp_preview['closed'], 'this sandbox is not closed' );
ss_assert_same( array( $rp_first_sync ), $rp_preview['first_sync'], 'with no sync recorded yet, the preview names what a first sync removes, in the words of any full sync' );
ss_assert_same( Sync_Runner::first_sync_removal_lines( $rp_answer, array( 'plugins', 'themes' ) ), $rp_preview['first_sync'], 'they are the lines a full sync of both directories gets' );
ss_assert_same(
	array(
		'Reset: 2 links to folders, 13 left alone.',
		'Left alone, because this sandbox\'s host does not hold the build live uses: plugins/on-alpha, plugins/pkg-00, plugins/pkg-01, plugins/pkg-02, plugins/pkg-03, plugins/pkg-04, plugins/pkg-05, plugins/pkg-06, plugins/pkg-07, plugins/pkg-08 and 3 more.',
		$rp_safety_line,
	),
	$rp_preview['lines'],
	'the lines are the counts, one sentence for the thirteen entries left alone for one reason, each named with its directory, and what a reset does to safety rules and connections'
);
ss_assert( 1 === preg_match( '/^[0-9a-f]{64}\z/', $rp_preview['fingerprint'] ), 'the fingerprint is a SHA-256' );
ss_assert_same( $rp_preview, Sync_Runner::reset_preview( $rp_answer ), 'the same sandbox and the same answer give the same preview, fingerprint included' );
ss_assert_same( $rp_preview, Sync_Runner::reset_preview( json_decode( (string) wp_json_encode( $rp_answer ), true ) ), 'also once the answer travelled as JSON' );
ss_assert_same( array(), glob( WP_CONTENT_DIR . '/.sandbox-sync-links-*' ), 'a preview parks nothing' );

// What the fingerprint answers for.
unlink( $rp_plugins . '/gone-to-folder' );
symlink( ss_layout_text( 'gone-to-folder', 'alpha' ), $rp_plugins . '/gone-to-folder' );
$rp_repointed = Sync_Runner::reset_preview( $rp_answer );
ss_assert( $rp_preview['fingerprint'] !== $rp_repointed['fingerprint'] && $rp_preview['dirs']['plugins']['fingerprint'] !== $rp_repointed['dirs']['plugins']['fingerprint'], 'a sandbox link re-pointed since changes the fingerprint of its directory and of the preview' );
ss_assert_same( $rp_preview['dirs']['themes']['fingerprint'], $rp_repointed['dirs']['themes']['fingerprint'], 'and leaves the other directory\'s as it was' );
unlink( $rp_plugins . '/gone-to-folder' );
symlink( ss_layout_text( 'gone-to-folder', 'latest' ), $rp_plugins . '/gone-to-folder' );
ss_assert_same( $rp_preview['fingerprint'], Sync_Runner::reset_preview( $rp_answer )['fingerprint'], 'put back, the fingerprint is the first one again' );

$rp_swapped                                  = $rp_answer;
$rp_swapped['tops']['plugins']['dirs']       = array();
$rp_swapped['tops']['plugins']['links'][]    = 'gone-to-folder';
$rp_swapped['reset_layout']['plugins'][]     = array( 'gone-to-folder', ss_layout_text( 'gone-to-folder', 'latest' ) );
$rp_swapped_preview                          = Sync_Runner::reset_preview( $rp_swapped );
ss_assert_same( array(), $rp_swapped_preview['dirs']['plugins']['ops'], 'once live links the entry as the sandbox does, nothing is left to do for it' );
ss_assert( $rp_preview['fingerprint'] !== $rp_swapped_preview['fingerprint'], 'and an entry live changed since changes the fingerprint too' );

update_option( Sync_Runner::OPT_SYNCED_PLUGINS, array( 'gone-to-folder' ) );
update_option( Sync_Runner::OPT_SYNCED_THEMES, array() );
$rp_recorded = Sync_Runner::reset_preview( $rp_answer );
ss_assert_same( array(), $rp_recorded['first_sync'], 'once a sync is recorded, a reset removes no sandbox-only entry and the preview names none' );
ss_assert_same( $rp_preview['lines'], $rp_recorded['lines'], 'the lines are the same' );
ss_assert_same( $rp_preview['dirs'], $rp_recorded['dirs'], 'and so are the decisions' );
ss_assert( $rp_preview['fingerprint'] !== $rp_recorded['fingerprint'], 'the fingerprint answers for the first-sync removals as well: they are said before the start' );

update_option( Sync_Runner::OPT_LEFT_SWAPPED, ss_layout_closed_state() );
$rp_closed = Sync_Runner::reset_preview( $rp_answer );
ss_assert_same( true, $rp_closed['closed'], 'on a sandbox a failed sync left closed, the preview says so' );
ss_assert_same( $rp_closed_line, end( $rp_closed['lines'] ), 'its last line says that this reset erases every connection and imports everything in full' );
ss_assert( ! in_array( $rp_safety_line, $rp_closed['lines'], true ), 'in place of the line that says the connections are kept' );
ss_assert_same( array_slice( $rp_recorded['lines'], 0, 2 ), array_slice( $rp_closed['lines'], 0, 2 ), 'the counts and the entries left alone are said as on any sandbox' );
ss_assert( $rp_recorded['fingerprint'] !== $rp_closed['fingerprint'], 'and the fingerprint answers for the closed state' );
delete_option( Sync_Runner::OPT_LEFT_SWAPPED );
delete_option( Sync_Runner::OPT_SYNCED_PLUGINS );
delete_option( Sync_Runner::OPT_SYNCED_THEMES );

// No link to change: both sites hold own-plugin as a real folder, which the
// sync part of the reset still replaces with live's copy.
$rp_none = Sync_Runner::reset_preview( ss_layout_live_answer( array( array( 'same', ss_layout_text( 'same', 'latest' ) ) ), array( 'own-plugin' ) ) );
ss_assert_same( array( 'Reset: no plugin or theme link to change.', $rp_safety_line ), $rp_none['lines'], 'a sandbox whose links are like live\'s is told there is no link to change' );
ss_assert( false === strpos( $rp_none['lines'][0], 'nothing to change' ), 'it is not told that nothing changes in plugins or themes: a folder both sites hold is still replaced' );

// A connection set up on this sandbox that no earlier sync recorded is erased
// by a reset, as by any sync, whatever is ticked. The last line names it, in
// place of saying that the connections are kept.
update_option( 'jetpack_options', array( 'id' => 4242 ) );
update_option( 'jetpack_private_options', array( 'blog_token' => 'a.token.of.this.sandbox' ) );
ss_assert_same( 'erased_first_sync', Connections::decide_all( Sync_Runner::options_for_reset()['connections'], Connections::record(), Connections::current_values(), null )['jetpack'], 'a reset erases a connection of this sandbox that no earlier sync recorded' );
$rp_unrecorded = Sync_Runner::reset_preview( $rp_answer );
$rp_erase_line = 'This reset erases Jetpack: no earlier sync recorded it, so it could be live\'s. Set it up again after the reset, and later syncs keep it. The default safety rules apply, and the sandbox\'s own connections that an earlier sync recorded are kept.';
ss_assert_same( $rp_erase_line, end( $rp_unrecorded['lines'] ), 'the preview names the connection the reset erases, and why' );
ss_assert( ! in_array( $rp_safety_line, $rp_unrecorded['lines'], true ), 'and does not say that this sandbox\'s own connections are kept' );
ss_assert_same( array_slice( $rp_preview['lines'], 0, -1 ), array_slice( $rp_unrecorded['lines'], 0, -1 ), 'the counts and the entries left alone are said as before' );
ss_assert( $rp_preview['fingerprint'] !== $rp_unrecorded['fingerprint'], 'the fingerprint answers for the connections the preview says are erased: a start is refused when the line it was shown no longer holds' );
ss_assert_same( $rp_preview['dirs'], $rp_unrecorded['dirs'], 'the decisions for plugins/ and themes/ are the same' );
ss_assert_same( true, Sync_Runner::reset_line_warns( $rp_erase_line ), 'the command line prints that line as a warning' );
update_option( 'newspack_manager_api_key', 'a-key-of-this-sandbox' );
$rp_one_erased = $rp_unrecorded['fingerprint'];
$rp_unrecorded = Sync_Runner::reset_preview( $rp_answer );
ss_assert( $rp_one_erased !== $rp_unrecorded['fingerprint'], 'the fingerprint names the connections: a second one to erase changes it' );
ss_assert_same(
	'This reset erases Jetpack and Newspack Manager: no earlier sync recorded them, so they could be live\'s. Set them up again after the reset, and later syncs keep them. The default safety rules apply, and the sandbox\'s own connections that an earlier sync recorded are kept.',
	end( $rp_unrecorded['lines'] ),
	'two such connections are named in one sentence'
);
delete_option( 'newspack_manager_api_key' );
// Once a sync recorded the connection it is the sandbox's own, and is kept.
update_option(
	Connections::OPT_STATE,
	array(
		'_host'   => Connections::site_host(),
		'jetpack' => Connections::ERASED_FIRST_SYNC,
	)
);
$rp_recorded_connection = Sync_Runner::reset_preview( $rp_answer );
ss_assert_same( $rp_preview['lines'], $rp_recorded_connection['lines'], 'a connection an earlier sync recorded is not named: the preview says the connections are kept' );
ss_assert_same( $rp_preview['fingerprint'], $rp_recorded_connection['fingerprint'], 'and its fingerprint is the one of a sandbox with no connection to erase' );
// On a closed sandbox every connection is erased, and the line of the closed
// state says so: none is named beside it.
delete_option( Connections::OPT_STATE );
update_option( Sync_Runner::OPT_LEFT_SWAPPED, ss_layout_closed_state() );
$rp_closed_unrecorded = Sync_Runner::reset_preview( $rp_answer );
ss_assert_same( $rp_closed_line, end( $rp_closed_unrecorded['lines'] ), 'on a closed sandbox the last line is the one of the closed state' );
ss_assert( ! in_array( $rp_erase_line, $rp_closed_unrecorded['lines'], true ), 'and no connection is named apart' );
delete_option( Sync_Runner::OPT_LEFT_SWAPPED );
delete_option( 'jetpack_options' );
delete_option( 'jetpack_private_options' );
ss_assert_same( $rp_preview['lines'], Sync_Runner::reset_preview( $rp_answer )['lines'], 'a sandbox with no credentials for any connection is told its connections are kept, record or not' );

// A plugin and a theme of one name, both left alone.
symlink( ss_layout_text( 'on-alpha', 'alpha', 'themes' ), $rp_themes . '/on-alpha' );
$rp_twin                            = ss_layout_live_answer(
	array(
		array( 'on-alpha', ss_layout_text( 'on-alpha', 'latest' ) ),
		array( 'same', ss_layout_text( 'same', 'latest' ) ),
	),
	array( 'gone-to-folder' )
);
$rp_twin['tops']['themes']['dirs']  = array( 'a-theme' );
$rp_twin['tops']['themes']['links'] = array( 'on-alpha' );
$rp_twin['reset_layout']['themes']  = array( array( 'on-alpha', ss_layout_text( 'on-alpha', 'latest', 'themes' ) ) );
$rp_twin_preview                    = Sync_Runner::reset_preview( $rp_twin );
$rp_twin_left                       = array(
	array(
		'name'   => 'on-alpha',
		'reason' => 'build_missing',
	),
);
ss_assert_same(
	array(
		'Reset: 2 links to folders, 2 left alone.',
		'Left alone, because this sandbox\'s host does not hold the build live uses: plugins/on-alpha, themes/on-alpha.',
		$rp_safety_line,
	),
	is_array( $rp_twin_preview ) ? $rp_twin_preview['lines'] : null,
	'a plugin and a theme of one name that are both left alone are told apart by their directory, not named twice alike'
);
ss_assert_same( array( $rp_twin_left, $rp_twin_left ), is_array( $rp_twin_preview ) ? array( $rp_twin_preview['dirs']['plugins']['left'], $rp_twin_preview['dirs']['themes']['left'] ) : null, 'the decisions of each directory keep the bare name' );
unlink( $rp_themes . '/on-alpha' );
ss_assert_same( $rp_preview, Sync_Runner::reset_preview( $rp_answer ), 'without that theme link the preview is the first one again' );

// An answer a reset cannot use.
$rp_old = $rp_answer;
unset( $rp_old['reset_layout'] );
ss_assert_same( 'reset_needs_newer_live', ss_layout_code( Sync_Runner::reset_preview( $rp_old ) ), 'a live site that does not report its links gives no preview' );
$rp_other                            = $rp_answer;
$rp_other['reset_layout']['release'] = '0.0.1';
ss_assert_same( 'reset_release_differs', ss_layout_code( Sync_Runner::reset_preview( $rp_other ) ), 'nor does a live site on another release' );
$rp_bad                              = $rp_answer;
$rp_bad['reset_layout']['plugins'][] = array( 'not-in-tops', ss_layout_text( 'not-in-tops', 'latest' ) );
ss_assert_same( 'reset_layout_invalid', ss_layout_code( Sync_Runner::reset_preview( $rp_bad ) ), 'nor an answer whose links are not the ones live lists' );
ss_assert_same( 'http_request_failed', ss_layout_code( Sync_Runner::reset_preview( new WP_Error( 'http_request_failed', 'Live did not answer.' ) ) ), 'and a request that failed comes back as its own error' );

// With no answer handed in, live is asked.
Auth::save_connection( 'https://live.example', 'test-token' );
Auth::set_sandbox_flag( true );
$rp_asked = 0;
ss_layout_live_stub( $rp_answer, $rp_asked );
ss_assert_same( $rp_preview, Sync_Runner::reset_preview(), 'without an answer the preview asks live and decides from what it says' );
ss_assert_same( 1, $rp_asked, 'in one request to the plugins action' );
ss_layout_live_stub( new WP_Error( 'http_request_failed', 'Live did not answer.' ), $rp_asked );
ss_assert_same( 'http_request_failed', ss_layout_code( Sync_Runner::reset_preview() ), 'a live site that does not answer gives no preview' );

ss_test_section( 'Reset: starting a reset' );

// The page remembers the options of its last sync. One is started first, so
// that there is a record a reset could wrongly read or overwrite.
$rt_asked = 0;
ss_layout_live_stub( $rp_answer, $rt_asked );
$rt_page_options = array_merge(
	Sync_Runner::default_options(),
	array(
		'dirs'        => array( 'uploads' ),
		'safety'      => array( 'scrub_secrets' ),
		'connections' => array( 'jetpack' ),
	)
);
$rt_plain        = Sync_Runner::start_job(
	array_merge(
		$rt_page_options,
		array(
			'reset'          => true,
			'reset_expected' => array( 'plugins' => 'x' ),
			'reset_links'    => array( 'plugins' => array() ),
			'fingerprint'    => $rp_preview['fingerprint'],
		)
	),
	false,
	1,
	'page'
);
ss_assert( is_array( $rt_plain ), 'an ordinary sync starts' );
foreach ( array( 'reset', 'reset_expected', 'reset_links', 'reset_pending' ) as $rt_key ) {
	ss_assert( ! array_key_exists( $rt_key, $rt_plain ) && ! array_key_exists( $rt_key, (array) Job::get() ), "an ordinary job has no {$rt_key} key, whatever its start request posted" );
	ss_assert( ! array_key_exists( $rt_key, $rt_plain['options'] ), "nor is {$rt_key} one of its options" );
}
ss_assert( ! array_key_exists( 'fingerprint', $rt_plain['options'] ), 'a posted fingerprint is no option either' );
ss_assert_same( 0, $rt_asked, 'and an ordinary start never asks live where its links point' );
ss_assert( ! preg_grep( '/^Reset:/', array_column( $rt_plain['log'], 1 ) ), 'its log says nothing of a reset' );
ss_layout_forget_job( $rt_plain );
$rt_remembered = Remembered_Options::stored();
ss_assert( is_array( $rt_remembered ) && array( 'uploads' ) === $rt_remembered['dirs'] && array( 'jetpack' ) === $rt_remembered['connections'], 'the page remembers that sync\'s options' );

// A reset, started with everything a form could post.
$rt_posted = array(
	'fingerprint'        => $rp_preview['fingerprint'],
	'db'                 => false,
	'dirs'               => array( 'uploads' ),
	'incremental'        => false,
	'uploads_fast'       => false,
	'uploads_full_audit' => true,
	'uploads_adopt'      => true,
	'excluded_tables'    => array( 'posts' ),
	'schema_only_tables' => array( 'options' ),
	'safety'             => array(),
	'plugins'            => array( 'akismet' ),
	'uploads_scope'      => array( '2025' ),
	'config_constants'   => array( 'NEWSPACK_FOO' ),
	'connections'        => array(),
	'reset'              => false,
	'reset_expected'     => array( 'plugins' => 'x' ),
);
$rt_saves                        = new SS_Layout_Job_Saves();
$GLOBALS['ss_test_option_store'] = $rt_saves;
$rt_job                          = Sync_Runner::start_job( $rt_posted, false, 1, 'reset' );
unset( $GLOBALS['ss_test_option_store'] );
$rt_stored = Job::get();
ss_assert( is_array( $rt_job ), 'a reset starts while the sandbox is as the check found it' );
ss_assert_same( 1, $rt_asked, 'the start asks live once and decides again' );
ss_assert_same( Sync_Runner::options_for_reset(), is_array( $rt_job ) ? $rt_job['options'] : null, 'the job runs with the options of a reset, whatever the request posted' );
ss_assert_same( true, is_array( $rt_job ) && isset( $rt_job['reset'] ) ? $rt_job['reset'] : null, 'the job is marked as a reset' );
ss_assert_same(
	array(
		'plugins' => Reset_Layout::fingerprint( $rp_plugin_ops ),
		'themes'  => Reset_Layout::fingerprint( $rp_theme_ops ),
	),
	is_array( $rt_job ) && isset( $rt_job['reset_expected'] ) ? $rt_job['reset_expected'] : null,
	'and records, per directory, the fingerprint of what the start decided, for the plan to compare'
);
ss_assert( is_array( $rt_job ) && ! array_key_exists( 'reset_links', $rt_job ), 'nothing is planned or parked at the start' );
ss_assert( is_array( $rt_stored ) && ! empty( $rt_stored['reset'] ) && isset( $rt_stored['reset_expected'] ) && $rt_stored['reset_expected'] === $rt_job['reset_expected'], 'the stored job carries the marker and the fingerprints' );
// The start saves the job more than once. A request killed between two saves
// leaves the earlier one as the job the next worker runs.
$rt_unmarked = 0;
foreach ( $rt_saves->saves as $rt_save ) {
	if ( ! is_array( $rt_save ) || empty( $rt_save['reset'] ) || ! isset( $rt_save['reset_expected'] ) || ! is_array( $rt_job ) || $rt_save['reset_expected'] !== $rt_job['reset_expected'] ) {
		++$rt_unmarked;
	}
}
ss_assert( count( $rt_saves->saves ) >= 2, 'the start saves the job when it creates it and again once it is set up' );
ss_assert_same( 0, $rt_unmarked, 'every save holds the marker and the fingerprints, the first included: a start cut short leaves no reset stored as an ordinary sync' );
ss_assert( is_array( $rt_job ) && in_array( 'Reset: 2 links to folders, 13 left alone.', array_column( $rt_job['log'], 1 ), true ), 'the log says what the reset is about to change' );
ss_assert( is_array( $rt_job ) && 1 === preg_match( '/^Job [0-9a-f]+ created /', (string) $rt_job['log'][ count( $rt_job['log'] ) - 2 ][1] ) && 'Reset: 2 links to folders, 13 left alone.' === $rt_job['log'][ count( $rt_job['log'] ) - 1 ][1], 'right after the line that says the job was created' );
ss_assert_same( $rt_remembered, Remembered_Options::stored(), 'a reset leaves the options the page remembers as they were' );
ss_assert_same( array(), glob( WP_CONTENT_DIR . '/.sandbox-sync-links-*' ), 'and moves nothing at its start' );
ss_assert_same( 'link ' . ss_layout_text( 'gone-to-folder', 'latest' ), ss_layout_fs_at( $rp_plugins . '/gone-to-folder' ), 'the sandbox link is still in place' );
ss_layout_forget_job( $rt_job );

// The fingerprint binds the start to what the check showed.
$rt_refused = Sync_Runner::start_job( array( 'fingerprint' => str_repeat( 'a', 64 ) ), false, 1, 'reset' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $rt_refused ), 'a start with another fingerprint than the one the server now computes is refused' );
ss_assert_same( 'What a reset would change is different now. Check again.', is_wp_error( $rt_refused ) ? $rt_refused->get_error_message() : null, 'in the words the page shows' );
ss_assert_same( null, Job::get(), 'and creates no job' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Sync_Runner::start_job( array( 'fingerprint' => array( $rp_preview['fingerprint'] ) ), false, 1, 'reset' ) ), 'a fingerprint that is not a string is no match either' );
ss_assert_same( null, Job::get(), 'and starts nothing' );

unlink( $rp_plugins . '/gone-to-folder' );
symlink( ss_layout_text( 'gone-to-folder', 'alpha' ), $rp_plugins . '/gone-to-folder' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Sync_Runner::start_job( array( 'fingerprint' => $rp_preview['fingerprint'] ), false, 1, 'reset' ) ), 'a link re-pointed on the sandbox after the check stops the start' );
ss_assert_same( null, Job::get(), 'before a job exists' );
unlink( $rp_plugins . '/gone-to-folder' );
symlink( ss_layout_text( 'gone-to-folder', 'latest' ), $rp_plugins . '/gone-to-folder' );
// The fingerprint of the check covers themes/ as it covers plugins/.
unlink( $rp_themes . '/a-theme' );
symlink( ss_layout_text( 'a-theme', 'alpha', 'themes' ), $rp_themes . '/a-theme' );
ss_assert_same( $rp_preview['dirs']['plugins']['fingerprint'], Sync_Runner::reset_preview( $rp_answer )['dirs']['plugins']['fingerprint'], 'a theme link re-pointed on the sandbox after the check leaves what a reset does to plugins/ as it was' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Sync_Runner::start_job( array( 'fingerprint' => $rp_preview['fingerprint'] ), false, 1, 'reset' ) ), 'and stops the start all the same: the check answers for themes/ too' );
ss_assert_same( null, Job::get(), 'before a job exists, as for a plugin link' );
unlink( $rp_themes . '/a-theme' );
symlink( ss_layout_text( 'a-theme', 'latest', 'themes' ), $rp_themes . '/a-theme' );
ss_assert( is_array( Sync_Runner::reset_preview( $rp_answer ) ) && $rp_preview['fingerprint'] === Sync_Runner::reset_preview( $rp_answer )['fingerprint'], 'put back, the theme link gives the fingerprint of the check again' );

ss_layout_live_stub( $rp_swapped, $rt_asked );
ss_assert_same( 'reset_layout_changed', ss_layout_code( Sync_Runner::start_job( array( 'fingerprint' => $rp_preview['fingerprint'] ), false, 1, 'reset' ) ), 'and so does an entry live changed after the check' );
ss_assert_same( null, Job::get(), 'again before a job exists' );
ss_layout_live_stub( $rp_answer, $rt_asked );

// `wp sandbox-sync run --reset`, run through a stand-in for WP-CLI.
require_once __DIR__ . '/cli-stand-in.php';
require_once SANDBOX_SYNC_TEST_MU_DIR . '/class-cli.php';
$rt_cli_said = function ( array $printed, $kinds ) {
	$said = array();
	foreach ( $printed as $entry ) {
		if ( in_array( $entry[0], (array) $kinds, true ) ) {
			$said[] = $entry[1];
		}
	}
	return $said;
};
// The prompt waits, and a link of the sandbox is re-pointed meanwhile.
$rt_asked                             = 0;
$GLOBALS['ss_test_cli_on_confirm']    = function () use ( $rp_plugins ) {
	unlink( $rp_plugins . '/gone-to-folder' );
	symlink( ss_layout_text( 'gone-to-folder', 'alpha' ), $rp_plugins . '/gone-to-folder' );
};
list( $rt_cli_printed, $rt_cli_stopped ) = ss_test_cli_run(
	array(
		'reset'           => true,
		'skip-disk-check' => true,
	)
);
unlink( $rp_plugins . '/gone-to-folder' );
symlink( ss_layout_text( 'gone-to-folder', 'latest' ), $rp_plugins . '/gone-to-folder' );
$rt_cli_before = array_slice( $rt_cli_printed, 0, (int) array_search( 'confirm', array_column( $rt_cli_printed, 0 ), true ) );
ss_assert_same( $rp_preview['lines'], array_values( array_intersect( $rt_cli_said( $rt_cli_before, array( 'log', 'warning' ) ), $rp_preview['lines'] ) ), 'the command prints every line of the check before its prompt, in the order of the check' );
foreach ( $rp_preview['lines'] as $rt_cli_line ) {
	ss_assert( in_array( array( Sync_Runner::reset_line_warns( $rt_cli_line ) ? 'warning' : 'log', $rt_cli_line ), $rt_cli_before, true ), 'as a warning when it tells of something left alone or erased, and as a plain line otherwise: ' . $rt_cli_line );
}
ss_assert( in_array( array( 'log', Start_Confirmation::strings()['reset_intro'] ), $rt_cli_before, true ) && in_array( array( 'log', 'Disk space: not compared (--skip-disk-check).' ), $rt_cli_before, true ), 'then the introduction of a reset, after it said that free space is not compared' );
ss_assert_same( array( Start_Confirmation::strings()['outro'] ), $rt_cli_said( $rt_cli_printed, 'confirm' ), 'and asks once, with the question of any sync' );
ss_assert( $rt_cli_stopped && array( Sync_Runner::reset_error_text( new WP_Error( 'reset_layout_changed', 'What a reset would change is different now. Check again.' ) ) ) === $rt_cli_said( $rt_cli_printed, 'error' ), 'a link re-pointed while the prompt waits stops the command, with the error and its next step: the start was handed the fingerprint of the lines printed' );
ss_assert_same( null, Job::get(), 'and no job exists' );

// A dry run says what a reset would change, asks nothing and creates no job.
list( $rt_cli_printed, $rt_cli_stopped ) = ss_test_cli_run(
	array(
		'reset'           => true,
		'dry-run'         => true,
		'skip-disk-check' => true,
	)
);
ss_assert_same( $rp_preview['lines'], array_values( array_intersect( $rt_cli_said( $rt_cli_printed, array( 'log', 'warning' ) ), $rp_preview['lines'] ) ), 'a dry run of a reset prints the lines of the check' );
ss_assert( array() === $rt_cli_said( $rt_cli_printed, 'confirm' ) && null === Job::get(), 'it asks nothing and creates no job' );

// A flag a reset does not take stops the command before live is asked.
$rt_asked                                = 0;
list( $rt_cli_printed, $rt_cli_stopped ) = ss_test_cli_run(
	array(
		'reset'   => true,
		'plugins' => 'akismet',
	)
);
ss_assert( $rt_cli_stopped && 1 === count( $rt_cli_printed ) && 'error' === $rt_cli_printed[0][0] && 0 === strpos( $rt_cli_printed[0][1], '--reset cannot be combined with --plugins.' ) && 0 === $rt_asked, 'a flag a reset does not take stops the command with that error alone, before live is asked anything' );

// With --yes there is no prompt, and the reset starts from the lines printed.
list( $rt_cli_printed, $rt_cli_stopped ) = ss_test_cli_run(
	array(
		'reset'           => true,
		'yes'             => true,
		'skip-disk-check' => true,
	)
);
$rt_cli_job = Job::get();
ss_assert_same( array(), $rt_cli_said( $rt_cli_printed, 'confirm' ), 'with --yes the command asks nothing' );
ss_assert( is_array( $rt_cli_job ) && ! empty( $rt_cli_job['reset'] ) && Sync_Runner::options_for_reset() === array_diff_key( $rt_cli_job['options'], array( 'skip_disk_check' => true ) ) + array_intersect_key( Sync_Runner::options_for_reset(), array( 'skip_disk_check' => true ) ), 'and starts a job that is a reset, with the options of a reset' );
ss_assert( is_array( $rt_cli_job ) && in_array( Reset_Layout::describe( $rp_preview['counts'] ) . '.', array_column( $rt_cli_job['log'], 1 ), true ), 'whose log opens with the counts of the check' );
ss_layout_forget_job( $rt_cli_job );
$rt_asked = 0;

// A caller that made no check hands in no fingerprint: the start decides alone.
$rt_job = Sync_Runner::start_job( array(), false, 1, 'reset' );
ss_assert( is_array( $rt_job ) && ! empty( $rt_job['reset'] ), 'a reset started without a fingerprint starts from what the server decides' );
ss_assert_same( Sync_Runner::options_for_reset(), is_array( $rt_job ) ? $rt_job['options'] : null, 'with the same options' );
ss_layout_forget_job( $rt_job );

// Live cannot serve a reset.
ss_layout_live_stub( $rp_old, $rt_asked );
ss_assert_same( 'reset_needs_newer_live', ss_layout_code( Sync_Runner::start_job( array(), false, 1, 'reset' ) ), 'a live site that does not report its links refuses the start' );
ss_assert_same( null, Job::get(), 'and no job is created' );
ss_layout_live_stub( $rp_other, $rt_asked );
ss_assert_same( 'reset_release_differs', ss_layout_code( Sync_Runner::start_job( array(), false, 1, 'reset' ) ), 'so does a live site on another release' );
ss_layout_live_stub( new WP_Error( 'http_request_failed', 'Live did not answer.' ), $rt_asked );
ss_assert_same( 'http_request_failed', ss_layout_code( Sync_Runner::start_job( array(), false, 1, 'reset' ) ), 'and a live site that does not answer' );
ss_assert_same( null, Job::get(), 'none of them leaves a job' );
ss_assert_same( $rt_remembered, Remembered_Options::stored(), 'nor changes what the page remembers' );

// The guardrails of any sync come first.
ss_layout_live_stub( $rp_answer, $rt_asked );
$rt_asked = 0;
Auth::set_sandbox_flag( false );
ss_assert_same( 'not_a_sandbox', ss_layout_code( Sync_Runner::start_job( array(), false, 1, 'reset' ) ), 'a site that is not marked as a sandbox is not reset' );
ss_assert_same( 0, $rt_asked, 'and live is not asked for it' );
Auth::set_sandbox_flag( true );
$rt_running = Job::create( array( 'dirs' => array( 'uploads' ) ), 1, false );
Job::save( $rt_running );
ss_assert_same( 'job_running', ss_layout_code( Sync_Runner::start_job( array(), false, 1, 'reset' ) ), 'a reset does not start while a sync runs' );
ss_assert_same( 0, $rt_asked, 'and live is not asked then either' );
ss_layout_forget_job( $rt_running );

// What makes a job a reset is stored with it by Job::create().
$rt_made = Job::create(
	array( 'dirs' => array( 'uploads' ) ),
	1,
	false,
	array(
		'reset'          => true,
		'reset_expected' => array( 'plugins' => 'x' ),
		'status'         => Job::S_DONE,
		'options'        => array(),
	)
);
ss_assert_same( $rt_made, Job::get(), 'a job created with more fields is stored as it is returned' );
ss_assert( true === $rt_made['reset'] && array( 'plugins' => 'x' ) === $rt_made['reset_expected'], 'and carries those fields' );
ss_assert( Job::S_RUNNING === $rt_made['status'] && array( 'dirs' => array( 'uploads' ) ) === $rt_made['options'], 'none of them replaces a field every job has' );
ss_layout_forget_job( $rt_made );
$rt_made_plain = Job::create( array( 'dirs' => array( 'uploads' ) ), 1, false );
ss_assert_same( array_values( array_diff( array_keys( $rt_made ), array( 'reset', 'reset_expected' ) ) ), array_keys( $rt_made_plain ), 'a job created without more fields holds the fields every job has, in their order, and no other' );
ss_layout_forget_job( $rt_made_plain );

ss_test_section( 'Reset: a reset that starts over a sync that stopped' );

// A start takes over a job whose worker stopped, and puts that sync's
// directories back. The start has decided once by then, before the disk
// comparison. It decides again after the takeover, from live's same answer.

// A sync that swapped plugins/ by its contents had moved a folder only this
// sandbox has into its rollback copy. The check was made without that folder,
// and the takeover brings it back: with no sync recorded, a reset would now
// remove one more plugin than the check said.
$rt_asked     = 0;
$rt_abandoned = ss_layout_abandoned_sync(
	array(
		'content_swap' => true,
		'left'         => array(),
		'promoted'     => array(),
	)
);
mkdir( $rt_abandoned['working_dirs']['plugins']['backup'] . '/set-aside-plugin', 0755 );
$rt_refused = Sync_Runner::start_job( array( 'fingerprint' => $rp_preview['fingerprint'] ), false, 1, 'reset' );
$rt_stored  = Job::get();
ss_assert( is_dir( $rp_plugins . '/set-aside-plugin' ) && ! file_exists( $rt_abandoned['working_dirs']['plugins']['backup'] ), 'the start takes the stopped sync over and puts its folder back' );
ss_assert( is_array( $rt_stored ) && $rt_abandoned['id'] === $rt_stored['id'] && Job::S_FAILED === $rt_stored['status'], 'that sync is recorded as failed' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $rt_refused ), 'and the reset is refused: what it would do is no longer what the check showed' );
ss_assert_same( 'What a reset would change is different now. Check again.', is_wp_error( $rt_refused ) ? $rt_refused->get_error_message() : null, 'in the words that ask for a new check' );
ss_assert_same( 1, $rt_asked, 'live is asked once: the second decision reads the answer the first one got' );
$rt_again = Sync_Runner::reset_preview( $rp_answer );
ss_assert_same( array( 'No earlier sync is recorded for plugins/, so this one still removes the plugins only this sandbox has: own-plugin, set-aside-plugin.' ), is_array( $rt_again ) ? $rt_again['first_sync'] : null, 'a new check names the folder among what a reset removes' );
$rt_job = Sync_Runner::start_job( array( 'fingerprint' => is_array( $rt_again ) ? $rt_again['fingerprint'] : '' ), false, 1, 'reset' );
ss_assert( is_array( $rt_job ) && ! empty( $rt_job['reset'] ) && $rt_abandoned['id'] !== $rt_job['id'], 'and with its fingerprint the reset starts' );
ss_layout_forget_job( $rt_job );
ss_layout_forget_job( $rt_abandoned );
rmdir( $rp_plugins . '/set-aside-plugin' );
ss_assert_same( $rp_preview, Sync_Runner::reset_preview( $rp_answer ), 'without that folder the preview is the first one again' );

// A record of a directory renamed into place is put back by renaming its
// rollback copy over plugins/, links included. There a link pointed at another
// build than the one the first decision reads. The job records the fingerprint
// of the directory as the takeover left it, which is the one its plan step will find.
$rt_asked     = 0;
$rt_abandoned = ss_layout_abandoned_sync();
$rt_before    = $rt_abandoned['working_dirs']['plugins']['backup'];
mkdir( $rt_before . '/own-plugin', 0755 );
symlink( ss_layout_text( 'gone-to-folder', 'alpha' ), $rt_before . '/gone-to-folder' );
symlink( ss_layout_text( 'on-alpha', 'alpha' ), $rt_before . '/on-alpha' );
symlink( ss_layout_text( 'same', 'latest' ), $rt_before . '/same' );
$rt_restored_ops = array(
	ss_layout_op( 'gone-to-folder', 'link_to_folder', array( 'link', ss_layout_text( 'gone-to-folder', 'alpha' ) ), array( 'dir', '' ) ),
);
$rt_job          = Sync_Runner::start_job( array(), false, 1, 'reset' );
ss_assert_same( 'link ' . ss_layout_text( 'gone-to-folder', 'alpha' ), ss_layout_fs_at( $rp_plugins . '/gone-to-folder' ), 'the takeover puts plugins/ back with the link as it was before the stopped sync' );
ss_assert( is_array( $rt_job ) && ! empty( $rt_job['reset'] ) && $rt_abandoned['id'] !== $rt_job['id'], 'a reset started without a fingerprint starts over the stopped sync' );
ss_assert_same(
	array(
		'plugins' => Reset_Layout::fingerprint( $rt_restored_ops ),
		'themes'  => Reset_Layout::fingerprint( $rp_theme_ops ),
	),
	is_array( $rt_job ) && isset( $rt_job['reset_expected'] ) ? $rt_job['reset_expected'] : null,
	'and records the fingerprints of the directories as the takeover left them, not as they were before it'
);
ss_assert( Reset_Layout::fingerprint( $rt_restored_ops ) !== Reset_Layout::fingerprint( $rp_plugin_ops ), 'which differ from the ones decided before the takeover' );
ss_assert_same( 1, $rt_asked, 'live is asked once here too' );
ss_layout_forget_job( $rt_job );
ss_layout_forget_job( $rt_abandoned );

// With the fingerprint of a check made before the takeover, that start is refused.
$rt_abandoned = ss_layout_abandoned_sync();
$rt_before    = $rt_abandoned['working_dirs']['plugins']['backup'];
mkdir( $rt_before . '/own-plugin', 0755 );
symlink( ss_layout_text( 'gone-to-folder', 'latest' ), $rt_before . '/gone-to-folder' );
symlink( ss_layout_text( 'on-alpha', 'alpha' ), $rt_before . '/on-alpha' );
symlink( ss_layout_text( 'same', 'latest' ), $rt_before . '/same' );
$rt_checked = Sync_Runner::reset_preview( $rp_answer );
$rt_refused = Sync_Runner::start_job( array( 'fingerprint' => is_array( $rt_checked ) ? $rt_checked['fingerprint'] : '' ), false, 1, 'reset' );
ss_assert( is_array( $rt_checked ) && $rt_checked['dirs']['plugins']['fingerprint'] === Reset_Layout::fingerprint( $rt_restored_ops ), 'a check made while the stopped sync\'s directory is in place decides from that directory' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $rt_refused ), 'a start with that check\'s fingerprint is refused once the takeover put the earlier directory back' );
$rt_stored = Job::get();
ss_assert( is_array( $rt_stored ) && $rt_abandoned['id'] === $rt_stored['id'] && Job::S_FAILED === $rt_stored['status'], 'no job is created for it' );
ss_layout_forget_job( $rt_abandoned );
ss_assert_same( $rp_preview, Sync_Runner::reset_preview( $rp_answer ), 'plugins/ is as the first check found it again' );
ss_assert_same( array(), array_merge( glob( WP_CONTENT_DIR . '/.sandbox-sync-bak-*' ), glob( WP_CONTENT_DIR . '/.sandbox-sync-work/*' ) ), 'and no rollback copy is left of the stopped syncs' );
ss_assert_same( $rt_remembered, Remembered_Options::stored(), 'none of these starts changes what the page remembers' );

ss_test_section( 'Reset: a reset the disk comparison refuses' );

$rd_short = array(
	'status'       => 'short',
	'need'         => 99000,
	'headroom'     => 1000,
	'need_uploads' => null,
	'free_content' => 5000,
	'free_uploads' => 5000,
	'same_volume'  => true,
	'simulated'    => false,
);
$rd_need  = size_format( 99000, 1 );
$rd_free  = size_format( 5000, 1 );
ss_assert_same( 'Sync not started: the selected files need at least ' . $rd_need . ' free on this sandbox, and ' . $rd_free . ' is free. Free some space or select fewer files, then start again.', Disk_Space::refusal( $rd_short, 'admin' ), 'the refusal of an ordinary sync reads as before' );
// The whole sentence of each context, as it read before a reset existed.
$rd_ordinary_said = array(
	'admin'   => 'Sync not started: the selected files need at least ' . $rd_need . ' free on this sandbox, and ' . $rd_free . ' is free. Free some space or select fewer files, then start again.',
	'start'   => 'Sync not started: the selected files need at least ' . $rd_need . ' free on this sandbox, and ' . $rd_free . ' is free. Free some space or select fewer files, then start again.',
	'cli'     => 'Sync not started: the selected files need at least ' . $rd_need . ' free on this sandbox, and ' . $rd_free . ' is free. Free some space or select fewer files, then start again. To start anyway, run the command again with --skip-disk-check.',
	'dry-run' => 'A run with this selection would be refused: the selected files need at least ' . $rd_need . ' free on this sandbox, and ' . $rd_free . ' is free. Free some space or select fewer files, then start again. To start anyway, run the command again with --skip-disk-check.',
);
foreach ( $rd_ordinary_said as $rd_context => $rd_sentence ) {
	ss_assert_same( $rd_sentence, Disk_Space::refusal( $rd_short, $rd_context ), "an ordinary sync is refused in the same words as before, to the letter ({$rd_context})" );
	ss_assert_same( $rd_sentence, Disk_Space::refusal( $rd_short, $rd_context, false ), "also when the caller says it is no reset ({$rd_context})" );
}
foreach ( array( 'admin', 'start', 'cli', 'dry-run' ) as $rd_context ) {
	ss_assert_same( Disk_Space::refusal( $rd_short, $rd_context ), Disk_Space::refusal( $rd_short, $rd_context, false ), "and is the same when told it is no reset ({$rd_context})" );
	$rd_said = Disk_Space::refusal( $rd_short, $rd_context, true );
	ss_assert( false !== strpos( $rd_said, 'the reset' ), "a reset's refusal speaks of the reset ({$rd_context})" );
	ss_assert( false === strpos( $rd_said, 'select fewer files' ) && false === strpos( $rd_said, 'selected files' ) && false === strpos( $rd_said, 'Sync not started' ), "and of no selection: a reset has none to reduce ({$rd_context})" );
	ss_assert( false !== strpos( $rd_said, $rd_need ) && false !== strpos( $rd_said, $rd_free . ' is free' ), "it names the same need and free space ({$rd_context})" );
}
ss_assert_same( 'Reset not started: the reset needs at least ' . $rd_need . ' free on this sandbox, and ' . $rd_free . ' is free. Free some space, then start the reset again.', Disk_Space::refusal( $rd_short, 'admin', true ), 'the page is told the reset did not start, and how much it needs' );
ss_assert_same( Disk_Space::refusal( $rd_short, 'admin', true ), Disk_Space::refusal( $rd_short, 'start', true ), 'the start request says the same' );
ss_assert_same( Disk_Space::refusal( $rd_short, 'admin', true ) . ' To start anyway, run the command again with --skip-disk-check.', Disk_Space::refusal( $rd_short, 'cli', true ), 'the command line adds its override' );
ss_assert( 0 === strpos( Disk_Space::refusal( $rd_short, 'dry-run', true ), 'A reset would be refused: the reset needs ' ) && false !== strpos( Disk_Space::refusal( $rd_short, 'dry-run', true ), '--skip-disk-check' ), 'a dry run says what a reset would be told' );

// The start itself: live reports more code than the sandbox has room for.
$rd_live = sys_get_temp_dir() . '/ss-reset-disk-live-' . bin2hex( random_bytes( 4 ) );
mkdir( $rd_live . '/plugins/heavy', 0755, true );
file_put_contents( $rd_live . '/plugins/heavy/heavy.php', str_repeat( 'x', 3 * 1048576 ) );
$rd_asked                       = 0;
$rd_sizes                       = 0;
$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( $rd_live, &$rd_sizes ) {
	++$rd_sizes;
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode( Disk_Space::live_sizes( Disk_Space::clean_request( json_decode( $args['body'], true ) ), microtime( true ) + 60, null, $rd_live, null ) ),
	);
};
$GLOBALS['ss_test_capacity']    = 1048576;
ss_layout_live_stub( $rp_answer, $rd_asked );

// What a reset would change is decided before anything is measured: a start
// that cannot go ahead for that reason says so, on a full disk too.
ss_assert_same( 'reset_layout_changed', ss_layout_code( Sync_Runner::start_job( array( 'fingerprint' => str_repeat( 'a', 64 ) ), false, 1, 'reset' ) ), 'on a sandbox too full for a reset, a start with another fingerprint than the server computes is told to check again' );
ss_layout_live_stub( $rp_old, $rd_asked );
ss_assert_same( 'reset_needs_newer_live', ss_layout_code( Sync_Runner::start_job( array( 'fingerprint' => $rp_preview['fingerprint'] ), false, 1, 'reset' ) ), 'and a live site that does not report its links is named as the reason' );
ss_assert_same( 0, $rd_sizes, 'live is not asked to count anything for either start' );
ss_assert_same( null, Job::get(), 'and neither creates a job' );
ss_layout_live_stub( $rp_answer, $rd_asked );

$rd_refused = Sync_Runner::start_job( array( 'fingerprint' => $rp_preview['fingerprint'] ), false, 1, 'reset' );
ss_assert_same( 'disk_space_short', ss_layout_code( $rd_refused ), 'a reset that does not fit is refused at the start, like any sync' );
ss_assert( $rd_sizes > 0, 'after live counted what a reset copies' );
ss_assert( is_wp_error( $rd_refused ) && 0 === strpos( $rd_refused->get_error_message(), 'Reset not started: the reset needs ' ), 'in the words of a reset' );
ss_assert( is_wp_error( $rd_refused ) && is_array( $rd_refused->get_error_data() ) && 'short' === $rd_refused->get_error_data()['status'], 'with the comparison as its data, as for any sync' );
ss_assert_same( null, Job::get(), 'and no job is created' );

// What is measured is what a reset copies, not what the request selects. A
// request that selects nothing would fit on any disk as an ordinary sync.
$rd_nothing = array(
	'fingerprint' => $rp_preview['fingerprint'],
	'db'          => false,
	'dirs'        => array(),
	'plugins'     => array(),
);
ss_assert_same( 'nothing_selected', ss_layout_code( Sync_Runner::start_job( $rd_nothing, false, 1, 'page' ) ), 'an ordinary sync of an empty selection is not refused for space' );
$rd_refused_nothing = Sync_Runner::start_job( $rd_nothing, false, 1, 'reset' );
ss_assert_same( 'disk_space_short', ss_layout_code( $rd_refused_nothing ), 'a reset whose request selects nothing is refused for space all the same' );
ss_assert( is_wp_error( $rd_refused_nothing ) && is_wp_error( $rd_refused ) && $rd_refused->get_error_message() === $rd_refused_nothing->get_error_message(), 'with the need of a whole reset' );
ss_assert_same( null, Job::get(), 'and no job is created for it' );

$rd_ordinary = Sync_Runner::start_job( Sync_Runner::options_for_reset(), false, 1, 'page' );
ss_assert( is_wp_error( $rd_ordinary ) && 0 === strpos( $rd_ordinary->get_error_message(), 'Sync not started: the selected files need ' ), 'an ordinary sync of the same selection is refused in its own words' );
ss_assert_same( $rt_remembered, Remembered_Options::stored(), 'a refused start changes nothing the page remembers' );

$rd_job = Sync_Runner::start_job(
	array(
		'fingerprint'     => $rp_preview['fingerprint'],
		'skip_disk_check' => true,
	),
	false,
	1,
	'reset'
);
ss_assert( is_array( $rd_job ) && ! empty( $rd_job['reset'] ), 'told to start anyway, the reset starts' );
ss_assert_same( Sync_Runner::options_for_reset(), is_array( $rd_job ) ? $rd_job['options'] : null, 'and the choice is no option of the job' );
ss_layout_forget_job( $rd_job );

unset( $GLOBALS['ss_test_capacity'], $GLOBALS['ss_test_remote_post'], $GLOBALS['ss_test_remote_get'] );
ss_test_rmrf( $rd_live );
ss_test_rmrf( $rp_plugins );
ss_test_rmrf( $rp_themes );
Auth::disconnect();
ss_test_reset_options();
ss_assert( ! file_exists( $rd_live ) && ! file_exists( $rp_plugins ) && ! file_exists( $rp_themes ), 'the reset start fixtures are removed' );

// -- The engine in the runner ---------------------------------------------------------

/**
 * A private static of the runner, made callable.
 *
 * @param string $name Method name.
 * @return ReflectionMethod
 */
function ss_layout_runner( $name ) {
	$method = new ReflectionMethod( Sync_Runner::class, $name );
	if ( PHP_VERSION_ID < 80100 ) {
		$method->setAccessible( true );
	}
	return $method;
}

/**
 * Stands in for live while a job runs: answers the `plugins` action with
 * $answer, counting how often it was asked, and `files_manifest` with the
 * hashed walk of $tree/<dir>.
 *
 * @param array|WP_Error $answer Live's answer to `plugins`, or the error the request ends in.
 * @param string         $tree   Directory that holds live's plugins/ and themes/.
 * @param int            $asked  Counter, raised by each request to the `plugins` action.
 * @return void
 */
function ss_layout_engine_live( $answer, $tree, &$asked ) {
	$GLOBALS['ss_test_remote_get'] = function ( $url, $args = array() ) use ( $answer, $tree, &$asked ) {
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$action = isset( $query['sandbox_sync'] ) ? $query['sandbox_sync'] : '';
		if ( 'plugins' === $action ) {
			++$asked;
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $answer ),
			);
		}
		if ( 'files_manifest' === $action ) {
			$handle = fopen( $args['filename'], 'wb' );
			foreach ( Files::walk( $tree . '/' . $query['dir'], true ) as $file ) {
				fwrite( $handle, wp_json_encode( $file ) . "\n" );
			}
			fclose( $handle );
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		}
		return array(
			'response' => array( 'code' => 500 ),
			'body'     => '{"error":"unexpected"}',
		);
	};
}

/**
 * Plans plugins/ of a reset the way the plan step does, with the runner's own
 * functions, on the fixture sandbox of ss_layout_fs_seed(): the plan of the
 * ordinary sync, the reset's edit of it, the stage, what the sync keeps, and
 * the journal with its parked links. Live delivers one file for each folder
 * its answer lists, and the transfer steps are stood in for by copying those
 * files into the stage.
 *
 * The job is stored and holds the slice lock, as inside a worker.
 *
 * @param string $root   Directory to build the sandbox in.
 * @param array  $answer Live's answer to the `plugins` action.
 * @param array  $how    'ops' => the operations the start decided (their fingerprint is what the
 *                       job expects), 'expected' => another fingerprint for the job to expect,
 *                       'seed' => callable run on $root once the fixture is built, 'delivers' =>
 *                       more top-level names live's manifest holds files under, 'staged' => false
 *                       for a directory with nothing to fetch, which keeps no stage,
 *                       'before_settle' => callable run on what this returns so far, right
 *                       before the operations are settled, 'saves' => stand-in for the options
 *                       table while they are settled (ss_layout_engine_saves()), 'slashed' => true
 *                       for a wp-content path written with a slash at its end.
 * @return array What each function returned, the job, and the paths: see the body.
 */
function ss_layout_engine_plan( $root, array $answer, array $how = array() ) {
	ss_layout_fs_seed( $root );
	if ( isset( $how['seed'] ) ) {
		call_user_func( $how['seed'], $root );
	}
	$content = $root . '/htdocs/wp-content' . ( empty( $how['slashed'] ) ? '' : '/' );
	$plugins = $content . '/plugins';
	$live    = $root . '/live';
	mkdir( $live . '/plugins', 0755, true );
	foreach ( array_merge( $answer['tops']['plugins']['dirs'], isset( $how['delivers'] ) ? $how['delivers'] : array() ) as $name ) {
		mkdir( $live . '/plugins/' . $name, 0755 );
		file_put_contents( $live . '/plugins/' . $name . '/' . $name . '.php', 'live\'s ' . $name );
	}
	update_option( Sync_Runner::OPT_SYNCED_PLUGINS, array( 'akismet' ) );

	$job = Job::create(
		Sync_Runner::options_for_reset(),
		1,
		false,
		array(
			'reset'          => true,
			'reset_expected' => array(
				'plugins' => isset( $how['expected'] ) ? $how['expected'] : Reset_Layout::fingerprint( isset( $how['ops'] ) ? $how['ops'] : array() ),
				'themes'  => Reset_Layout::fingerprint( array() ),
			),
		)
	);
	Job::acquire_slice_lock( $job['id'] );
	$run = array(
		'root'     => $root,
		'content'  => $content,
		'plugins'  => $plugins,
		'live'     => $live,
		'seeded'   => ss_layout_fs_listing( $plugins ),
		'stage'    => $content . '/.sandbox-sync-stage-' . $job['id'] . '-plugins',
		'backup'   => $content . '/.sandbox-sync-bak-' . $job['id'] . '-plugins',
		'manifest' => $root . '/manifest-plugins.ndjson',
		'sides'    => Reset_Layout::side_paths( $content, $job['id'], 'plugins' ),
		'work'     => WP_CONTENT_DIR . '/.sandbox-sync-work/' . $job['id'],
	);

	$run['plan']   = ss_layout_runner( 'plan_set_aside' )->invokeArgs( null, array( &$job, 'plugins', $plugins, $answer['tops']['plugins']['links'] ) );
	$run['edited'] = ss_layout_runner( 'plan_reset_layout' )->invokeArgs( null, array( &$job, 'plugins', $plugins, $run['plan'], $answer ) );
	$run['job']    = $job;
	if ( is_wp_error( $run['edited'] ) ) {
		return $run;
	}
	$run['protected'] = ss_layout_runner( 'protected_symlinks' )->invoke( null, $job, 'plugins', $plugins );

	if ( ! isset( $how['staged'] ) || $how['staged'] ) {
		mkdir( $run['stage'], 0755 );
		$clone_state = null;
		ss_layout_runner( 'clone_tree_for_stage' )->invokeArgs( null, array( $plugins, $run['stage'], &$job, &$clone_state, $job['staged_plugins'] ) );
		$job['working_dirs']['plugins'] = array(
			'target'     => $plugins,
			'stage'      => $run['stage'],
			'backup'     => $run['backup'],
			'activated'  => false,
			'had_target' => true,
		);
		mkdir( $run['work'], 0700, true );
	}

	$handle = fopen( $run['manifest'], 'wb' );
	foreach ( Files::walk( $live . '/plugins', true ) as $file ) {
		fwrite( $handle, wp_json_encode( $file ) . "\n" );
	}
	fclose( $handle );
	$run['kept']    = ss_layout_runner( 'plan_kept_entries' )->invokeArgs( null, array( &$job, 'plugins', $run['manifest'], $run['edited'] ) );
	$run['logged']  = count( $job['log'] );
	$run['job']     = $job;
	if ( isset( $how['before_settle'] ) ) {
		call_user_func( $how['before_settle'], $run );
	}
	if ( isset( $how['saves'] ) ) {
		$GLOBALS['ss_test_option_store'] = $how['saves'];
	}
	try {
		$run['settled'] = ss_layout_runner( 'settle_reset_layout' )->invokeArgs( null, array( &$job, 'plugins', $run['manifest'] ) );
	} finally {
		unset( $GLOBALS['ss_test_option_store'] );
	}
	$run['job'] = $job;
	if ( is_wp_error( $run['settled'] ) || empty( $job['working_dirs']['plugins'] ) ) {
		return $run;
	}

	// What the transfer steps do: live's files land in the stage.
	foreach ( Files::walk( $live . '/plugins' ) as $file ) {
		$staged = $run['stage'] . '/' . $file['p'];
		if ( ! is_dir( dirname( $staged ) ) ) {
			mkdir( dirname( $staged ), 0755, true );
		}
		if ( file_exists( $staged ) ) {
			unlink( $staged );
		}
		Files::copy_preserving_metadata( $live . '/plugins/' . $file['p'], $staged );
	}
	return $run;
}

/**
 * Ends a run of ss_layout_engine_plan(): releases the lock, and removes the
 * job, its working files and the sandbox.
 *
 * @param array $run What ss_layout_engine_plan() returned.
 * @return void
 */
function ss_layout_engine_end( array $run ) {
	Job::release_slice_lock();
	ss_layout_forget_job( $run['job'] );
	ss_test_rmrf( $run['work'] );
	if ( is_dir( $run['content'] ) ) {
		chmod( $run['content'], 0755 );
	}
	ss_test_rmrf( $run['root'] );
	delete_option( Sync_Runner::OPT_SYNCED_PLUGINS );
}

/**
 * The messages a job logged from one entry of its log on.
 *
 * @param array $job  Job.
 * @param int   $from Index of the first entry to return.
 * @return string[]
 */
function ss_layout_engine_logged( $job, $from = 0 ) {
	return array_slice( array_column( $job['log'], 1 ), $from );
}

/**
 * Stands in for the options table while a step of a reset runs, and notes at
 * each save of the job what a worker killed right after it would leave: the
 * state of the journal of plugins/ in the saved record, and what plugins/ and
 * both side directories hold on disk at that moment.
 *
 * @param string $plugins The plugins/ directory of the sandbox.
 * @return SS_Layout_Job_Saves Its $seen holds, per save, [ 'state' => string|null, 'plugins' =>
 *                             listing, 'new' => listing|null, 'old' => listing|null ]: the
 *                             state is null while the record holds no journal, and a side
 *                             directory is null while it does not exist.
 */
function ss_layout_engine_saves( $plugins ) {
	$saves        = new SS_Layout_Job_Saves();
	$saves->watch = function ( $saved ) use ( $plugins ) {
		$journal = is_array( $saved ) && isset( $saved['reset_links']['plugins'] ) ? $saved['reset_links']['plugins'] : null;
		return array(
			'state'   => null === $journal ? null : $journal['state'],
			'plugins' => ss_layout_fs_listing( $plugins ),
			'new'     => null === $journal ? null : ss_layout_fs_listing( $journal['new'] ),
			'old'     => null === $journal ? null : ss_layout_fs_listing( $journal['old'] ),
		);
	};
	return $saves;
}

/**
 * The first save a stand-in noted with the journal of plugins/ in one state.
 *
 * @param SS_Layout_Job_Saves $saves What ss_layout_engine_saves() returned.
 * @param string              $state Journal state.
 * @return array|null What was noted at that save; null when no save held the state.
 */
function ss_layout_engine_first_save( SS_Layout_Job_Saves $saves, $state ) {
	foreach ( $saves->seen as $seen ) {
		if ( $state === $seen['state'] ) {
			return $seen;
		}
	}
	return null;
}

/**
 * Stands in for live with one answer per request to the `plugins` action, in
 * the order given. The last answer is also given to every later request.
 *
 * @param array $answers Each one live's answer, an HTTP status live answers with in place of
 *                       it, or the error the request ends in.
 * @param int   $asked   Counter, raised by each request to the action.
 * @return void
 */
function ss_layout_live_sequence( array $answers, &$asked ) {
	$GLOBALS['ss_test_remote_get'] = function () use ( $answers, &$asked ) {
		$answer = $answers[ min( $asked, count( $answers ) - 1 ) ];
		++$asked;
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( is_int( $answer ) ) {
			return array(
				'response' => array( 'code' => $answer ),
				'body'     => '{"error":"Live cannot answer now."}',
			);
		}
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( $answer ),
		);
	};
}

/**
 * A reset job as its plan step leaves it for plugins/ before live's manifest
 * is in, with no operation and many entries left alone: the same number for
 * every reason there is. It is not stored and has no id.
 *
 * @param string $target     The plugins/ directory the job plans.
 * @param int    $per_reason Entries left alone for each reason.
 * @return array The job.
 */
function ss_layout_engine_left_job( $target, $per_reason ) {
	$left = array();
	foreach ( array_keys( Reset_Layout::LEFT_SENTENCES ) as $reason ) {
		for ( $i = 0; $i < $per_reason; $i++ ) {
			$left[] = array(
				'name'   => 'entry-' . count( $left ),
				'reason' => $reason,
			);
		}
	}
	return array(
		'id'             => '',
		'log'            => array(),
		'reset'          => true,
		'reset_pending'  => array(
			'plugins' => array(
				'target' => $target,
				'ops'    => array(),
				'left'   => $left,
			),
		),
		'staged_plugins' => array(),
	);
}

ss_test_reset_options();
Auth::save_connection( 'https://live.example', 'test-token' );
Auth::set_sandbox_flag( true );

$re_root         = sys_get_temp_dir() . '/ss-reset-engine-' . bin2hex( random_bytes( 4 ) );
$re_plan         = ss_layout_runner( 'plan_reset_layout' );
$re_settle       = ss_layout_runner( 'settle_reset_layout' );
$re_apply        = ss_layout_runner( 'apply_reset_links' );
$re_undo_links   = ss_layout_runner( 'rollback_reset_links' );
$re_finalize     = ss_layout_runner( 'finalize_reset_links' );
$re_abandoned    = ss_layout_runner( 'undo_abandoned_reset' );
$re_activate     = ss_layout_runner( 'step_dir_activate' );
$re_rollback     = ss_layout_runner( 'rollback_file_dirs' );
$re_scope        = ss_layout_runner( 'file_in_scope' );
$re_is_root      = function_exists( 'posix_geteuid' ) && 0 === posix_geteuid();
$re_side_glob    = '/.sandbox-sync-links-*';
$re_text_latest  = function ( $slug ) {
	return 'link ' . ss_layout_text( $slug, 'latest' );
};
$re_text_alpha   = function ( $slug ) {
	return 'link ' . ss_layout_text( $slug, 'alpha' );
};

// Live differs from the fixture sandbox by an entry for every rule.
$re_all_answer = ss_layout_live_answer(
	array(
		array( '2024', ss_layout_text( '2024', 'latest' ) ),
		array( 'folder-here', ss_layout_text( 'folder-here', 'alpha' ) ),
		array( 'newcomer', ss_layout_text( 'newcomer', 'alpha' ) ),
		array( 're-pointed', ss_layout_text( 're-pointed', 'alpha' ) ),
		array( 'with-backup', ss_layout_text( 'with-backup', 'latest' ) ),
	),
	array( 'akismet', 'to-folder' )
);
$re_all_ops    = array(
	ss_layout_op( '2024', 'relink', array( 'link', ss_layout_text( '2024', 'alpha' ) ), array( 'link', ss_layout_text( '2024', 'latest' ) ) ),
	ss_layout_op( 'folder-here', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'folder-here', 'alpha' ) ) ),
	ss_layout_op( 'newcomer', 'create_link', array( 'none', '' ), array( 'link', ss_layout_text( 'newcomer', 'alpha' ) ) ),
	ss_layout_op( 're-pointed', 'relink', array( 'link', ss_layout_text( 're-pointed', 'latest' ) ), array( 'link', ss_layout_text( 're-pointed', 'alpha' ) ) ),
	ss_layout_op( 'to-folder', 'link_to_folder', array( 'link', ss_layout_text( 'to-folder', 'latest' ) ), array( 'dir', '' ) ),
	ss_layout_op( 'with-backup', 'folder_to_link', array( 'dir', '' ), array( 'link', ss_layout_text( 'with-backup', 'latest' ) ) ),
	ss_layout_op( 'with-backup--symlink', 'remove_backup', array( 'link', ss_layout_text( 'with-backup', 'alpha' ) ), array( 'none', '' ), 'with-backup' ),
);

// Live differs by two links only, and delivers every folder the sandbox has:
// a directory whose files may all match already.
$re_links_answer = ss_layout_live_answer(
	array(
		array( '2024', ss_layout_text( '2024', 'latest' ) ),
		array( 're-pointed', ss_layout_text( 're-pointed', 'alpha' ) ),
		array( 'to-folder', ss_layout_text( 'to-folder', 'latest' ) ),
	),
	array( 'akismet', 'folder-here', 'with-backup' )
);
$re_links_ops    = array(
	ss_layout_op( '2024', 'relink', array( 'link', ss_layout_text( '2024', 'alpha' ) ), array( 'link', ss_layout_text( '2024', 'latest' ) ) ),
	ss_layout_op( 're-pointed', 'relink', array( 'link', ss_layout_text( 're-pointed', 'latest' ) ), array( 'link', ss_layout_text( 're-pointed', 'alpha' ) ) ),
);

ss_test_section( 'Reset engine: the plan of a directory under a reset' );

$re_asked = 0;
ss_layout_engine_live( $re_all_answer, $re_root . '/live', $re_asked );
$re_saves = ss_layout_engine_saves( $re_root . '/htdocs/wp-content/plugins' );
$re_run   = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'   => $re_all_ops,
		'saves' => $re_saves,
	)
);
$re_job   = $re_run['job'];

ss_assert_same( array( '2024', 'akismet', 'dev-link', 're-pointed', 'to-folder', 'with-backup--symlink' ), $re_run['plan']['staged_tops'], 'an ordinary sync would stage every link of the sandbox as a stand-in, with the folder live delivers' );
ss_assert_same( array( 'folder-here', 'with-backup' ), $re_run['plan']['set_aside'], 'and set aside both folders live runs as links, to keep them' );
ss_assert( ! is_wp_error( $re_run['edited'] ), 'the plan of a reset is decided from live\'s answer and the directory' );
ss_assert_same( Reset_Layout::edit_plan( $re_run['plan'], $re_all_ops ), $re_run['edited'], 'the reset hands back the plan of the ordinary sync, edited for its operations' );
ss_assert_same( array( 'akismet', 'dev-link' ), $re_run['edited']['staged_tops'], 'no entry with an operation is staged: only the folder live delivers and the link a reset does not handle' );
ss_assert_same( array( 'akismet' ), $re_run['edited']['candidates'], 'a folder that becomes a link is no candidate to keep' );
ss_assert_same( array(), $re_run['edited']['set_aside'], 'and is not set aside' );
ss_assert_same( array( '2024', 'dev-link', 're-pointed', 'with-backup--symlink' ), $re_run['edited']['local_links'], 'the link that gives way to live\'s folder no longer counts as a sandbox link' );
ss_assert_same( array( 'akismet', 'folder-here', 'with-backup' ), $re_run['edited']['planned'], 'the folders still count as entries that existed at the plan' );
ss_assert_same( array( 'akismet', 'dev-link' ), $re_job['staged_plugins'], 'the job stages what the edited plan stages' );
ss_assert_same( array( 'dev-link' ), $re_run['protected'], 'so the only link the sync must not cross is the one a reset leaves alone' );
ss_assert( true === $re_scope->invoke( null, array( 'p' => 'to-folder/to-folder.php' ), 'plugins', $re_job, $re_run['protected'] ), 'live\'s files under the name of the link that gives way are in scope' );
ss_assert( false === $re_scope->invoke( null, array( 'p' => 'to-folder/to-folder.php' ), 'plugins', $re_job, Files::symlink_paths( $re_run['plugins'] ) ), 'where an ordinary sync leaves them behind the link' );

ss_assert_same( array(), $re_run['kept'], 'the sync keeps no entry here: both folders live runs as links are to become links' );
ss_assert( ! in_array( 'folder-here', $re_job['kept_plugins'], true ) && ! in_array( 'with-backup', $re_job['kept_plugins'], true ), 'a folder that becomes a link is not kept' );
ss_assert( ! in_array( 'folder-here', $re_job['in_place_plugins'], true ) && ! in_array( 'with-backup', $re_job['in_place_plugins'], true ), 'nor left where it is by the content swap' );
ss_assert_same( array( 'akismet', 'to-folder' ), $re_job['synced_plugins_next'], 'the record to store holds the folder live delivers in place of the link, and no folder that became a link' );

ss_assert_same( true, $re_run['settled'], 'live\'s manifest agrees with the operations' );
ss_assert_same( Reset_Layout::new_journal( $re_run['plugins'], $re_run['sides'], $re_all_ops, array() ), isset( $re_job['reset_links']['plugins'] ) ? $re_job['reset_links']['plugins'] : null, 'the job holds the journal of the directory: planned, with the directory, its side directories and every operation' );
ss_assert( ! array_key_exists( 'reset_pending', $re_job ), 'what the plan held until live\'s manifest was in is dropped' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && isset( $re_stored['reset_links']['plugins']['state'] ) && 'planned' === $re_stored['reset_links']['plugins']['state'], 'the journal is stored with the job before anything is parked' );
$re_first_planned = ss_layout_engine_first_save( $re_saves, 'planned' );
ss_assert( null !== $re_first_planned && null === $re_first_planned['new'] && null === $re_first_planned['old'], 'the save comes first: when the job is first saved with the journal, neither side directory exists' );
ss_assert_same(
	array(
		'counts' => array(
			'relinked'         => 2,
			'folders_to_links' => 2,
			'links_to_folders' => 1,
			'links_created'    => 1,
			'left'             => 0,
		),
		'left'   => array(),
	),
	isset( $re_job['reset_decided']['plugins'] ) ? $re_job['reset_decided']['plugins'] : null,
	'the job holds the counts of the directory and the entries left alone, for its report'
);
$re_parked = ss_layout_fs_snapshot( Reset_Layout::new_journal( $re_run['plugins'], $re_run['sides'], $re_all_ops, array() ) );
ss_assert_same( $re_run['seeded'], $re_parked['target'], 'planning moves nothing in the directory' );
ss_assert_same(
	array(
		'2024'        => $re_text_latest( '2024' ),
		'folder-here' => $re_text_alpha( 'folder-here' ),
		'newcomer'    => $re_text_alpha( 'newcomer' ),
		're-pointed'  => $re_text_alpha( 're-pointed' ),
		'with-backup' => $re_text_latest( 'with-backup' ),
	),
	$re_parked['new'],
	'the link each entry gets is parked beside the directory'
);
ss_assert_same(
	array(
		'2024'       => $re_text_alpha( '2024' ),
		're-pointed' => $re_text_latest( 're-pointed' ),
	),
	$re_parked['old'],
	'with a spare of each link that is re-pointed'
);
clearstatcache( true );
ss_assert( is_dir( $re_run['sides']['new'] . '/2024' ) && is_file( $re_run['sides']['new'] . '/folder-here/folder-here.php' ), 'a parked link resolves to its build' );
ss_assert( is_dir( $re_run['stage'] . '/akismet' ) && is_link( $re_run['stage'] . '/dev-link' ) && is_file( $re_run['stage'] . '/to-folder/to-folder.php' ), 'the stage holds the folders live delivers and the stand-in of the link left alone' );
ss_assert( ! file_exists( $re_run['stage'] . '/2024' ) && ! is_link( $re_run['stage'] . '/2024' ) && ! is_link( $re_run['stage'] . '/re-pointed' ) && ! is_link( $re_run['stage'] . '/with-backup--symlink' ) && ! file_exists( $re_run['stage'] . '/folder-here' ), 'and no stand-in for an entry with an operation' );
$re_plan_log = ss_layout_engine_logged( $re_job, $re_run['logged'] );
ss_assert( count( $re_plan_log ) >= 1 && count( $re_plan_log ) <= 5, 'the plan logs a handful of grouped lines for the directory, not one per entry' );
ss_assert_same( 'Reset of plugins/: 2 re-pointed, 2 folders to links, 1 link to folder, 1 link created.', isset( $re_plan_log[0] ) ? $re_plan_log[0] : null, 'first the counts' );
$re_plan_names = isset( $re_plan_log[1] ) ? $re_plan_log[1] : '';
ss_assert( false !== strpos( $re_plan_names, 'folder-here' ) && false !== strpos( $re_plan_names, 'newcomer' ) && false !== strpos( $re_plan_names, 'to-folder' ) && false !== strpos( $re_plan_names, 'with-backup--symlink' ), 'then one line that names the entries, rule by rule' );
ss_assert_same( 0, $re_asked, 'a plan handed live\'s answer does not ask for it again' );

ss_test_section( 'Reset engine: every rule through validation, the swap and a rollback' );

$re_folder_inode = fileinode( $re_run['plugins'] . '/folder-here' );
$re_logged       = count( $re_job['log'] );
$re_saves        = ss_layout_engine_saves( $re_run['plugins'] );

$GLOBALS['ss_test_option_store'] = $re_saves;
$re_result                       = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
unset( $GLOBALS['ss_test_option_store'] );
ss_assert( is_array( $re_result ) && false !== strpos( $re_result['message'], 'Activated validated plugins/' ), 'the staged directory validates and activates: live\'s folder is whole in the stage, and no link stands in its way' );
ss_assert_same( 1, $re_asked, 'before any entry moves, live is asked once more where its links point' );
ss_assert_same( 'applied', isset( $re_job['reset_links']['plugins']['state'] ) ? $re_job['reset_links']['plugins']['state'] : null, 'the journal says the operations are applied' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && 'applied' === $re_stored['reset_links']['plugins']['state'], 'in the stored job too' );
// A worker killed between two renames leaves the last save as the job: it
// has to say by then that entries may have moved.
$re_applying = ss_layout_engine_first_save( $re_saves, 'applying' );
ss_assert( null !== $re_applying, 'the job is saved with the journal as applying' );
ss_assert_same( array( $re_run['seeded'], $re_parked['new'], $re_parked['old'] ), null === $re_applying ? null : array( $re_applying['plugins'], $re_applying['new'], $re_applying['old'] ), 'before the first entry moves: at that save plugins/ is as the reset found it and every link is still parked' );
$re_applied = ss_layout_engine_first_save( $re_saves, 'applied' );
ss_assert( null !== $re_applied && array() === $re_applied['new'], 'and as applied only after the last: every parked link is in plugins/ by then' );
$re_after = ss_layout_fs_snapshot( $re_job['reset_links']['plugins'] );
ss_assert_same(
	array(
		'2024'        => $re_text_latest( '2024' ),
		'dev-link'    => 'link ' . $re_root . '/elsewhere',
		'folder-here' => $re_text_alpha( 'folder-here' ),
		'newcomer'    => $re_text_alpha( 'newcomer' ),
		're-pointed'  => $re_text_alpha( 're-pointed' ),
		'with-backup' => $re_text_latest( 'with-backup' ),
	),
	array_filter(
		(array) $re_after['target'],
		function ( $what ) {
			return 0 === strpos( $what, 'link ' );
		}
	),
	'plugins/ holds live\'s links: two re-pointed, two in place of folders, one created, and no backup link beside the folder that became a link'
);
ss_assert( is_dir( $re_run['plugins'] . '/to-folder' ) && ! is_link( $re_run['plugins'] . '/to-folder' ) && 'live\'s to-folder' === @file_get_contents( $re_run['plugins'] . '/to-folder/to-folder.php' ), 'the link that gave way is live\'s folder now' );
ss_assert_same( 'live\'s akismet', @file_get_contents( $re_run['plugins'] . '/akismet/akismet.php' ), 'the ordinary sync replaced the folder both sites have' );
ss_assert_same( 'the alpha build', @file_get_contents( $re_run['plugins'] . '/folder-here/folder-here.php' ), 'a folder that became a link serves the build live uses' );
ss_assert_same( array(), $re_after['new'], 'every parked link is used up' );
ss_assert_same(
	array(
		'2024'                 => $re_text_alpha( '2024' ),
		'folder-here'          => 'dir ' . $re_folder_inode,
		're-pointed'           => $re_text_latest( 're-pointed' ),
		'to-folder'            => $re_text_latest( 'to-folder' ),
		'with-backup'          => $re_run['seeded']['with-backup'],
		'with-backup--symlink' => $re_text_alpha( 'with-backup' ),
	),
	$re_after['old'],
	'what the reset moved out is parked: both folders as they were, the link that gave way, the backup link and the spares'
);
ss_assert( ! file_exists( $re_run['backup'] . '/folder-here' ) && ! file_exists( $re_run['backup'] . '/with-backup' ), 'a folder that became a link never enters the rollback copy of the content swap' );
ss_assert( 1 === count( preg_grep( '/^Reset of plugins\/: /', ss_layout_engine_logged( $re_job, $re_logged ) ) ), 'the log says once that the entries were moved into place' );
ss_assert( count( $re_plan_log ) + count( preg_grep( '/^Reset of plugins\//', ss_layout_engine_logged( $re_job, $re_logged ) ) ) <= 6, 'which makes six lines at most for the directory' );

// The sync fails after this directory was activated.
ss_assert_same( 2, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback puts the content of plugins/ back, then its links' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was: every link with its text, and every folder the very folder it was, not a copy' );
ss_assert_same( 'a sandbox folder', @file_get_contents( $re_run['plugins'] . '/akismet/akismet.php' ), 'with the sandbox\'s own files in the folder the sync had replaced' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && ! file_exists( $re_run['stage'] ) && ! file_exists( $re_run['backup'] ), 'the side directories, the stage and the rollback copy are gone' );
ss_assert_same( 'undone', $re_job['reset_links']['plugins']['state'], 'the journal says the operations were taken back' );
ss_assert_same( array(), $re_job['working_dirs'], 'and the job holds no working directory' );
ss_assert( empty( $re_job['rollback_incomplete'] ), 'nothing is reported as not put back' );
ss_assert_same( 0, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a rollback that runs again finds nothing to do' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and changes nothing' );
ss_assert_same( null, $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) ), 'a journal that was taken back is not applied again' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'so nothing moves' );
// Nothing acts on a journal that was taken back: not a rollback of the links,
// not the finalize step of a job that carries on with its other directory.
$re_undone = $re_job;
ss_assert_same( 0, $re_undo_links->invokeArgs( null, array( &$re_job ) ), 'the links of a journal that was taken back are not taken back again' );
ss_assert_same( $re_undone, $re_job, 'and the job is left as it is: its state, its log and what it reports as not put back' );
ss_assert_same( 0, $re_finalize->invokeArgs( null, array( &$re_job ) ), 'nor is such a journal made final' );
ss_assert_same( 'undone', $re_job['reset_links']['plugins']['state'], 'it stays taken back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and plugins/ is as it was before the reset' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a reset that goes through' );

$re_asked = 0;
ss_layout_engine_live( $re_all_answer, $re_root . '/live', $re_asked );
$re_run    = ss_layout_engine_plan( $re_root, $re_all_answer, array( 'ops' => $re_all_ops ) );
$re_job    = $re_run['job'];
$re_result = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
$re_live   = ss_layout_fs_listing( $re_run['plugins'] );
ss_assert( is_array( $re_result ) && is_dir( $re_run['sides']['old'] . '/folder-here' ), 'until the reset is final, what it replaced is parked' );
ss_assert_same( 1, $re_finalize->invokeArgs( null, array( &$re_job ) ), 'finalizing drops the parked entries of the directory' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'both side directories are deleted' );
ss_assert_same( 'final', $re_job['reset_links']['plugins']['state'], 'and the journal is final' );
ss_assert_same( $re_live, ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ stays as the reset laid it out' );
ss_assert( is_file( $re_root . '/wordpress/plugins/folder-here/1.0.0/folder-here.php' ) && is_file( $re_root . '/elsewhere/dev.php' ), 'deleting the parked entries reaches no build and no checkout through a link' );
$re_final = $re_job;
ss_assert_same( 0, $re_undo_links->invokeArgs( null, array( &$re_job ) ), 'a final journal is never taken back' );
ss_assert_same( $re_final, $re_job, 'the rollback leaves the job as it is: the journal stays final, nothing is logged and nothing is reported as not put back' );
ss_assert_same( null, $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) ), 'nor applied again' );
ss_assert_same( 0, $re_finalize->invokeArgs( null, array( &$re_job ) ), 'nor finalized twice' );
ss_assert_same( true, $re_abandoned->invokeArgs( null, array( &$re_job ) ), 'and a later start finds nothing to put back for it' );
ss_assert_same( $re_live, ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is still as the reset laid it out' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a directory with only links to change' );

$re_asked = 0;
ss_layout_engine_live( $re_links_answer, $re_root . '/live', $re_asked );
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_links_answer,
	array(
		'ops'    => $re_links_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
ss_assert_same( true, $re_run['settled'], 'two links to re-point are planned' );
ss_assert_same( Reset_Layout::new_journal( $re_run['plugins'], $re_run['sides'], $re_links_ops, array() ), isset( $re_job['reset_links']['plugins'] ) ? $re_job['reset_links']['plugins'] : null, 'the journal is planned although the directory keeps no stage' );
ss_assert( is_link( $re_run['sides']['new'] . '/2024' ) && is_link( $re_run['sides']['old'] . '/2024' ) && is_link( $re_run['sides']['new'] . '/re-pointed' ) && is_link( $re_run['sides']['old'] . '/re-pointed' ), 'with the new link and a spare of the old one parked for each' );
ss_assert( empty( $re_job['working_dirs'] ), 'the job has no working directory for plugins/' );
$re_result = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert( is_array( $re_result ) && empty( $re_result['skipped'] ) && false !== strpos( $re_result['message'], 'plugins/' ), 'activation is not skipped: it applies the links and says so' );
ss_assert_same( 1, $re_asked, 'after asking live once more where its links point' );
ss_assert_same( array( $re_text_latest( '2024' ), $re_text_alpha( 're-pointed' ) ), array( ss_layout_fs_at( $re_run['plugins'] . '/2024' ), ss_layout_fs_at( $re_run['plugins'] . '/re-pointed' ) ), 'both links read live\'s segment' );
ss_assert_same( 'applied', $re_job['reset_links']['plugins']['state'], 'and the journal is applied' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && 'applied' === $re_stored['reset_links']['plugins']['state'], 'in the stored job as well, once the links are applied: no content swap follows here to save it' );
$re_result = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert( is_array( $re_result ) && empty( $re_result['skipped'] ), 'an activation step that runs again finds the journal applied' );
ss_assert_same( 1, $re_asked, 'and neither asks live nor moves anything' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a rollback takes the links back although no content was swapped' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'both links read their old segment again, and nothing else changed' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'the side directories are gone and the journal is taken back' );
$re_result = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert( is_array( $re_result ) && ! empty( $re_result['skipped'] ), 'with the journal taken back, activation is skipped as for any directory that already matched' );
ss_layout_engine_end( $re_run );

// A plan step that runs again, as after a worker that stopped in it.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_links_answer,
	array(
		'ops'    => $re_links_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
ss_assert( is_link( $re_run['sides']['new'] . '/2024' ) && 'planned' === $re_job['reset_links']['plugins']['state'], 'a plan step parked the links of a directory' );
$re_plan_args = array( &$re_job, 'plugins', $re_run['plugins'], $re_run['plan'], $re_links_answer );
$re_again     = $re_plan->invokeArgs( null, $re_plan_args );
ss_assert_same( $re_run['edited'], $re_again, 'run again, the step decides the directory again' );
ss_assert( ! array_key_exists( 'reset_links', $re_job ) && ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'and starts over: the journal of its first run is dropped with the links it parked' );
ss_assert_same( true, $re_settle->invokeArgs( null, array( &$re_job, 'plugins', $re_run['manifest'] ) ), 'the operations are settled again' );
ss_assert_same( Reset_Layout::new_journal( $re_run['plugins'], $re_run['sides'], $re_links_ops, array() ), $re_job['reset_links']['plugins'], 'into the same journal' );
ss_assert( is_link( $re_run['sides']['new'] . '/2024' ) && is_link( $re_run['sides']['old'] . '/re-pointed' ), 'with the links parked again' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and nothing moved in plugins/' );
// Once the links are applied, the directory is not planned a second time.
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_links_answer ) );
ss_assert_same( 'reset_journal_invalid', ss_layout_code( $re_plan->invokeArgs( null, $re_plan_args ) ), 'a directory whose links are applied is not planned again' );
ss_assert( 'applied' === $re_job['reset_links']['plugins']['state'] && is_link( $re_run['sides']['old'] . '/2024' ), 'its journal and what it parked are kept' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'so a rollback still takes the links back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'to the directory as it was' );
ss_layout_engine_end( $re_run );

// A journal that says 'planned' while an entry of the directory is parked: the
// worker was killed after the first rename and before it saved the job. The
// plan step that runs again does not plan the directory a second time, which
// would delete the side directory that holds the entry.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
rename( $re_run['plugins'] . '/folder-here', $re_run['sides']['old'] . '/folder-here' );
ss_assert( 'planned' === $re_job['reset_links']['plugins']['state'] && is_file( $re_run['sides']['old'] . '/folder-here/folder-here.php' ), 'a journal says planned while a folder of plugins/ is parked beside it' );
$re_parked    = ss_layout_fs_listing( $re_run['sides']['old'] );
$re_plan_args = array( &$re_job, 'plugins', $re_run['plugins'], $re_run['plan'], $re_all_answer );
ss_assert_same( 'reset_journal_invalid', ss_layout_code( $re_plan->invokeArgs( null, $re_plan_args ) ), 'the plan step that runs again refuses to plan the directory a second time' );
ss_assert( is_file( $re_run['sides']['old'] . '/folder-here/folder-here.php' ) && $re_parked === ss_layout_fs_listing( $re_run['sides']['old'] ), 'the parked folder is still there, with everything else that was parked' );
ss_assert( is_dir( $re_run['sides']['new'] ) && isset( $re_job['reset_links']['plugins'] ) && 'planned' === $re_job['reset_links']['plugins']['state'], 'and the job keeps its journal and the other side directory' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback of the job that failed there puts the folder back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was' );
ss_layout_engine_end( $re_run );

// The same directory, finalized.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_links_answer,
	array(
		'ops'    => $re_links_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert_same( 1, $re_finalize->invokeArgs( null, array( &$re_job ) ), 'a directory with only links is finalized too' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'final' === $re_job['reset_links']['plugins']['state'], 'its side directories are deleted and its journal is final' );
ss_assert_same( array( $re_text_latest( '2024' ), $re_text_alpha( 're-pointed' ) ), array( ss_layout_fs_at( $re_run['plugins'] . '/2024' ), ss_layout_fs_at( $re_run['plugins'] . '/re-pointed' ) ), 'and both links keep live\'s segment' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a plan that does not match what the start decided' );

$re_asked = 0;
$re_run   = ss_layout_engine_plan( $re_root, $re_all_answer, array( 'expected' => Reset_Layout::fingerprint( $re_links_ops ) ) );
$re_job   = $re_run['job'];
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_run['edited'] ), 'a directory whose operations are not the ones the start recorded is not planned' );
ss_assert( ! array_key_exists( 'reset_pending', $re_job ) && ! array_key_exists( 'reset_links', $re_job ), 'the job holds no operation for it' );
ss_assert_same( $re_run['plan']['staged_tops'], $re_job['staged_plugins'], 'and its plan is left as the ordinary sync made it' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'nothing moved' );
ss_assert( array() === glob( $re_run['content'] . $re_side_glob ) && ! file_exists( $re_run['stage'] ), 'nothing is parked and no stage exists yet' );
// A link re-pointed on the sandbox between the start and the plan.
$re_job['reset_expected']['plugins'] = Reset_Layout::fingerprint( $re_all_ops );
unlink( $re_run['plugins'] . '/re-pointed' );
symlink( ss_layout_text( 're-pointed', 'alpha' ), $re_run['plugins'] . '/re-pointed' );
$re_plan_args = array( &$re_job, 'plugins', $re_run['plugins'], $re_run['plan'], $re_all_answer );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_plan->invokeArgs( null, $re_plan_args ) ), 'an entry someone changed on the sandbox since the start stops the plan as well' );
unlink( $re_run['plugins'] . '/re-pointed' );
symlink( ss_layout_text( 're-pointed', 'latest' ), $re_run['plugins'] . '/re-pointed' );
ss_assert( ! is_wp_error( $re_plan->invokeArgs( null, $re_plan_args ) ), 'put back, the directory is planned' );
// A job that recorded nothing for the directory.
unset( $re_job['reset_expected']['plugins'], $re_job['reset_pending'] );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_plan->invokeArgs( null, $re_plan_args ) ), 'a job that recorded no fingerprint for the directory plans nothing' );
// Live cannot serve the plan.
$re_job['reset_expected']['plugins'] = Reset_Layout::fingerprint( $re_all_ops );
$re_old_answer                       = $re_all_answer;
unset( $re_old_answer['reset_layout'] );
ss_assert_same( 'reset_needs_newer_live', ss_layout_code( $re_plan->invokeArgs( null, array( &$re_job, 'plugins', $re_run['plugins'], $re_run['plan'], $re_old_answer ) ) ), 'a live site that stopped reporting its links stops the plan' );
ss_assert_same( 'http_403', ss_layout_code( $re_plan->invokeArgs( null, array( &$re_job, 'plugins', $re_run['plugins'], $re_run['plan'], new WP_Error( 'http_403', 'Live refused.' ) ) ) ), 'and a request that failed comes back as its own error' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'none of this moved anything' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: live delivers files under a name it reported as a link' );

$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'      => $re_all_ops,
		'delivers' => array( 're-pointed' ),
	)
);
$re_job = $re_run['job'];
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_run['settled'] ), 'the plan fails: live\'s layout is no longer the one the reset decided from' );
ss_assert( is_wp_error( $re_run['settled'] ) && false !== strpos( $re_run['settled']->get_error_message(), 'plugins/re-pointed' ), 'and names the entry' );
ss_assert( ! file_exists( $re_run['stage'] ) && empty( $re_job['working_dirs']['plugins'] ), 'the stage is discarded' );
ss_assert( ! array_key_exists( 'reset_links', $re_job ) && ! array_key_exists( 'reset_pending', $re_job ), 'no journal is written' );
ss_assert( array() === glob( $re_run['content'] . $re_side_glob ), 'nothing is parked' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and nothing moved' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: live reports a folder and delivers no file for it' );

// An answer that no longer lists the folder decides other operations.
$re_undelivered                            = $re_all_answer;
$re_undelivered['tops']['plugins']['dirs'] = array( 'akismet' );
$re_run                                    = ss_layout_engine_plan( $re_root, $re_undelivered, array( 'expected' => Reset_Layout::fingerprint( $re_all_ops ) ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_run['edited'] ), 'an answer without the folder decides other operations than the start did, and is refused at the plan' );
ss_layout_engine_end( $re_run );
// The answer lists the folder; the manifest is written without it.
ss_layout_fs_seed( $re_root );
update_option( Sync_Runner::OPT_SYNCED_PLUGINS, array( 'akismet' ) );
$re_content  = $re_root . '/htdocs/wp-content';
$re_plugins  = $re_content . '/plugins';
$re_manifest = $re_root . '/manifest-plugins.ndjson';
file_put_contents( $re_manifest, '{"p":"akismet/akismet.php","s":5,"m":1}' . "\n" );
$re_job = Job::create(
	Sync_Runner::options_for_reset(),
	1,
	false,
	array(
		'reset'          => true,
		'reset_expected' => array(
			'plugins' => Reset_Layout::fingerprint( $re_all_ops ),
			'themes'  => Reset_Layout::fingerprint( array() ),
		),
	)
);
Job::acquire_slice_lock( $re_job['id'] );
$re_ordinary = ss_layout_runner( 'plan_set_aside' )->invokeArgs( null, array( &$re_job, 'plugins', $re_plugins, $re_all_answer['tops']['plugins']['links'] ) );
$re_edited   = $re_plan->invokeArgs( null, array( &$re_job, 'plugins', $re_plugins, $re_ordinary, $re_all_answer ) );
ss_layout_runner( 'plan_kept_entries' )->invokeArgs( null, array( &$re_job, 'plugins', $re_manifest, $re_edited ) );
ss_assert_same( true, $re_settle->invokeArgs( null, array( &$re_job, 'plugins', $re_manifest ) ), 'the other operations are planned' );
ss_assert_same( array( '2024', 'folder-here', 'newcomer', 're-pointed', 'with-backup', 'with-backup--symlink' ), array_column( $re_job['reset_links']['plugins']['ops'], 'name' ), 'without the link live delivers nothing for' );
ss_assert_same(
	array(
		array(
			'name'   => 'to-folder',
			'reason' => 'live_delivers_nothing',
		),
	),
	$re_job['reset_links']['plugins']['left'],
	'which is left alone, with the reason'
);
ss_assert_same( 1, $re_job['reset_decided']['plugins']['counts']['left'], 'and counted among the entries left alone' );
ss_assert_same( 0, $re_job['reset_decided']['plugins']['counts']['links_to_folders'], 'and not among the links that give way' );
ss_assert( in_array( 'to-folder', $re_job['staged_plugins'], true ), 'the link counts among the staged entries again, so the sync steps around it like an ordinary one' );
ss_assert_same( array( 'dev-link', 'to-folder' ), ss_layout_runner( 'protected_symlinks' )->invoke( null, $re_job, 'plugins', $re_plugins ), 'and never crosses it' );
ss_assert( 1 === count( preg_grep( '/live reports a folder but delivers no file for it: plugins\/to-folder\./', ss_layout_engine_logged( $re_job ) ) ), 'the log says so in one sentence' );
ss_assert_same( true, $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) ), 'the journal applies' );
ss_assert_same( $re_text_latest( 'to-folder' ), ss_layout_fs_at( $re_plugins . '/to-folder' ), 'and the link live delivers nothing for stays where it is' );
$re_undo_links->invokeArgs( null, array( &$re_job ) );
Job::release_slice_lock();
ss_layout_forget_job( $re_job );
ss_test_rmrf( $re_root );

ss_test_section( 'Reset engine: live changed between the plan and the activation' );

$re_asked = 0;
$re_run   = ss_layout_engine_plan(
	$re_root,
	$re_links_answer,
	array(
		'ops'    => $re_links_ops,
		'staged' => false,
	)
);
$re_job   = $re_run['job'];
// Live re-pointed one of the links since the plan.
$re_moved_answer                               = $re_links_answer;
$re_moved_answer['reset_layout']['plugins'][1] = array( 're-pointed', ss_layout_text( 're-pointed', 'latest' ) );
ss_layout_engine_live( $re_moved_answer, $re_root . '/live', $re_asked );
$re_result = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_result ), 'a link live re-pointed since the plan stops the activation' );
ss_assert( is_wp_error( $re_result ) && false !== strpos( $re_result->get_error_message(), 'plugins/re-pointed' ), 'naming the entry' );
ss_assert_same( 1, $re_asked, 'live was asked' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and nothing moved: the other link is not re-pointed either' );
ss_assert_same( 'planned', $re_job['reset_links']['plugins']['state'], 'the journal is still only planned' );
// Live turned a link into a folder.
$re_folder_answer                              = $re_links_answer;
$re_folder_answer['reset_layout']['plugins']   = array( $re_links_answer['reset_layout']['plugins'][1], $re_links_answer['reset_layout']['plugins'][2] );
$re_folder_answer['tops']['plugins']['links']  = array( 're-pointed', 'to-folder' );
$re_folder_answer['tops']['plugins']['dirs'][] = '2024';
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_folder_answer ) ) ), 'a link live replaced by a folder since the plan stops it too' );
// Live no longer has the entry.
$re_gone_answer                              = $re_links_answer;
$re_gone_answer['reset_layout']['plugins']   = array( $re_links_answer['reset_layout']['plugins'][1], $re_links_answer['reset_layout']['plugins'][2] );
$re_gone_answer['tops']['plugins']['links']  = array( 're-pointed', 'to-folder' );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_gone_answer ) ) ), 'and so does an entry live removed' );
ss_assert_same( 'reset_needs_newer_live', ss_layout_code( $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_old_answer ) ) ), 'an answer without live\'s links is no confirmation' );
ss_assert_same( 'http_403', ss_layout_code( $re_apply->invokeArgs( null, array( &$re_job, 'plugins', new WP_Error( 'http_403', 'Live refused.' ) ) ) ), 'nor is a request that failed' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'nothing moved for any of them' );
// The build a link was going to point at left this host.
rename( $re_root . '/wordpress/plugins/2024/1.0.0', $re_root . '/wordpress/plugins/2024/moved-away' );
$re_result = $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_links_answer ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_result ), 'a build that left this host since the plan stops the activation' );
ss_assert( is_wp_error( $re_result ) && false !== strpos( $re_result->get_error_message(), 'plugins/2024' ), 'naming the entry that would link to it' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and nothing moved' );
ss_assert_same( 'planned', $re_job['reset_links']['plugins']['state'], 'the journal is still only planned' );
rename( $re_root . '/wordpress/plugins/2024/moved-away', $re_root . '/wordpress/plugins/2024/1.0.0' );
// Someone re-pointed the sandbox link to the very build the reset was going to.
unlink( $re_run['plugins'] . '/2024' );
symlink( ss_layout_text( '2024', 'latest' ), $re_run['plugins'] . '/2024' );
$re_by_hand = ss_layout_fs_listing( $re_run['plugins'] );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_links_answer ) ) ), 'an entry someone changed on the sandbox since the plan stops the activation' );
ss_assert_same( $re_by_hand, ss_layout_fs_listing( $re_run['plugins'] ), 'and nothing moved: the other link keeps its segment' );
ss_assert_same( 0, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback of a journal that was only planned restores nothing' );
ss_assert_same( $re_by_hand, ss_layout_fs_listing( $re_run['plugins'] ), 'it leaves the link someone re-pointed as they left it' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'and removes the parked links' );
ss_layout_engine_end( $re_run );

// A "<name>--symlink" on live, beside an entry the reset changes.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
// Live now holds a folder under the name of a backup link the reset removes.
$re_backup_dir                              = $re_all_answer;
$re_backup_dir['tops']['plugins']['dirs'][] = 'with-backup--symlink';
$re_result                                  = $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_backup_dir ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_result ), 'a folder live now holds as the "--symlink" of a folder that becomes a link stops the activation' );
ss_assert( is_wp_error( $re_result ) && false !== strpos( $re_result->get_error_message(), 'plugins/with-backup' ), 'naming the entry' );
// Live now holds one beside a link the reset only re-points.
$re_beside_dir                              = $re_all_answer;
$re_beside_dir['tops']['plugins']['dirs'][] = 're-pointed--symlink';
$re_result                                  = $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_beside_dir ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_result ), 'a folder live now holds as the "--symlink" of any entry the reset changes stops it too: such an entry is left alone' );
ss_assert( is_wp_error( $re_result ) && false !== strpos( $re_result->get_error_message(), 'plugins/re-pointed' ), 'naming that entry' );
$re_beside_file                               = $re_all_answer;
$re_beside_file['tops']['plugins']['files'][] = 'newcomer--symlink';
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_beside_file ) ) ), 'and so does a file of such a name' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'nothing moved for any of them' );
ss_assert_same( 'planned', $re_job['reset_links']['plugins']['state'], 'the journal is still only planned' );
// Live now runs a branch build of its own beside its link: a backup link.
// The sandbox folder becomes a link all the same, and its backup link goes.
$re_backup_link                               = $re_all_answer;
$re_backup_link['reset_layout']['plugins'][]  = array( 'with-backup--symlink', ss_layout_text( 'with-backup', 'alpha' ) );
$re_backup_link['tops']['plugins']['links'][] = 'with-backup--symlink';
ss_assert_same( true, $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_backup_link ) ), 'a backup link live now holds beside its own link changes nothing the reset decided: the links are applied' );
ss_assert_same( array( $re_text_latest( 'with-backup' ), 'none' ), array( ss_layout_fs_at( $re_run['plugins'] . '/with-backup' ), ss_layout_fs_at( $re_run['plugins'] . '/with-backup--symlink' ) ), 'the folder is a link like live\'s, and the sandbox\'s backup link is parked' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a rollback takes the links back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'to the directory as it was' );
ss_layout_engine_end( $re_run );

// The sandbox link that gives way to live's folder has a backup link, which
// goes with it while live has none.
$re_pair_ops   = array_merge(
	$re_all_ops,
	array(
		ss_layout_op( 'to-folder--symlink', 'remove_backup', array( 'link', ss_layout_text( 'to-folder', 'alpha' ) ), array( 'none', '' ), 'to-folder' ),
	)
);
$re_run        = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_pair_ops,
		'staged' => false,
		'seed'   => function ( $root ) {
			symlink( ss_layout_text( 'to-folder', 'alpha' ), $root . '/htdocs/wp-content/plugins/to-folder--symlink' );
		},
	)
);
$re_job        = $re_run['job'];
$re_pair_rules = array();
foreach ( isset( $re_job['reset_links']['plugins']['ops'] ) ? $re_job['reset_links']['plugins']['ops'] : array() as $re_op ) {
	if ( 'to-folder' === $re_op['for'] ) {
		$re_pair_rules[] = $re_op['name'] . ': ' . $re_op['rule'];
	}
}
ss_assert_same( array( 'to-folder: link_to_folder', 'to-folder--symlink: remove_backup' ), $re_pair_rules, 'a link that gives way to live\'s folder is planned with the removal of its backup link' );
// Live gained a backup link beside its folder: a branch build of its own.
$re_branch_link                               = $re_all_answer;
$re_branch_link['reset_layout']['plugins'][]  = array( 'to-folder--symlink', ss_layout_text( 'to-folder', 'latest' ) );
$re_branch_link['tops']['plugins']['links'][] = 'to-folder--symlink';
$re_result                                    = $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_branch_link ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_result ), 'a backup link live gained beside its folder since the plan stops the activation: the sandbox\'s would no longer be removed' );
ss_assert( is_wp_error( $re_result ) && false !== strpos( $re_result->get_error_message(), 'plugins/to-folder--symlink' ), 'naming the backup link' );
// Live holds a folder under that name.
$re_branch_dir                              = $re_all_answer;
$re_branch_dir['tops']['plugins']['dirs'][] = 'to-folder--symlink';
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_branch_dir ) ) ), 'and so does a folder of that name' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'nothing moved for either' );
ss_assert_same( 'planned', $re_job['reset_links']['plugins']['state'], 'the journal is still only planned' );
ss_assert_same( true, $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) ), 'with live as it was at the plan, the links are applied' );
ss_assert_same( array( 'none', 'none' ), array( ss_layout_fs_at( $re_run['plugins'] . '/to-folder' ), ss_layout_fs_at( $re_run['plugins'] . '/to-folder--symlink' ) ), 'the link and its backup link are both parked, and the name is free for live\'s folder' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a rollback takes them back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'to the directory as it was' );
ss_layout_engine_end( $re_run );

// The same in a directory that has content to swap: live re-pointed a link
// since the plan. The activation stops before the swap, which would otherwise
// bring live's files in beside links that were never changed.
$re_asked        = 0;
$re_run          = ss_layout_engine_plan( $re_root, $re_all_answer, array( 'ops' => $re_all_ops ) );
$re_job          = $re_run['job'];
$re_moved_answer = $re_all_answer;
foreach ( $re_moved_answer['reset_layout']['plugins'] as $re_at => $re_link ) {
	if ( 're-pointed' === $re_link[0] ) {
		$re_moved_answer['reset_layout']['plugins'][ $re_at ] = array( 're-pointed', ss_layout_text( 're-pointed', 'latest' ) );
	}
}
ss_layout_engine_live( $re_moved_answer, $re_root . '/live', $re_asked );
$re_staged = ss_layout_fs_listing( $re_run['stage'] );
$re_state  = $re_job['working_dirs']['plugins'];
$re_result = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_result ), 'the activation step of a directory with content to swap returns the error of the links that cannot be applied' );
ss_assert( is_wp_error( $re_result ) && false !== strpos( $re_result->get_error_message(), 'plugins/re-pointed' ), 'naming the entry live changed' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'no link was changed and no content was swapped: plugins/ is as it was' );
ss_assert_same( 'a sandbox folder', @file_get_contents( $re_run['plugins'] . '/akismet/akismet.php' ), 'the folder live delivers too still holds the sandbox\'s files' );
ss_assert_same( $re_staged, ss_layout_fs_listing( $re_run['stage'] ), 'the stage still holds everything that was fetched' );
ss_assert( ! file_exists( $re_run['backup'] ), 'no rollback copy was made' );
ss_assert_same( $re_state, $re_job['working_dirs']['plugins'], 'the state of the directory says nothing of a swap: not started, nothing left in place, nothing promoted' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && $re_state === $re_stored['working_dirs']['plugins'] && 'planned' === $re_stored['reset_links']['plugins']['state'], 'in the stored job too, whose journal is still only planned' );
ss_assert_same( 0, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback of the job that failed there has nothing to put back' );
ss_assert( $re_run['seeded'] === ss_layout_fs_listing( $re_run['plugins'] ) && ! file_exists( $re_run['stage'] ) && ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'it removes the stage and the parked links, and leaves plugins/ as it was' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a folder that becomes a Git checkout between the plan and the activation' );

// The plan decided to replace the folder by a link. During the transfer a
// developer replaces it by a checkout of the plugin.
$re_asked = 0;
ss_layout_engine_live( $re_all_answer, $re_root . '/live', $re_asked );
$re_run = ss_layout_engine_plan( $re_root, $re_all_answer, array( 'ops' => $re_all_ops ) );
$re_job = $re_run['job'];
ss_test_rmrf( $re_run['plugins'] . '/folder-here' );
mkdir( $re_run['plugins'] . '/folder-here/.git', 0755, true );
file_put_contents( $re_run['plugins'] . '/folder-here/.git/HEAD', "ref: refs/heads/trunk\n" );
file_put_contents( $re_run['plugins'] . '/folder-here/folder-here.php', 'work in progress' );
$re_checkout = ss_layout_fs_listing( $re_run['plugins'] );
$re_decided  = ss_layout_runner( 'reset_decide_dir' )->invoke( null, 'plugins', $re_run['plugins'], Reset_Layout::read_live( $re_all_answer )['plugins'] );
ss_assert(
	in_array(
		array(
			'name'   => 'folder-here',
			'reason' => 'has_git',
		),
		$re_decided['left'],
		true
	),
	'a reset decided at that moment leaves the checkout alone'
);
$re_result = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $re_result ), 'a folder that holds a .git since the plan stops the activation' );
ss_assert( is_wp_error( $re_result ) && false !== strpos( $re_result->get_error_message(), 'plugins/folder-here' ) && false !== strpos( $re_result->get_error_message(), '.git' ), 'naming the entry and what it holds' );
ss_assert_same( $re_checkout, ss_layout_fs_listing( $re_run['plugins'] ), 'nothing moved: the checkout is in plugins/, and no other entry was changed' );
ss_assert_same( 'none', ss_layout_fs_at( $re_run['sides']['old'] . '/folder-here' ), 'the checkout was not moved out of plugins/' );
ss_assert_same( 'planned', $re_job['reset_links']['plugins']['state'], 'the journal is still only planned' );
$re_rollback->invokeArgs( null, array( &$re_job ) );
ss_assert( $re_checkout === ss_layout_fs_listing( $re_run['plugins'] ) && 'work in progress' === @file_get_contents( $re_run['plugins'] . '/folder-here/folder-here.php' ) && is_file( $re_run['plugins'] . '/folder-here/.git/HEAD' ), 'after the rollback of the failed reset the checkout is where it was, with its .git and its files' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'and the side directories are gone' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a wp-content path written with a trailing slash' );

// wp-config.php may define WP_CONTENT_DIR with a slash at its end. The plan
// step then hands the reset "<content>//plugins".
$re_asked = 0;
ss_layout_engine_live( $re_all_answer, $re_root . '/live', $re_asked );
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'     => $re_all_ops,
		'slashed' => true,
	)
);
$re_job = $re_run['job'];
ss_assert_same( $re_root . '/htdocs/wp-content//plugins', $re_run['plugins'], 'the directory of the plan is the content path, a slash and its name, as the plan step writes it' );
ss_assert_same( true, $re_run['settled'], 'the operations of a reset are settled for a content path that ends in a slash' );
ss_assert_same(
	$re_run['sides'],
	array(
		'new' => isset( $re_job['reset_links']['plugins']['new'] ) ? $re_job['reset_links']['plugins']['new'] : null,
		'old' => isset( $re_job['reset_links']['plugins']['old'] ) ? $re_job['reset_links']['plugins']['old'] : null,
	),
	'the journal names the side directories from the same spelling of that path as its directory'
);
ss_assert_same( array_fill( 0, 7, 'was' ), isset( $re_job['reset_links']['plugins'] ) ? ss_layout_fs_states( $re_job['reset_links']['plugins'] ) : null, 'so every operation of the journal has a state' );
ss_assert( is_link( $re_run['sides']['new'] . '/newcomer' ) && is_link( $re_run['sides']['old'] . '/re-pointed' ), 'and the links of the reset are parked' );
$re_result = is_wp_error( $re_run['settled'] ) ? $re_run['settled'] : $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert( is_array( $re_result ) && isset( $re_job['reset_links']['plugins']['state'] ) && 'applied' === $re_job['reset_links']['plugins']['state'], 'the activation applies them' );
ss_assert_same( array( $re_text_alpha( 'newcomer' ), $re_text_alpha( 'folder-here' ), 'live\'s to-folder' ), array( ss_layout_fs_at( $re_run['plugins'] . '/newcomer' ), ss_layout_fs_at( $re_run['plugins'] . '/folder-here' ), @file_get_contents( $re_run['plugins'] . '/to-folder/to-folder.php' ) ), 'a link is created, a folder becomes a link, and a link gives way to live\'s folder' );
$re_rollback->invokeArgs( null, array( &$re_job ) );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'a rollback puts plugins/ back as it was' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'and removes the side directories' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a request to live that gets no usable answer' );

$re_run = ss_layout_engine_plan(
	$re_root,
	$re_links_answer,
	array(
		'ops'    => $re_links_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
// The plan and activation steps of a job ask live themselves.
$re_plan_args = array( &$re_job, 'plugins', $re_run['plugins'], $re_run['plan'] );
// Live is busy twice, then answers.
$GLOBALS['ss_test_sleeps'] = array();
$re_asked                  = 0;
ss_layout_live_sequence( array( 503, 503, $re_links_answer ), $re_asked );
ss_assert_same( $re_run['edited'], $re_plan->invokeArgs( null, $re_plan_args ), 'a request that fails for a passing reason is made again, and the directory is planned from the answer' );
ss_assert_same( 3, $re_asked, 'live was asked three times' );
ss_assert_same( array( 1, 2 ), $GLOBALS['ss_test_sleeps'], 'with a short wait before each new request, longer the second time' );
// Live stays busy.
$GLOBALS['ss_test_sleeps'] = array();
$re_asked                  = 0;
ss_layout_live_sequence( array( 503 ), $re_asked );
ss_assert_same( 'http_503', ss_layout_code( $re_plan->invokeArgs( null, $re_plan_args ) ), 'a live site that stays busy fails the step with the error of the last request' );
ss_assert_same( 3, $re_asked, 'after three requests and no more' );
ss_assert_same( array( 1, 2 ), $GLOBALS['ss_test_sleeps'], 'and no wait after the last' );
// Live refuses.
$GLOBALS['ss_test_sleeps'] = array();
$re_asked                  = 0;
ss_layout_live_sequence( array( 403, $re_links_answer ), $re_asked );
ss_assert_same( 'http_403', ss_layout_code( $re_plan->invokeArgs( null, $re_plan_args ) ), 'a refusal is not asked again: the step fails with it' );
ss_assert_same( 1, $re_asked, 'live was asked once' );
ss_assert_same( array(), $GLOBALS['ss_test_sleeps'], 'with no wait' );
// The activation step asks the same way.
ss_assert( ! is_wp_error( $re_plan->invokeArgs( null, array( &$re_job, 'plugins', $re_run['plugins'], $re_run['plan'], $re_links_answer ) ) ) && true === $re_settle->invokeArgs( null, array( &$re_job, 'plugins', $re_run['manifest'] ) ), 'the directory is planned again, with its links parked' );
$GLOBALS['ss_test_sleeps'] = array();
$re_asked                  = 0;
ss_layout_live_sequence( array( new WP_Error( 'http_request_failed', 'The connection was reset.' ), $re_links_answer ), $re_asked );
ss_assert_same( true, $re_apply->invokeArgs( null, array( &$re_job, 'plugins' ) ), 'an activation whose first request to live is lost asks again and applies the links' );
ss_assert_same( 2, $re_asked, 'live was asked twice' );
ss_assert_same( array( 1 ), $GLOBALS['ss_test_sleeps'], 'with one wait between the two' );
unset( $GLOBALS['ss_test_sleeps'] );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a rollback takes the links back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'to the directory as it was' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a content swap that fails after the links were applied' );

ss_assert( ! $re_is_root || false === getenv( 'CI' ), 'CI does not run the suite as root, so the directory that cannot be created below is refused there' );
if ( $re_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	$re_asked = 0;
	ss_layout_engine_live( $re_all_answer, $re_root . '/live', $re_asked );
	$re_run = ss_layout_engine_plan( $re_root, $re_all_answer, array( 'ops' => $re_all_ops ) );
	$re_job = $re_run['job'];
	// The rollback copy of the swap cannot be created; the renames inside
	// plugins/ and the side directories still go through.
	chmod( $re_run['content'], 0555 );
	try {
		$re_result = @$re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
	} finally {
		chmod( $re_run['content'], 0755 );
	}
	ss_assert_same( 'file_activate', ss_layout_code( $re_result ), 'the content swap fails' );
	ss_assert_same( 'applied', $re_job['reset_links']['plugins']['state'], 'after the links were applied' );
	ss_assert_same( $re_text_latest( '2024' ), ss_layout_fs_at( $re_run['plugins'] . '/2024' ), 'a link reads live\'s segment' );
	ss_assert( ! file_exists( $re_run['plugins'] . '/to-folder' ) && ! is_link( $re_run['plugins'] . '/to-folder' ), 'and the link that gave way is parked, with live\'s folder still in the stage' );
	ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback finds no content to restore and takes the links back' );
	ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was before the reset' );
	ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && ! file_exists( $re_run['stage'] ), 'and the side directories and the stage are gone' );
	ss_layout_engine_end( $re_run );
}

ss_test_section( 'Reset engine: a worker stopped while the links were being applied' );

$re_interrupt = function ( array $run, array &$job ) {
	// One link is re-pointed, and a folder is parked with its link not yet in place.
	rename( $run['sides']['new'] . '/2024', $run['plugins'] . '/2024' );
	rename( $run['plugins'] . '/folder-here', $run['sides']['old'] . '/folder-here' );
	$job['reset_links']['plugins']['state'] = 'applying';
	Job::save( $job );
};
$re_run       = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job       = $re_run['job'];
$re_interrupt( $re_run, $re_job );
ss_assert_same( array( 'to', 'mid', 'was', 'was', 'was', 'was', 'was' ), ss_layout_fs_states( $re_job['reset_links']['plugins'] ), 'the worker stopped with one operation applied and one half way' );
ss_assert( ! file_exists( $re_run['plugins'] . '/folder-here' ), 'the name of the folder is free in plugins/' );
ss_assert_same( true, $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) ), 'the step that runs again continues from what is on disk' );
ss_assert_same( array_fill( 0, 7, 'to' ), ss_layout_fs_states( $re_job['reset_links']['plugins'] ), 'and every operation ends applied' );
ss_assert_same( 'applied', $re_job['reset_links']['plugins']['state'], 'the journal says so' );
ss_assert_same( $re_run['seeded']['folder-here'], ss_layout_fs_at( $re_run['sides']['old'] . '/folder-here' ) . ' ' . fileinode( $re_run['sides']['old'] . '/folder-here' ), 'the parked folder is the folder that was in plugins/' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a rollback takes all of it back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'to the directory as it was' );
ss_layout_engine_end( $re_run );

// The worker never came back: the job is rolled back from the same state.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_interrupt( $re_run, $re_job );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a job stopped half way through its links is rolled back from what is on disk' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'the folder is back, the very folder it was, and the link reads its old segment' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'the side directories are gone and the journal is taken back' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a rename the filesystem refuses while the links are applied' );

if ( $re_is_root ) {
	echo "  SKIPPED: running as root, for whom a read-only directory refuses nothing.\n";
} else {
	$re_run = ss_layout_engine_plan(
		$re_root,
		$re_all_answer,
		array(
			'ops'    => $re_all_ops,
			'staged' => false,
		)
	);
	$re_job = $re_run['job'];
	// The first link is re-pointed. The folder after it cannot be parked.
	chmod( $re_run['sides']['old'], 0555 );
	try {
		$re_result = $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) );
	} finally {
		chmod( $re_run['sides']['old'], 0755 );
	}
	ss_assert_same( 'reset_link_rename', ss_layout_code( $re_result ), 'a rename the filesystem refuses fails the step' );
	ss_assert_same( array( 'to', 'was', 'was', 'was', 'was', 'was', 'was' ), ss_layout_fs_states( $re_job['reset_links']['plugins'] ), 'with one link re-pointed and every other entry where it was' );
	ss_assert_same( 'applying', $re_job['reset_links']['plugins']['state'], 'the journal says the links were being applied' );
	$re_stored = Job::get();
	ss_assert( is_array( $re_stored ) && 'applying' === $re_stored['reset_links']['plugins']['state'], 'in the stored job too, so whatever rolls the job back takes the link back' );
	ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback of the job takes back what was applied' );
	ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was before the reset' );
	ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'the side directories are gone and the journal is taken back' );
	ss_layout_engine_end( $re_run );
}

ss_test_section( 'Reset engine: a reset cancelled before its links are parked or moved' );

// Cancelled while the plan step settles the operations.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'           => $re_all_ops,
		'before_settle' => function ( array $run ) {
			Job::request_cancel( $run['job']['id'] );
		},
	)
);
$re_job = $re_run['job'];
ss_assert_same( 'job_cancelled', ss_layout_code( $re_run['settled'] ), 'a reset cancelled before its journal is stored stops the plan step' );
ss_assert( array() === glob( $re_run['content'] . $re_side_glob ), 'no side directory is created: nothing is parked without a stored record of it' );
ss_assert( ! file_exists( $re_run['stage'] ) && empty( $re_job['working_dirs']['plugins'] ), 'the stage is discarded' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and nothing moved' );
ss_assert_same( 0, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback of the cancelled job finds nothing to put back' );
ss_assert( 'undone' === $re_job['reset_links']['plugins']['state'] && array() === glob( $re_run['content'] . $re_side_glob ), 'and leaves the journal taken back, with nothing beside plugins/' );
Job::clear_cancel_request();
ss_layout_engine_end( $re_run );

// The worker lost its lease instead: another worker has the job now.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'           => $re_all_ops,
		'before_settle' => function () {
			Job::release_slice_lock();
		},
	)
);
$re_job = $re_run['job'];
ss_assert_same( 'lease_lost', ss_layout_code( $re_run['settled'] ), 'a worker that lost its lease stops before it parks anything' );
ss_assert( array() === glob( $re_run['content'] . $re_side_glob ), 'no side directory is created' );
ss_assert( is_dir( $re_run['stage'] ) && ! empty( $re_job['working_dirs']['plugins'] ), 'and the stage is left to the worker that holds the job' );
$re_rollback->invokeArgs( null, array( &$re_job ) );
ss_layout_engine_end( $re_run );

// Cancelled between the plan and the activation.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job  = $re_run['job'];
$re_then = ss_layout_fs_snapshot( $re_job['reset_links']['plugins'] );
Job::request_cancel( $re_job['id'] );
ss_assert_same( 'job_cancelled', ss_layout_code( $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) ) ), 'a reset cancelled before its links are applied stops the activation step' );
ss_assert_same( $re_then, ss_layout_fs_snapshot( $re_job['reset_links']['plugins'] ), 'nothing moved, in plugins/ or beside it' );
ss_assert_same( 'planned', $re_job['reset_links']['plugins']['state'], 'the journal is still only planned: nothing was applied' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && 'planned' === $re_stored['reset_links']['plugins']['state'], 'in the stored job too' );
ss_assert_same( 0, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'so the rollback of the cancelled job only removes the parked links' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and plugins/ is as it was' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'with the side directories gone' );
Job::clear_cancel_request();
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a side directory that cannot be made' );

// Something that is no directory has the name of a side directory.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'           => $re_all_ops,
		'before_settle' => function ( array $run ) {
			file_put_contents( $run['sides']['new'], 'in the way' );
		},
	)
);
$re_job = $re_run['job'];
ss_assert_same( 'reset_stage_refused', ss_layout_code( $re_run['settled'] ), 'links that cannot be parked fail the plan step' );
ss_assert( ! file_exists( $re_run['stage'] ) && empty( $re_job['working_dirs']['plugins'] ), 'the stage is discarded' );
ss_assert( is_file( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'nothing is parked' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and nothing moved' );
ss_assert_same( 'planned', isset( $re_job['reset_links']['plugins']['state'] ) ? $re_job['reset_links']['plugins']['state'] : null, 'the job holds the journal, as planned' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && isset( $re_stored['reset_links']['plugins']['state'] ) && 'planned' === $re_stored['reset_links']['plugins']['state'], 'and so does the stored job: the rollback knows which names beside plugins/ are the reset\'s' );
ss_assert_same( 0, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback of the failed job has no entry to put back' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'it clears both names beside plugins/ and takes the journal back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a rollback that cannot put every entry back' );

$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
ss_assert_same( true, $re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) ), 'the links of a reset are applied' );
// Something took the name of the link that gave way, and is not the reset's to remove.
mkdir( $re_run['plugins'] . '/to-folder', 0755 );
file_put_contents( $re_run['plugins'] . '/to-folder/someone-elses.php', 'not from this reset' );
$re_job['status'] = Job::S_FAILED;
$re_logged        = count( $re_job['log'] );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback takes back what it can' );
$re_incomplete = preg_grep( '/^ROLLBACK OF plugins\/ INCOMPLETE: /', ss_layout_engine_logged( $re_job, $re_logged ) );
ss_assert_same( 1, count( $re_incomplete ), 'and logs that plugins/ could not be put back whole' );
$re_incomplete = (string) reset( $re_incomplete );
ss_assert( false !== strpos( $re_incomplete, 'to-folder' ) && false !== strpos( $re_incomplete, $re_run['sides']['old'] ) && false !== strpos( $re_incomplete, $re_run['sides']['new'] ), 'naming the entry and both side directories' );
ss_assert_same( array( 'plugins' ), $re_job['rollback_incomplete'], 'the job reports plugins/ as not rolled back whole' );
ss_assert_same( 'applied', $re_job['reset_links']['plugins']['state'], 'the journal keeps its state: there is still something to take back' );
ss_assert_same( $re_text_latest( 'to-folder' ), ss_layout_fs_at( $re_run['sides']['old'] . '/to-folder' ), 'the link that could not return is still parked' );
ss_assert_same( 'not from this reset', @file_get_contents( $re_run['plugins'] . '/to-folder/someone-elses.php' ), 'and what took its name is untouched' );
$re_others = $re_run['seeded'];
unset( $re_others['to-folder'] );
$re_now = ss_layout_fs_listing( $re_run['plugins'] );
unset( $re_now['to-folder'] );
ss_assert_same( $re_others, $re_now, 'every other entry is back as it was' );
$re_logged = count( $re_job['log'] );
ss_assert_same( 0, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a rollback that runs again restores nothing more' );
ss_assert_same( array(), preg_grep( '/INCOMPLETE/', ss_layout_engine_logged( $re_job, $re_logged ) ), 'and does not log the same entry a second time' );
ss_assert_same( array( 'plugins' ), $re_job['rollback_incomplete'], 'nor report the directory twice' );

ss_test_section( 'Reset engine: a reset that stopped, before the next job replaces its record' );

// The record of the failed reset above still holds what it could not put back.
$re_refusal = $re_abandoned->invokeArgs( null, array( &$re_job ) );
ss_assert_same( 'reset_restore_incomplete', ss_layout_code( $re_refusal ), 'a reset whose entries cannot all be put back is not forgotten' );
ss_assert( is_wp_error( $re_refusal ) && false !== strpos( $re_refusal->get_error_message(), $re_run['sides']['old'] ) && false !== strpos( $re_refusal->get_error_message(), $re_run['sides']['new'] ) && false !== strpos( $re_refusal->get_error_message(), 'plugins/' ), 'the refusal names the directory and where the parked entries are' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && $re_job['id'] === $re_stored['id'] && 'applied' === $re_stored['reset_links']['plugins']['state'] && array( 'plugins' ) === $re_stored['rollback_incomplete'], 'the stored record keeps the journal and says what is incomplete' );

// Any start is refused while that is so, and replaces nothing.
Job::release_slice_lock();
$re_page_start = array(
	'db'              => false,
	'dirs'            => array( 'uploads' ),
	'skip_disk_check' => true,
);
$re_started    = Sync_Runner::start_job( $re_page_start, false, 1, 'page' );
ss_assert_same( 'reset_restore_incomplete', ss_layout_code( $re_started ), 'an ordinary sync does not start over a reset whose entries are still parked' );
ss_assert( is_wp_error( $re_started ) && false !== strpos( $re_started->get_error_message(), $re_run['sides']['old'] ), 'and is told where they are' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && $re_job['id'] === $re_stored['id'], 'the record of the reset is not replaced' );
ss_assert( is_link( $re_run['sides']['old'] . '/to-folder' ), 'and the parked link is still there' );
$re_cleaned = Sync_Runner::cleanup();
ss_assert_same( 'reset_restore_incomplete', ss_layout_code( $re_cleaned ), 'clean-up does not delete the record either' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && $re_job['id'] === $re_stored['id'] && is_link( $re_run['sides']['old'] . '/to-folder' ), 'the record and the parked link stay' );

// The person frees the name. The next start puts the link back, then starts.
ss_test_rmrf( $re_run['plugins'] . '/to-folder' );
$re_started = Sync_Runner::start_job( $re_page_start, false, 1, 'page' );
ss_assert( is_array( $re_started ) && $re_job['id'] !== $re_started['id'], 'once the name is free, the next sync starts' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'after the link was put back: plugins/ is as it was before the reset' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'and the side directories are gone' );
ss_assert( is_array( $re_started ) && ! array_key_exists( 'reset_links', $re_started ) && ! array_key_exists( 'reset', $re_started ), 'the new job is an ordinary one and carries nothing of the reset' );
ss_layout_forget_job( $re_started );
ss_layout_forget_job( $re_job );
ss_layout_engine_end( $re_run );

// A reset whose database could not be rolled back is left with its links
// applied. The next start puts them back before its job replaces the record.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_links_answer,
	array(
		'ops'    => $re_links_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_links_answer ) );
$re_job['status'] = Job::S_FAILED;
$re_job['error']  = 'The database could not be put back.';
Job::save( $re_job );
Job::release_slice_lock();
ss_assert_same( $re_text_latest( '2024' ), ss_layout_fs_at( $re_run['plugins'] . '/2024' ), 'a failed reset left a link re-pointed' );
$re_restored = $re_job;
ss_assert_same( true, $re_abandoned->invokeArgs( null, array( &$re_restored ) ), 'its links are put back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was before the reset' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'the side directories are gone' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && 'undone' === $re_stored['reset_links']['plugins']['state'], 'and the stored record says so, whatever the start does next' );
ss_assert_same( true, $re_abandoned->invokeArgs( null, array( &$re_restored ) ), 'asked again, there is nothing left to put back' );
ss_layout_engine_end( $re_run );

// The same through a start and through clean-up.
foreach ( array( 'start', 'cleanup' ) as $re_way ) {
	$re_run = ss_layout_engine_plan(
		$re_root,
		$re_links_answer,
		array(
			'ops'    => $re_links_ops,
			'staged' => false,
		)
	);
	$re_job = $re_run['job'];
	$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_links_answer ) );
	$re_job['status'] = Job::S_FAILED;
	Job::save( $re_job );
	Job::release_slice_lock();
	if ( 'start' === $re_way ) {
		$re_started = Sync_Runner::start_job( $re_page_start, false, 1, 'page' );
		ss_assert( is_array( $re_started ) && $re_job['id'] !== $re_started['id'], 'a sync started over a failed reset starts' );
		ss_layout_forget_job( $re_started );
	} else {
		ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'clean-up of a failed reset goes through' );
		ss_assert_same( null, Job::get(), 'and removes its record' );
	}
	ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), "and the links of the reset are put back first ({$re_way})" );
	ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), "with its side directories removed ({$re_way})" );
	ss_layout_engine_end( $re_run );
}

// A reset whose database swap was final had finished: nothing of it is taken back.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_links_answer,
	array(
		'ops'    => $re_links_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_links_answer ) );
$re_job['status']  = Job::S_FAILED;
$re_job['db_swap'] = array( 'state' => 'finalized' );
ss_assert_same( true, $re_abandoned->invokeArgs( null, array( &$re_job ) ), 'a reset that had finished is not undone by the next start' );
ss_assert_same( array( $re_text_latest( '2024' ), $re_text_alpha( 're-pointed' ) ), array( ss_layout_fs_at( $re_run['plugins'] . '/2024' ), ss_layout_fs_at( $re_run['plugins'] . '/re-pointed' ) ), 'its links stay as it laid them out' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'final' === $re_job['reset_links']['plugins']['state'], 'its parked entries are dropped and its journal is final' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: clean-up of a reset whose worker stopped' );

// The worker stopped after the activation step applied the links: the record
// still says the reset is running, with a heartbeat too old to be alive.
$re_run            = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job            = $re_run['job'];
$re_job['steps']   = array( Job::make_step( 'dir_activate', 'Activate files: plugins/', array( 'dir' => 'plugins' ) ) );
$re_job['current'] = 0;
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) );
$re_job['heartbeat'] = $re_job['heartbeat'] - Sync_Runner::STALE_JOB_SECONDS - 5;
// It stopped with the site closed to visitors: the traffic guard is its own.
Safety::begin_activation_guard( $re_job['id'] );
$re_job['activation_guard_active'] = true;
Job::save( $re_job );
Job::release_slice_lock();
ss_assert( Job::is_active( Job::get() ) && 'applied' === $re_job['reset_links']['plugins']['state'], 'the record of the reset reads as running, with the links of plugins/ applied' );
ss_assert( Safety::activation_guard_expires_at() > time(), 'and its traffic guard is still on' );
// Something took the name of the link that gave way since, and is not the reset's to remove.
mkdir( $re_run['plugins'] . '/to-folder', 0755 );
file_put_contents( $re_run['plugins'] . '/to-folder/someone-elses.php', 'not from this reset' );
$re_asked = 0;
ss_layout_engine_live( $re_all_answer, $re_root . '/live', $re_asked );
$re_cleaned = Sync_Runner::cleanup();
ss_assert_same( 'reset_restore_incomplete', ss_layout_code( $re_cleaned ), 'clean-up keeps the record of a stopped reset while one of its entries cannot be put back' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && $re_job['id'] === $re_stored['id'], 'the record is still there' );
ss_assert( ! Job::is_active( $re_stored ), 'and no longer reads as running: clean-up put its directories back' );
// The record reads as failed from here on, so no start takes it over, and a
// take-over is where a start lifts the guard of a job that stopped.
ss_assert_same( 0, Safety::activation_guard_expires_at(), 'the clean-up that is refused lifts the traffic guard of that reset: the site is open to visitors again' );
ss_assert( is_array( $re_stored ) && empty( $re_stored['activation_guard_active'] ), 'and the record no longer says that the guard is on' );
// A guard this test left would refuse the guard of every job after it.
Safety::end_activation_guard( $re_job['id'] );
ss_assert_same( Job::S_FAILED, is_array( $re_stored ) ? $re_stored['status'] : null, 'it is the record of a failed job' );
ss_assert_same( 'job_abandoned', is_array( $re_stored ) && is_array( $re_stored['error_info'] ) ? $re_stored['error_info']['code'] : null, 'that says its worker stopped' );
ss_assert( is_array( $re_stored ) && '' !== $re_stored['error'] && $re_stored['finished_at'] > 0, 'with the error and the time it ended' );
ss_assert( is_array( $re_stored ) && 'applied' === $re_stored['reset_links']['plugins']['state'] && array( 'to-folder' ) === $re_stored['reset_links']['plugins']['incomplete'], 'its journal still names the entry that is not back' );
ss_assert_same( array( $re_text_alpha( '2024' ), $re_run['seeded']['folder-here'] ), array( ss_layout_fs_at( $re_run['plugins'] . '/2024' ), ss_layout_fs_listing( $re_run['plugins'] )['folder-here'] ), 'the other entries are back: a link reads its old segment, a folder is the folder it was' );
ss_assert_same( $re_text_latest( 'to-folder' ), ss_layout_fs_at( $re_run['sides']['old'] . '/to-folder' ), 'and the link that could not return is still parked' );
// The page and the cron worker both run the next slice of whatever job is running.
$re_before = ss_layout_fs_listing( $re_run['plugins'] );
$re_sliced = Sync_Runner::process_slice();
ss_assert( is_array( $re_sliced ) && Job::S_FAILED === $re_sliced['status'] && 0 === $re_sliced['current'] && 'pending' === $re_sliced['steps'][0]['status'], 'the next slice runs no step of the reset that was torn down' );
ss_assert_same( 0, $re_asked, 'and does not ask live anything' );
ss_assert_same( $re_before, ss_layout_fs_listing( $re_run['plugins'] ), 'nothing moves in plugins/' );
ss_assert_same( Job::S_FAILED, Job::get()['status'], 'the stored record is still that of a failed job, not of a sync that completed' );
// The person frees the name. Clean-up then puts the link back and removes the record.
ss_test_rmrf( $re_run['plugins'] . '/to-folder' );
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'once the name is free, clean-up goes through' );
ss_assert_same( null, Job::get(), 'and removes the record' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was before the reset' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'and the side directories are gone' );
ss_layout_engine_end( $re_run );

// The same reset with nothing in the way: one clean-up is enough.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) );
$re_job['heartbeat'] = $re_job['heartbeat'] - Sync_Runner::STALE_JOB_SECONDS - 5;
Job::save( $re_job );
Job::release_slice_lock();
ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), 'clean-up of a reset whose worker stopped goes through when every entry can be put back' );
ss_assert_same( null, Job::get(), 'and removes its record' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'with plugins/ as it was before the reset' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), 'and no side directory left' );
ss_layout_engine_end( $re_run );

// A reset that is running is not cleaned up.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_links_answer,
	array(
		'ops'    => $re_links_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_links_answer ) );
Job::release_slice_lock();
ss_assert_same( 'job_running', ss_layout_code( Sync_Runner::cleanup() ), 'clean-up refuses a reset whose worker is alive' );
$re_stored = Job::get();
ss_assert( Job::is_active( $re_stored ) && 'applied' === $re_stored['reset_links']['plugins']['state'] && $re_text_latest( '2024' ) === ss_layout_fs_at( $re_run['plugins'] . '/2024' ), 'and leaves its record running and its links applied' );
Job::acquire_slice_lock( $re_job['id'] );
$re_rollback->invokeArgs( null, array( &$re_job ) );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: clean-up after a reset that completed' );

// The reset went through: its journal is final and what it replaced is
// deleted. Clean-up removes the record and takes nothing of the reset back.
// The second record also holds the finalized database swap of a full run.
foreach ( array( 'the journal alone', 'with its database swap finalized' ) as $re_way ) {
	$re_run = ss_layout_engine_plan(
		$re_root,
		$re_all_answer,
		array(
			'ops'    => $re_all_ops,
			'staged' => false,
		)
	);
	$re_job = $re_run['job'];
	$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) );
	$re_finalize->invokeArgs( null, array( &$re_job ) );
	$re_job['status']      = Job::S_DONE;
	$re_job['finished_at'] = time();
	if ( 'the journal alone' !== $re_way ) {
		$re_job['db_swap'] = array( 'state' => 'finalized' );
	}
	Job::save( $re_job );
	Job::release_slice_lock();
	$re_laid_out = ss_layout_fs_listing( $re_run['plugins'] );
	ss_assert( 'final' === $re_job['reset_links']['plugins']['state'] && ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), "a completed reset has a final journal and no side directory ({$re_way})" );
	ss_assert( $re_laid_out !== $re_run['seeded'] && $re_text_latest( '2024' ) === ss_layout_fs_at( $re_run['plugins'] . '/2024' ) && $re_text_alpha( 'folder-here' ) === ss_layout_fs_at( $re_run['plugins'] . '/folder-here' ), "and plugins/ as the reset laid it out: a link re-pointed, a folder now a link ({$re_way})" );
	ss_assert( ! is_wp_error( Sync_Runner::cleanup() ), "clean-up after a completed reset goes through ({$re_way})" );
	ss_assert_same( null, Job::get(), "and removes its record ({$re_way})" );
	ss_assert_same( $re_laid_out, ss_layout_fs_listing( $re_run['plugins'] ), "plugins/ stays as the reset laid it out: clean-up puts nothing back ({$re_way})" );
	ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ), "and makes no side directory ({$re_way})" );
	ss_layout_engine_end( $re_run );
}

ss_test_section( 'Reset engine: a stored record older than the links the reset moved' );

// A database rollback brings back the options table of before the swap, and
// with it the job as it was stored then: its journal says 'planned'. A worker
// that stops before it saves the job again leaves that record, with the links
// of the directory applied on disk.
$re_stale = function ( array &$job ) {
	$job['reset_links']['plugins']['state'] = 'planned';
	Job::save( $job );
};

$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) );
$re_stale( $re_job );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && 'planned' === $re_stored['reset_links']['plugins']['state'], 'the stored record says the links of plugins/ are only planned' );
ss_assert_same( array_fill( 0, 7, 'to' ), ss_layout_fs_states( $re_job['reset_links']['plugins'] ), 'and on disk every one of them is applied' );
$re_folder_inode = fileinode( $re_run['sides']['old'] . '/folder-here' );
ss_assert_same( $re_run['seeded']['folder-here'], 'dir ' . $re_folder_inode, 'the sandbox folder that became a link is parked beside plugins/, and nowhere else' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback reads the directory, not the state of the record, and takes the links back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was before the reset' );
clearstatcache( true );
ss_assert_same( $re_folder_inode, fileinode( $re_run['plugins'] . '/folder-here' ), 'the parked folder is back with the inode it had: moved, never deleted or copied' );
ss_assert_same( 'a sandbox folder', @file_get_contents( $re_run['plugins'] . '/folder-here/folder-here.php' ), 'with the sandbox\'s file in it' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'only then are the side directories removed and the journal taken back' );
ss_assert( empty( $re_job['rollback_incomplete'] ), 'nothing is reported as not put back' );
ss_layout_engine_end( $re_run );

// The worker had stopped between the two renames of a folder.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
rename( $re_run['plugins'] . '/folder-here', $re_run['sides']['old'] . '/folder-here' );
ss_assert_same( array( 'planned', 'mid' ), array( $re_job['reset_links']['plugins']['state'], Reset_Layout::op_state( $re_job['reset_links']['plugins'], $re_all_ops[1] ) ), 'a journal that says planned, with a folder parked half way' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback puts the folder back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'the very folder it was, in plugins/ as it was' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'and then removes the side directories' );
ss_layout_engine_end( $re_run );

// The content swap had run too: live's folder holds the name of the link that
// gave way, and the record knows of no swap to take back.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) );
mkdir( $re_run['plugins'] . '/to-folder', 0755 );
file_put_contents( $re_run['plugins'] . '/to-folder/to-folder.php', 'live\'s to-folder' );
$re_job['status'] = Job::S_FAILED;
$re_stale( $re_job );
$re_logged = count( $re_job['log'] );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'the rollback of such a record takes back what it can' );
ss_assert_same( 'applying', $re_job['reset_links']['plugins']['state'], 'the journal no longer says planned: an entry of plugins/ is still moved' );
ss_assert_same( array( 'plugins' ), isset( $re_job['rollback_incomplete'] ) ? $re_job['rollback_incomplete'] : null, 'the job reports plugins/ as not rolled back whole' );
ss_assert_same( array( 'to-folder' ), isset( $re_job['reset_links']['plugins']['incomplete'] ) ? $re_job['reset_links']['plugins']['incomplete'] : null, 'and its journal names the entry that is not back' );
ss_assert_same( $re_text_latest( 'to-folder' ), ss_layout_fs_at( $re_run['sides']['old'] . '/to-folder' ), 'the link that could not return is still parked: its side directory is kept' );
ss_assert_same( 'live\'s to-folder', @file_get_contents( $re_run['plugins'] . '/to-folder/to-folder.php' ), 'and the folder that holds its name is untouched' );
ss_assert_same( $re_run['seeded']['folder-here'], ss_layout_fs_listing( $re_run['plugins'] )['folder-here'], 'the sandbox folder is back in plugins/, the very folder it was' );
ss_assert_same( 1, count( preg_grep( '/^ROLLBACK OF plugins\/ INCOMPLETE: .*to-folder/', ss_layout_engine_logged( $re_job, $re_logged ) ) ), 'the log names the entry that could not be put back' );
ss_assert_same( array( false, array( 'plugins' ) ), array( Sync_Runner::reset_summary( $re_job )['restored'], Sync_Runner::reset_summary( $re_job )['incomplete'] ), 'the reset reports plugins/ as not restored' );
ss_assert( ! in_array( 'The plugin and theme layout is as it was before the reset.', Sync_Runner::reset_outcome_lines( $re_job ), true ), 'and does not tell the page or the command line that the layout was restored' );
Job::save( $re_job );
Job::release_slice_lock();
$re_refusal = $re_abandoned->invokeArgs( null, array( &$re_job ) );
ss_assert_same( 'reset_restore_incomplete', ss_layout_code( $re_refusal ), 'nothing new starts over that record' );
ss_assert( is_wp_error( $re_refusal ) && false !== strpos( $re_refusal->get_error_message(), $re_run['sides']['old'] ), 'and the refusal names where the parked link is' );
ss_test_rmrf( $re_run['plugins'] . '/to-folder' );
ss_assert_same( true, $re_abandoned->invokeArgs( null, array( &$re_job ) ), 'once the name is free, the link is put back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'and plugins/ is as it was before the reset' );
ss_assert( ! file_exists( $re_run['sides']['new'] ) && ! file_exists( $re_run['sides']['old'] ) && 'undone' === $re_job['reset_links']['plugins']['state'], 'with the side directories gone and the journal taken back' );
ss_layout_engine_end( $re_run );

// The same record met by the next start, with nothing in the way.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) );
$re_job['status'] = Job::S_FAILED;
$re_stale( $re_job );
Job::release_slice_lock();
ss_assert_same( true, $re_abandoned->invokeArgs( null, array( &$re_job ) ), 'a start over a failed reset whose record says planned puts its links back first' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was before the reset, the folders the very folders they were' );
$re_stored = Job::get();
ss_assert( is_array( $re_stored ) && 'undone' === $re_stored['reset_links']['plugins']['state'] && ! file_exists( $re_run['sides']['old'] ) && ! file_exists( $re_run['sides']['new'] ), 'the stored record says so, and the side directories are gone' );
ss_layout_engine_end( $re_run );

// An entry the reset changed was changed again by hand: it has no known state,
// and the folder it replaced is parked.
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$re_job = $re_run['job'];
$re_apply->invokeArgs( null, array( &$re_job, 'plugins', $re_all_answer ) );
unlink( $re_run['plugins'] . '/folder-here' );
symlink( $re_root . '/elsewhere', $re_run['plugins'] . '/folder-here' );
$re_stale( $re_job );
$re_rollback->invokeArgs( null, array( &$re_job ) );
$re_parked = ss_layout_fs_listing( $re_run['sides']['old'] );
ss_assert_same( $re_run['seeded']['folder-here'], isset( $re_parked['folder-here'] ) ? $re_parked['folder-here'] : null, 'a parked folder whose name someone took in plugins/ stays parked, under a record that says planned too' );
ss_assert_same( 'link ' . $re_root . '/elsewhere', ss_layout_fs_at( $re_run['plugins'] . '/folder-here' ), 'what took its name is left as it is' );
ss_assert( 'applying' === $re_job['reset_links']['plugins']['state'] && array( 'plugins' ) === $re_job['rollback_incomplete'] && array( 'folder-here' ) === $re_job['reset_links']['plugins']['incomplete'], 'and the job reports the entry as not put back' );
ss_layout_engine_end( $re_run );

ss_test_section( 'Reset engine: a sandbox whose host holds none of live\'s builds' );

$re_local_answer = ss_layout_live_answer(
	array(
		array( '2024', ss_layout_text( '2024', 'latest' ) ),
		array( 'folder-here', ss_layout_text( 'folder-here', 'alpha' ) ),
		array( 'newcomer', ss_layout_text( 'newcomer', 'alpha' ) ),
		array( 're-pointed', ss_layout_text( 're-pointed', 'alpha' ) ),
		array( 'to-folder', ss_layout_text( 'to-folder', 'latest' ) ),
		array( 'with-backup', ss_layout_text( 'with-backup', 'latest' ) ),
	),
	array( 'akismet' )
);
$re_asked        = 0;
ss_layout_engine_live( $re_local_answer, $re_root . '/live', $re_asked );
$re_run = ss_layout_engine_plan(
	$re_root,
	$re_local_answer,
	array(
		'seed' => function ( $root ) {
			ss_test_rmrf( $root . '/wordpress' );
		},
	)
);
$re_job = $re_run['job'];
ss_assert( ! is_wp_error( $re_run['edited'] ), 'a reset with no operation at all is planned: it runs as a full sync' );
ss_assert_same( $re_run['plan'], $re_run['edited'], 'the plan of the ordinary sync is not edited' );
ss_assert_same( $re_run['plan']['staged_tops'], $re_job['staged_plugins'], 'and the job stages what an ordinary sync stages' );
ss_assert_same( true, $re_run['settled'], 'nothing is left to settle against live\'s manifest' );
ss_assert( ! array_key_exists( 'reset_links', $re_job ) && ! array_key_exists( 'reset_pending', $re_job ), 'the job holds no journal' );
ss_assert( array() === glob( $re_run['content'] . $re_side_glob ), 'and no side directory is created' );
ss_assert_same( 5, $re_job['reset_decided']['plugins']['counts']['left'], 'every link to a build this host lacks is counted as left alone' );
ss_assert_same( array( '2024', 'folder-here', 'newcomer', 're-pointed', 'with-backup' ), array_column( $re_job['reset_decided']['plugins']['left'], 'name' ), 'and kept by name for the report' );
$re_plan_log = ss_layout_engine_logged( $re_job, $re_run['logged'] );
ss_assert_same(
	array(
		'Reset of plugins/: 5 left alone.',
		'Left alone, because this sandbox\'s host does not hold the build live uses: plugins/2024, plugins/folder-here, plugins/newcomer, plugins/re-pointed, plugins/with-backup.',
	),
	$re_plan_log,
	'the log gives the count and one sentence for the reason, not one line per entry'
);
ss_assert( in_array( 'folder-here', $re_job['kept_plugins'], true ) && in_array( 'with-backup', $re_job['kept_plugins'], true ), 'the folders live runs as links are kept, as by an ordinary sync' );
$re_result = $re_activate->invokeArgs( null, array( &$re_job, 'plugins' ) );
ss_assert( is_array( $re_result ) && false !== strpos( $re_result['message'], 'Activated validated plugins/' ), 'the directory activates like that of an ordinary sync' );
ss_assert_same( 0, $re_asked, 'and live is not asked where its links point' );
$re_links_now = array_filter(
	(array) ss_layout_fs_listing( $re_run['plugins'] ),
	function ( $what ) {
		return 0 === strpos( $what, 'link ' );
	}
);
ss_assert_same(
	array_filter(
		$re_run['seeded'],
		function ( $what ) {
			return 0 === strpos( $what, 'link ' );
		}
	),
	$re_links_now,
	'no link of the sandbox changed'
);
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$re_job ) ), 'a rollback restores the content, and has no link to take back' );
ss_assert_same( $re_run['seeded'], ss_layout_fs_listing( $re_run['plugins'] ), 'plugins/ is as it was' );
ss_layout_engine_end( $re_run );

// Many entries left alone for many reasons still make a handful of lines.
$re_many_job = ss_layout_engine_left_job( $re_root . '/htdocs/wp-content/plugins', 20 );
mkdir( $re_root, 0755, true );
file_put_contents( $re_root . '/empty.ndjson', '' );
ss_assert_same( true, $re_settle->invokeArgs( null, array( &$re_many_job, 'plugins', $re_root . '/empty.ndjson' ) ), 'a directory with 160 entries left alone for eight reasons is settled' );
ss_assert( count( $re_many_job['log'] ) <= 5, 'in five log lines at most' );
ss_assert_same( 160, $re_many_job['reset_decided']['plugins']['counts']['left'], 'the count is of every entry' );
ss_assert_same( Reset_Layout::MAX_LEFT, count( $re_many_job['reset_decided']['plugins']['left'] ), 'and the names kept for the report are capped' );
$re_many_lines = ss_layout_engine_logged( $re_many_job );
ss_assert_same( 'Left alone for other reasons: 120 more in plugins/.', end( $re_many_lines ), 'the last line counts the entries the lines before it did not name' );
ss_test_rmrf( $re_root );

ss_test_section( 'Reset engine: plugins and themes in one reset' );

$rt_themes                            = $re_root . '/htdocs/wp-content/themes';
$rt_theme_ops                         = array(
	ss_layout_op( 'a-theme', 'relink', array( 'link', ss_layout_text( 'a-theme', 'latest', 'themes' ) ), array( 'link', ss_layout_text( 'a-theme', 'alpha', 'themes' ) ) ),
);
$rt_answer                            = $re_links_answer;
$rt_answer['tops']['themes']['links'] = array( 'a-theme' );
$rt_answer['reset_layout']['themes']  = array( array( 'a-theme', ss_layout_text( 'a-theme', 'alpha', 'themes' ) ) );
$rt_plan_both                         = function () use ( $re_root, $rt_themes, $rt_answer, $re_links_ops, $rt_theme_ops, $re_plan, $re_settle ) {
	ss_layout_fs_seed( $re_root );
	mkdir( $rt_themes, 0755 );
	mkdir( $re_root . '/wordpress/themes/a-theme/1.0.0', 0755, true );
	mkdir( $re_root . '/wordpress/themes/a-theme/2.0.0-alpha.1', 0755 );
	symlink( '1.0.0', $re_root . '/wordpress/themes/a-theme/latest' );
	symlink( '2.0.0-alpha.1', $re_root . '/wordpress/themes/a-theme/alpha' );
	symlink( ss_layout_text( 'a-theme', 'latest', 'themes' ), $rt_themes . '/a-theme' );
	$job = Job::create(
		Sync_Runner::options_for_reset(),
		1,
		false,
		array(
			'reset'          => true,
			'reset_expected' => array(
				'plugins' => Reset_Layout::fingerprint( $re_links_ops ),
				'themes'  => Reset_Layout::fingerprint( $rt_theme_ops ),
			),
		)
	);
	Job::acquire_slice_lock( $job['id'] );
	// Live delivers the folders of plugins/, and no file in themes/.
	file_put_contents( $re_root . '/manifest-plugins.ndjson', '{"p":"akismet/akismet.php","s":1,"m":1}' . "\n" . '{"p":"folder-here/folder-here.php","s":1,"m":1}' . "\n" . '{"p":"with-backup/with-backup.php","s":1,"m":1}' . "\n" );
	file_put_contents( $re_root . '/manifest-themes.ndjson', '' );
	$settled = array();
	foreach ( Reset_Layout::DIRS as $dir ) {
		$target = $re_root . '/htdocs/wp-content/' . $dir;
		$plan   = ss_layout_runner( 'plan_set_aside' )->invokeArgs( null, array( &$job, $dir, $target, $rt_answer['tops'][ $dir ]['links'] ) );
		$edited = $re_plan->invokeArgs( null, array( &$job, $dir, $target, $plan, $rt_answer ) );
		ss_layout_runner( 'plan_kept_entries' )->invokeArgs( null, array( &$job, $dir, $re_root . '/manifest-' . $dir . '.ndjson', $edited ) );
		$settled[ $dir ] = $re_settle->invokeArgs( null, array( &$job, $dir, $re_root . '/manifest-' . $dir . '.ndjson' ) );
	}
	return array( $job, $settled );
};
$rt_end                               = function ( $job ) use ( $re_root ) {
	Job::release_slice_lock();
	ss_layout_forget_job( $job );
	ss_test_rmrf( $re_root );
	delete_option( Sync_Runner::OPT_SYNCED_PLUGINS );
};
$rt_theme_side                        = function ( $job ) use ( $re_root ) {
	return Reset_Layout::side_paths( $re_root . '/htdocs/wp-content', $job['id'], 'themes' );
};

list( $rt_job, $rt_settled ) = $rt_plan_both();
$rt_seeded                   = array( ss_layout_fs_listing( $re_root . '/htdocs/wp-content/plugins' ), ss_layout_fs_listing( $rt_themes ) );
$rt_sides                    = $rt_theme_side( $rt_job );
ss_assert_same(
	array(
		'plugins' => true,
		'themes'  => true,
	),
	$rt_settled,
	'a reset plans the links of plugins/ and of themes/'
);
ss_assert_same( array( 'plugins', 'themes' ), array_keys( $rt_job['reset_links'] ), 'the job holds a journal for each' );
ss_assert_same( Reset_Layout::new_journal( $rt_themes, $rt_sides, $rt_theme_ops, array() ), $rt_job['reset_links']['themes'], 'that of themes/ with its own directory, side directories and operation' );
ss_assert( is_link( $rt_sides['new'] . '/a-theme' ) && is_dir( $rt_sides['new'] . '/a-theme' ), 'the link parked for a theme resolves to its build' );
ss_assert( in_array( 'Reset of themes/: 1 re-pointed.', ss_layout_engine_logged( $rt_job ), true ) && in_array( 'Reset of plugins/: 2 re-pointed.', ss_layout_engine_logged( $rt_job ), true ), 'the log gives the counts of each directory' );
ss_assert( ! in_array( 'a-theme', $rt_job['staged_themes'], true ), 'the theme link is not staged' );
ss_assert_same( true, $re_apply->invokeArgs( null, array( &$rt_job, 'plugins', $rt_answer ) ), 'the links of plugins/ are applied' );
ss_assert_same( true, $re_apply->invokeArgs( null, array( &$rt_job, 'themes', $rt_answer ) ), 'and those of themes/' );
ss_assert_same( 'link ' . ss_layout_text( 'a-theme', 'alpha', 'themes' ), ss_layout_fs_at( $rt_themes . '/a-theme' ), 'the theme link reads live\'s segment' );
ss_assert_same( 2, $re_rollback->invokeArgs( null, array( &$rt_job ) ), 'a rollback takes back both directories' );
ss_assert_same( $rt_seeded, array( ss_layout_fs_listing( $re_root . '/htdocs/wp-content/plugins' ), ss_layout_fs_listing( $rt_themes ) ), 'both are as they were' );
ss_assert_same( array( 'undone', 'undone' ), array( $rt_job['reset_links']['plugins']['state'], $rt_job['reset_links']['themes']['state'] ), 'both journals are taken back' );
ss_assert_same( array(), glob( $re_root . '/htdocs/wp-content' . $re_side_glob ), 'and no side directory is left' );
$rt_end( $rt_job );

list( $rt_job ) = $rt_plan_both();
$re_apply->invokeArgs( null, array( &$rt_job, 'plugins', $rt_answer ) );
$re_apply->invokeArgs( null, array( &$rt_job, 'themes', $rt_answer ) );
// Something else took the place of the theme link since.
unlink( $rt_themes . '/a-theme' );
mkdir( $rt_themes . '/a-theme', 0755 );
$rt_sides   = $rt_theme_side( $rt_job );
$rt_refusal = $re_abandoned->invokeArgs( null, array( &$rt_job ) );
ss_assert_same( 'reset_restore_incomplete', ss_layout_code( $rt_refusal ), 'a reset that stopped and cannot put a theme back is refused' );
ss_assert( is_wp_error( $rt_refusal ) && false !== strpos( $rt_refusal->get_error_message(), 'themes/' ) && false !== strpos( $rt_refusal->get_error_message(), $rt_sides['old'] ) && false === strpos( $rt_refusal->get_error_message(), 'plugins/ (' ), 'the refusal names themes/ and its side directories, and not plugins/, which was put back' );
ss_assert_same( array( 'undone', 'applied' ), array( $rt_job['reset_links']['plugins']['state'], $rt_job['reset_links']['themes']['state'] ), 'the journal of plugins/ is taken back, that of themes/ is kept' );
ss_assert_same( array( 'themes' ), $rt_job['rollback_incomplete'], 'and only themes/ is reported as not put back' );
$rt_end( $rt_job );

list( $rt_job ) = $rt_plan_both();
$re_apply->invokeArgs( null, array( &$rt_job, 'plugins', $rt_answer ) );
$re_apply->invokeArgs( null, array( &$rt_job, 'themes', $rt_answer ) );
ss_assert_same( 2, $re_finalize->invokeArgs( null, array( &$rt_job ) ), 'finalizing makes both directories final' );
ss_assert_same( array( 'final', 'final' ), array( $rt_job['reset_links']['plugins']['state'], $rt_job['reset_links']['themes']['state'] ), 'both journals say so' );
ss_assert_same( array(), glob( $re_root . '/htdocs/wp-content' . $re_side_glob ), 'and no side directory is left' );
ss_assert_same( 'link ' . ss_layout_text( 'a-theme', 'alpha', 'themes' ), ss_layout_fs_at( $rt_themes . '/a-theme' ), 'the theme link keeps live\'s segment' );
$rt_end( $rt_job );

ss_test_section( 'Reset engine: the plan, activation and rollback steps of a job' );

// The steps themselves, on this suite's wp-content. It has no host tree
// beside it, so a link to another build is left alone here, and the link
// that gives way to live's folder is the operation a reset has.
$rw_root    = sys_get_temp_dir() . '/ss-reset-whole-' . bin2hex( random_bytes( 4 ) );
$rw_plugins = WP_CONTENT_DIR . '/plugins';
$rw_plan    = ss_layout_runner( 'step_dir_plan' );
$rw_batch   = ss_layout_runner( 'load_file_batch' );
ss_test_rmrf( $rw_plugins );
ss_test_rmrf( WP_CONTENT_DIR . '/themes' );
mkdir( $rw_root . '/elsewhere', 0755, true );
mkdir( $rw_root . '/live/plugins/akismet', 0755, true );
mkdir( $rw_root . '/live/plugins/gone-to-folder', 0755, true );
file_put_contents( $rw_root . '/live/plugins/akismet/akismet.php', 'akismet on both sites' );
file_put_contents( $rw_root . '/live/plugins/akismet/extra.php', 'only live has this file' );
file_put_contents( $rw_root . '/live/plugins/gone-to-folder/gone-to-folder.php', 'live\'s folder' );
mkdir( $rw_plugins . '/akismet', 0755, true );
mkdir( $rw_plugins . '/own-plugin', 0755 );
Files::copy_preserving_metadata( $rw_root . '/live/plugins/akismet/akismet.php', $rw_plugins . '/akismet/akismet.php' );
file_put_contents( $rw_plugins . '/own-plugin/own-plugin.php', 'only this sandbox has this plugin' );
symlink( ss_layout_text( 'gone-to-folder', 'latest' ), $rw_plugins . '/gone-to-folder' );
symlink( ss_layout_text( 'on-alpha', 'alpha' ), $rw_plugins . '/on-alpha' );
symlink( ss_layout_text( 'same', 'latest' ), $rw_plugins . '/same' );
symlink( $rw_root . '/elsewhere', $rw_plugins . '/dev-link' );
$rw_seeded = ss_layout_fs_listing( $rw_plugins );
$rw_answer = ss_layout_live_answer(
	array(
		array( 'on-alpha', ss_layout_text( 'on-alpha', 'latest' ) ),
		array( 'same', ss_layout_text( 'same', 'latest' ) ),
	),
	array( 'akismet', 'gone-to-folder' )
);
$rw_ops    = array(
	ss_layout_op( 'gone-to-folder', 'link_to_folder', array( 'link', ss_layout_text( 'gone-to-folder', 'latest' ) ), array( 'dir', '' ) ),
);

/**
 * A stored job with a plan step for plugins/, holding the slice lock, and
 * with live's layout as the manifest step would have cached it.
 *
 * @param array $answer Live's answer to the `plugins` action.
 * @param array $fields More fields for the job: the marker and fingerprints of a reset, or none.
 * @return array The job; the plan step is its last step.
 */
function ss_layout_engine_step_job( array $answer, array $fields = array() ) {
	$job              = Job::create( Sync_Runner::options_for_reset(), 1, false, $fields );
	$job['steps'][]   = Job::make_step( 'dir_plan', 'Plan files: plugins/', array( 'dir' => 'plugins' ) );
	$job['live_tops'] = array(
		'plugins' => Sync_Runner::live_top_levels( $answer, 'plugins' ),
		'themes'  => Sync_Runner::live_top_levels( $answer, 'themes' ),
	);
	Job::save( $job );
	Job::acquire_slice_lock( $job['id'] );
	return $job;
}

/**
 * What the transfer steps of a planned directory do: every file the plan
 * queued lands in the stage, with live's bytes and metadata.
 *
 * @param array  $job  Job, after its plan step.
 * @param string $live Live's plugins/ directory.
 * @return string[] Paths fetched, sorted.
 */
function ss_layout_engine_transfer( array $job, $live ) {
	$fetched = array();
	foreach ( $job['steps'] as $step ) {
		if ( 'dir_fetch' !== $step['type'] ) {
			continue;
		}
		foreach ( ss_layout_runner( 'load_file_batch' )->invoke( null, $job, $step['args']['batch_file'] ) as $entry ) {
			$staged = $job['working_dirs']['plugins']['stage'] . '/' . $entry['p'];
			if ( ! is_dir( dirname( $staged ) ) ) {
				mkdir( dirname( $staged ), 0755, true );
			}
			if ( file_exists( $staged ) ) {
				unlink( $staged );
			}
			Files::copy_preserving_metadata( $live . '/' . $entry['p'], $staged );
			$fetched[] = $entry['p'];
		}
	}
	sort( $fetched, SORT_STRING );
	return $fetched;
}

/**
 * Ends a job of ss_layout_engine_step_job(): releases the lock and removes
 * the job with whatever working files it left in wp-content.
 *
 * @param array $job Job.
 * @return void
 */
function ss_layout_engine_step_end( array $job ) {
	Job::release_slice_lock();
	ss_layout_forget_job( $job );
	foreach ( (array) glob( WP_CONTENT_DIR . '/.sandbox-sync-{stage,bak,work,links}*', GLOB_BRACE ) as $leftover ) {
		ss_test_rmrf( $leftover );
	}
}

// An ordinary sync first: nothing of a reset may show in it.
update_option( Sync_Runner::OPT_SYNCED_PLUGINS, array( 'akismet' ) );
$rw_asked = 0;
ss_layout_engine_live( $rw_answer, $rw_root . '/live', $rw_asked );
$rw_job    = ss_layout_engine_step_job( $rw_answer );
$rw_index  = count( $rw_job['steps'] ) - 1;
$rw_result = $rw_plan->invokeArgs( null, array( &$rw_job, $rw_index, 'plugins' ) );
ss_assert( is_array( $rw_result ) && empty( $rw_result['skipped'] ), 'an ordinary sync plans plugins/' );
ss_assert_same( array( 'akismet/extra.php' ), ss_layout_engine_transfer( $rw_job, $rw_root . '/live/plugins' ), 'it fetches the file only live has, and nothing behind a sandbox link' );
ss_assert( is_link( $rw_job['working_dirs']['plugins']['stage'] . '/gone-to-folder' ), 'its stage holds a stand-in for every sandbox link' );
$rw_result = $re_activate->invokeArgs( null, array( &$rw_job, 'plugins' ) );
ss_assert( is_array( $rw_result ) && is_file( $rw_plugins . '/akismet/extra.php' ), 'and activates what it fetched' );
$rw_links = function ( $listing ) {
	return array_filter(
		(array) $listing,
		function ( $what ) {
			return 0 === strpos( $what, 'link ' );
		}
	);
};
ss_assert_same( $rw_links( $rw_seeded ), $rw_links( ss_layout_fs_listing( $rw_plugins ) ), 'after an ordinary sync every link of the sandbox reads as before, the one live holds as a folder included' );
ss_assert_same( 0, $rw_asked, 'an ordinary sync never asks live where its links point' );
ss_assert_same( array(), preg_grep( '/^reset/', array_keys( $rw_job ) ), 'its job holds no key of a reset' );
ss_assert_same( array(), glob( WP_CONTENT_DIR . $re_side_glob ), 'and it parks nothing beside plugins/' );
ss_assert_same( array(), preg_grep( '/^Reset/', ss_layout_engine_logged( $rw_job ) ), 'its log says nothing of a reset' );
ss_assert_same( 1, $re_rollback->invokeArgs( null, array( &$rw_job ) ), 'rolled back, the ordinary sync restores its one directory' );
ss_assert_same( $rw_seeded, ss_layout_fs_listing( $rw_plugins ), 'and plugins/ is as it was, every link included' );
ss_assert_same( array(), preg_grep( '/^reset/', array_keys( $rw_job ) ), 'still without a key of a reset' );
ss_assert_same( array(), glob( WP_CONTENT_DIR . $re_side_glob ), 'and with nothing parked' );
ss_layout_engine_step_end( $rw_job );

// A reset job that expects other operations than the directory gives.
$rw_fields = array(
	'reset'          => true,
	'reset_expected' => array(
		'plugins' => Reset_Layout::fingerprint( array() ),
		'themes'  => Reset_Layout::fingerprint( array() ),
	),
);
$rw_job    = ss_layout_engine_step_job( $rw_answer, $rw_fields );
$rw_result = $rw_plan->invokeArgs( null, array( &$rw_job, $rw_index, 'plugins' ) );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $rw_result ), 'the plan step of a reset fails when the directory is not as the start decided' );
ss_assert_same( 1, $rw_asked, 'it asked live where its links point, afresh' );
ss_assert( empty( $rw_job['working_dirs'] ) && array() === glob( WP_CONTENT_DIR . '/.sandbox-sync-stage-*' ) && array() === glob( WP_CONTENT_DIR . $re_side_glob ), 'before any stage or side directory exists' );
ss_assert_same( $rw_seeded, ss_layout_fs_listing( $rw_plugins ), 'and nothing moved' );
ss_layout_engine_step_end( $rw_job );

// A reset, rolled back after its directory was activated.
$rw_fields['reset_expected']['plugins'] = Reset_Layout::fingerprint( $rw_ops );
$rw_asked                               = 0;
$rw_job                                 = ss_layout_engine_step_job( $rw_answer, $rw_fields );
$rw_result                              = $rw_plan->invokeArgs( null, array( &$rw_job, $rw_index, 'plugins' ) );
ss_assert( is_array( $rw_result ) && empty( $rw_result['skipped'] ), 'the plan step of a reset plans plugins/' );
ss_assert_same( 1, $rw_asked, 'after asking live once where its links point' );
$rw_sides = Reset_Layout::side_paths( WP_CONTENT_DIR, $rw_job['id'], 'plugins' );
ss_assert_same(
	Reset_Layout::new_journal(
		$rw_plugins,
		$rw_sides,
		$rw_ops,
		array(
			array(
				'name'   => 'on-alpha',
				'reason' => 'build_missing',
			),
		)
	),
	isset( $rw_job['reset_links']['plugins'] ) ? $rw_job['reset_links']['plugins'] : null,
	'the job holds the journal: the link live holds as a folder gives way, and the link to a build this host lacks is left alone'
);
ss_assert( is_dir( $rw_sides['new'] ) && is_dir( $rw_sides['old'] ), 'the side directories exist beside plugins/' );
ss_assert( ! array_key_exists( 'reset_pending', $rw_job ), 'and nothing is pending' );
$rw_stage = $rw_job['working_dirs']['plugins']['stage'];
ss_assert( ! is_link( $rw_stage . '/gone-to-folder' ) && is_link( $rw_stage . '/on-alpha' ) && is_link( $rw_stage . '/same' ) && is_link( $rw_stage . '/dev-link' ), 'the stage holds no stand-in for the link that gives way, and one for every link left as it is' );
ss_assert_same( array( 'akismet/extra.php', 'gone-to-folder/gone-to-folder.php' ), ss_layout_engine_transfer( $rw_job, $rw_root . '/live/plugins' ), 'live\'s folder is fetched whole, with the file an ordinary sync fetches' );
ss_assert_same( array( 'own-plugin' ), $rw_job['kept_plugins'], 'the plugin only this sandbox has is kept' );
ss_assert_same( array( 'akismet', 'gone-to-folder' ), $rw_job['synced_plugins_next'], 'and the folder live delivers is to be recorded as synced' );
$rw_own_inode = fileinode( $rw_plugins . '/own-plugin' );
$rw_result    = $re_activate->invokeArgs( null, array( &$rw_job, 'plugins' ) );
ss_assert( is_array( $rw_result ) && false !== strpos( $rw_result['message'], 'Activated validated plugins/' ), 'the activation step validates the stage, moves the link away and swaps the content' );
ss_assert_same( 2, $rw_asked, 'after asking live once more' );
ss_assert( is_dir( $rw_plugins . '/gone-to-folder' ) && ! is_link( $rw_plugins . '/gone-to-folder' ) && 'live\'s folder' === @file_get_contents( $rw_plugins . '/gone-to-folder/gone-to-folder.php' ), 'plugins/ holds live\'s folder where the link was' );
ss_assert_same( 'link ' . ss_layout_text( 'gone-to-folder', 'latest' ), ss_layout_fs_at( $rw_sides['old'] . '/gone-to-folder' ), 'the link is parked' );
ss_assert_same( array( 'link ' . ss_layout_text( 'on-alpha', 'alpha' ), 'link ' . ss_layout_text( 'same', 'latest' ), 'link ' . $rw_root . '/elsewhere' ), array( ss_layout_fs_at( $rw_plugins . '/on-alpha' ), ss_layout_fs_at( $rw_plugins . '/same' ), ss_layout_fs_at( $rw_plugins . '/dev-link' ) ), 'the link left alone, the link both sites agree on and the checkout link are untouched' );
ss_assert_same( $rw_own_inode, fileinode( $rw_plugins . '/own-plugin' ), 'and so is the plugin only this sandbox has' );
ss_assert_same( 'applied', $rw_job['reset_links']['plugins']['state'], 'the journal is applied' );
ss_assert_same( 2, $re_rollback->invokeArgs( null, array( &$rw_job ) ), 'the rollback of the job restores the content, then the link' );
ss_assert_same( $rw_seeded, ss_layout_fs_listing( $rw_plugins ), 'plugins/ is as it was before the reset' );
ss_assert( ! file_exists( $rw_sides['new'] ) && ! file_exists( $rw_sides['old'] ) && 'undone' === $rw_job['reset_links']['plugins']['state'], 'the side directories are gone and the journal is taken back' );
ss_assert_same( array( 'akismet' ), get_option( Sync_Runner::OPT_SYNCED_PLUGINS ), 'the record of what earlier syncs wrote is untouched' );
ss_layout_engine_step_end( $rw_job );

// A reset whose links cannot be parked: something that is no directory has
// the name of a side directory. The plan step returns that error, and queues
// no transfer for a stage that is gone.
$rw_asked = 0;
$rw_job   = ss_layout_engine_step_job( $rw_answer, $rw_fields );
$rw_sides = Reset_Layout::side_paths( WP_CONTENT_DIR, $rw_job['id'], 'plugins' );
file_put_contents( $rw_sides['new'], 'in the way' );
$rw_result = $rw_plan->invokeArgs( null, array( &$rw_job, $rw_index, 'plugins' ) );
ss_assert_same( 'reset_stage_refused', ss_layout_code( $rw_result ), 'the plan step of a reset returns the error of links that cannot be parked' );
ss_assert( empty( $rw_job['working_dirs'] ) && array() === glob( WP_CONTENT_DIR . '/.sandbox-sync-stage-*' ), 'the stage it had made is discarded' );
ss_assert_same( array(), array_values( array_filter( array_column( $rw_job['steps'], 'type' ), function ( $type ) {
	return 'dir_plan' !== $type && 0 === strpos( $type, 'dir_' );
} ) ), 'and no transfer or activation step is queued for the directory' );
ss_assert( is_file( $rw_sides['new'] ) && ! file_exists( $rw_sides['old'] ), 'nothing is parked' );
ss_assert_same( $rw_seeded, ss_layout_fs_listing( $rw_plugins ), 'and nothing moved' );
ss_layout_engine_step_end( $rw_job );

// The same reset, finalized.
$rw_asked  = 0;
$rw_job    = ss_layout_engine_step_job( $rw_answer, $rw_fields );
$rw_result = $rw_plan->invokeArgs( null, array( &$rw_job, $rw_index, 'plugins' ) );
ss_layout_engine_transfer( $rw_job, $rw_root . '/live/plugins' );
$rw_result = $re_activate->invokeArgs( null, array( &$rw_job, 'plugins' ) );
$rw_sides  = Reset_Layout::side_paths( WP_CONTENT_DIR, $rw_job['id'], 'plugins' );
$rw_backup = $rw_job['working_dirs']['plugins']['backup'];
ss_assert( is_array( $rw_result ) && is_link( $rw_sides['old'] . '/gone-to-folder' ) && is_dir( $rw_backup ), 'until the finalize step, the link and the rollback copy are kept' );
// The record of what the sync wrote is stored before what the reset replaced
// is deleted: a worker killed while it deletes leaves a sync that is final.
$rw_at_record                    = array();
$GLOBALS['ss_test_option_store'] = new class( $rw_sides, $rw_backup, $rw_at_record ) {
	/** @var array The side directories of plugins/. */
	private $sides;

	/** @var string The rollback copy of plugins/. */
	private $backup;

	/** @var array What existed when the record of plugins/ was stored. */
	private $seen;

	public function __construct( array $sides, $backup, array &$seen ) {
		$this->sides  = $sides;
		$this->backup = $backup;
		$this->seen   = &$seen;
	}

	public function get( $name, $default_value ) {
		return array_key_exists( $name, $GLOBALS['ss_test_options'] ) ? $GLOBALS['ss_test_options'][ $name ] : $default_value;
	}

	public function update( $name, $value ) {
		if ( Sync_Runner::OPT_SYNCED_PLUGINS === $name ) {
			clearstatcache( true );
			$this->seen[] = array(
				'old'    => is_link( $this->sides['old'] . '/gone-to-folder' ),
				'new'    => is_dir( $this->sides['new'] ),
				'backup' => is_dir( $this->backup ),
			);
		}
		$GLOBALS['ss_test_options'][ $name ] = $value;
		return true;
	}

	public function delete( $name ) {
		unset( $GLOBALS['ss_test_options'][ $name ] );
		return true;
	}

	public function add( $name, $value ) {
		if ( array_key_exists( $name, $GLOBALS['ss_test_options'] ) ) {
			return false;
		}
		$GLOBALS['ss_test_options'][ $name ] = $value;
		return true;
	}
};
try {
	ss_layout_runner( 'finish_finalize' )->invokeArgs( null, array( &$rw_job ) );
} finally {
	unset( $GLOBALS['ss_test_option_store'] );
}
ss_assert_same(
	array(
		array(
			'old'    => true,
			'new'    => true,
			'backup' => true,
		),
	),
	$rw_at_record,
	'when the finalize step stores what the sync wrote to plugins/, the link the reset parked, both side directories and the rollback copy are all still there'
);
ss_assert( ! file_exists( $rw_sides['new'] ) && ! file_exists( $rw_sides['old'] ) && ! file_exists( $rw_backup ), 'finalizing deletes the side directories with the rollback copy' );
ss_assert_same( 'final', $rw_job['reset_links']['plugins']['state'], 'the journal is final' );
$rw_stored = Job::get();
ss_assert( is_array( $rw_stored ) && 'final' === $rw_stored['reset_links']['plugins']['state'], 'in the stored job too' );
ss_assert_same( array( 'akismet', 'gone-to-folder' ), get_option( Sync_Runner::OPT_SYNCED_PLUGINS ), 'the record holds the folder that replaced the link' );
ss_assert( is_file( $rw_plugins . '/gone-to-folder/gone-to-folder.php' ) && is_file( $rw_plugins . '/akismet/extra.php' ) && is_dir( $rw_plugins . '/own-plugin' ), 'plugins/ holds live\'s folder, live\'s file and the sandbox\'s own plugin' );
ss_assert_same( 0, $re_rollback->invokeArgs( null, array( &$rw_job ) ), 'nothing is rolled back after that' );
ss_assert( is_dir( $rw_plugins . '/gone-to-folder' ) && ! is_link( $rw_plugins . '/gone-to-folder' ), 'and the folder stays' );
ss_layout_engine_step_end( $rw_job );

$GLOBALS['ss_test_remote_get'] = null;
ss_test_rmrf( $rw_root );
ss_test_rmrf( $rw_plugins );
ss_test_rmrf( WP_CONTENT_DIR . '/.sandbox-sync-work' );
Auth::disconnect();
ss_test_reset_options();
ss_assert( ! file_exists( $rw_root ) && ! file_exists( $re_root ) && ! file_exists( $rw_plugins ), 'the reset engine fixtures are removed' );
ss_assert_same( array(), glob( WP_CONTENT_DIR . $re_side_glob ), 'and no side directory is left in wp-content' );

// -- What a reset reports --------------------------------------------------------------

/**
 * A job as far as its reports read it: finished or not, with no step and no
 * log file. It is not stored.
 *
 * @param string $status Job status.
 * @param array  $fields More fields: the marker of a reset, what its plan steps decided, its journals.
 * @return array The job.
 */
function ss_layout_report_job( $status, array $fields = array() ) {
	return array_merge(
		array(
			'id'         => 'abcdef012345',
			'status'     => $status,
			'created_at' => time() - 90,
			'steps'      => array(),
			'manifest'   => array( 'site' => array( 'home' => 'https://live.example' ) ),
			'imported'   => array(),
			'options'    => array( 'dirs' => Source_Endpoints::SYNCABLE_DIRS ),
			'error'      => '',
			'error_info' => null,
			'log'        => array(),
		),
		$fields
	);
}

/**
 * The journal of one directory as a report reads it: its state and where its
 * side directories are.
 *
 * @param string $dir   'plugins' or 'themes'.
 * @param string $state Journal state.
 * @return array The journal, with no operation.
 */
function ss_layout_report_journal( $dir, $state ) {
	$journal          = Reset_Layout::new_journal( '/srv/htdocs/wp-content/' . $dir, Reset_Layout::side_paths( '/srv/htdocs/wp-content', 'abcdef012345', $dir ), array(), array() );
	$journal['state'] = $state;
	return $journal;
}

ss_test_section( 'Reset report: the summary of a reset job' );

ss_test_reset_options();
Auth::save_connection( 'https://live.example', 'test-token' );
Auth::set_sandbox_flag( true );

$rr_restored = 'The plugin and theme layout is as it was before the reset.';
$rr_planned  = 'Reset planned: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone.';
$rr_decided  = array(
	'plugins' => array(
		'counts' => array(
			'relinked'         => 2,
			'folders_to_links' => 1,
			'links_to_folders' => 0,
			'links_created'    => 1,
			'left'             => 2,
		),
		'left'   => array(
			array(
				'name'   => 'akismet',
				'reason' => 'build_missing',
			),
			array(
				'name'   => '2024',
				'reason' => 'has_git',
			),
		),
	),
	'themes'  => array(
		'counts' => array(
			'relinked'         => 1,
			'folders_to_links' => 0,
			'links_to_folders' => 1,
			'links_created'    => 0,
			'left'             => 1,
		),
		'left'   => array(
			array(
				'name'   => 'akismet',
				'reason' => 'build_missing',
			),
		),
	),
);
$rr_counts   = array(
	'relinked'         => 3,
	'folders_to_links' => 1,
	'links_to_folders' => 1,
	'links_created'    => 1,
	'left'             => 3,
);
$rr_left     = array(
	array(
		'dir'    => 'plugins',
		'name'   => 'akismet',
		'reason' => 'build_missing',
	),
	array(
		'dir'    => 'plugins',
		'name'   => '2024',
		'reason' => 'has_git',
	),
	array(
		'dir'    => 'themes',
		'name'   => 'akismet',
		'reason' => 'build_missing',
	),
);
$rr_said     = array(
	'Reset: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone.',
	'Left alone, because this sandbox\'s host does not hold the build live uses: plugins/akismet, themes/akismet.',
	'Left alone, because the sandbox folder is a Git checkout: plugins/2024. Remove the folder or its .git to let a reset replace it.',
);
$rr_fields   = array(
	'reset'         => true,
	'reset_decided' => $rr_decided,
);

// An ordinary sync has nothing of a reset to report.
$rr_ordinary = ss_layout_report_job( Job::S_DONE );
ss_assert_same( null, Sync_Runner::reset_summary( $rr_ordinary ), 'an ordinary job has no summary of a reset' );
ss_assert_same( array(), Sync_Runner::reset_outcome_lines( $rr_ordinary ), 'and no sentence of a reset to give' );
$rr_ordinary_failed = ss_layout_report_job( Job::S_FAILED, array( 'rollback_incomplete' => array( 'plugins' ) ) );
ss_assert_same( null, Sync_Runner::reset_summary( $rr_ordinary_failed ), 'nor has an ordinary job that failed, whatever its rollback left' );
ss_assert_same( array(), Sync_Runner::reset_outcome_lines( $rr_ordinary_failed ), 'which says nothing about the layout of plugins and themes' );

// A reset that has not planned a directory yet.
$rr_early = ss_layout_report_job( Job::S_RUNNING, array( 'reset' => true ) );
ss_assert_same(
	array(
		'counts'     => null,
		'left'       => array(),
		'restored'   => null,
		'incomplete' => array(),
	),
	Sync_Runner::reset_summary( $rr_early ),
	'a reset that has decided no directory yet reports no count, and not a count of zero'
);
ss_assert_same( array(), Sync_Runner::reset_outcome_lines( $rr_early ), 'and has no outcome to tell' );

// A reset that went through.
$rr_done = ss_layout_report_job( Job::S_DONE, $rr_fields );
ss_assert_same(
	array(
		'counts'     => $rr_counts,
		'left'       => $rr_left,
		'restored'   => null,
		'incomplete' => array(),
	),
	Sync_Runner::reset_summary( $rr_done ),
	'a finished reset reports the counts of both directories together, and each entry left alone with its directory and the reason'
);
$rr_done_summary = Sync_Runner::reset_summary( $rr_done );
ss_assert_same( '2024', $rr_done_summary['left'][1]['name'], 'a name made of digits is still a string in the summary' );
ss_assert_same( $rr_said, Sync_Runner::reset_outcome_lines( $rr_done ), 'its outcome is the counts in one sentence, then one sentence per reason an entry was left alone, each entry named with its directory' );
ss_assert_same( $rr_said, Sync_Runner::reset_outcome_lines( ss_layout_report_job( Job::S_RUNNING, $rr_fields ) ), 'a reset that is still running tells what it decided so far, and nothing about a rollback' );
ss_assert_same(
	Sync_Runner::reset_summary( $rr_done ),
	Sync_Runner::reset_summary( ss_layout_report_job( Job::S_RUNNING, $rr_fields ), Job::S_DONE ),
	'the status a report is written with stands in for that of the job'
);
// The two statuses say different things of a job whose links were taken back
// while its record still reads as running.
$rr_running_undone = ss_layout_report_job(
	Job::S_RUNNING,
	$rr_fields + array( 'reset_links' => array( 'plugins' => ss_layout_report_journal( 'plugins', 'undone' ) ) )
);
ss_assert_same( null, Sync_Runner::reset_summary( $rr_running_undone )['restored'], 'read with its own status, a job that still runs says nothing about a rollback' );
ss_assert_same( true, Sync_Runner::reset_summary( $rr_running_undone, Job::S_FAILED )['restored'], 'reported as failed, the same job says its layout was restored: the status given is the one that decides' );
ss_assert_same( true, Sync_Runner::reset_summary( $rr_running_undone, Job::S_CANCELLED )['restored'], 'and so it does reported as cancelled' );

// A job that holds the journal of a directory is a reset, with or without the marker.
$rr_journal_only = Job::create(
	Sync_Runner::options_for_reset(),
	1,
	false,
	array( 'reset_links' => array( 'plugins' => ss_layout_report_journal( 'plugins', 'undone' ) ) )
);
ss_assert( ! array_key_exists( 'reset', $rr_journal_only ) && Sync_Runner::is_reset( $rr_journal_only ), 'a job with a journal and no marker is still read as a reset' );
ss_assert_same(
	array(
		'counts'     => null,
		'left'       => array(),
		'restored'   => null,
		'incomplete' => array(),
	),
	Sync_Runner::reset_summary( $rr_journal_only ),
	'and has the summary of one'
);
$rr_journal_only_state = Job::public_state( $rr_journal_only );
ss_assert_same( array( true, array() ), array( isset( $rr_journal_only_state['reset'] ) ? $rr_journal_only_state['reset'] : null, isset( $rr_journal_only_state['reset_notices'] ) ? $rr_journal_only_state['reset_notices'] : null ), 'its public state says it is a reset and carries the notices of one' );
$rr_journal_only['status'] = Job::S_FAILED;
ss_assert_same( array( $rr_restored ), Job::public_state( $rr_journal_only )['reset_notices'], 'once it failed, the notices say the layout was restored' );
ss_layout_forget_job( $rr_journal_only );

// One directory only, and no link to change in it.
$rr_none = ss_layout_report_job(
	Job::S_DONE,
	array(
		'reset'         => true,
		'reset_decided' => array(
			'plugins' => array(
				'counts' => Reset_Layout::counts( array(), array() ),
				'left'   => array(),
			),
		),
	)
);
ss_assert_same( array( 'Reset: no plugin or theme link to change.' ), Sync_Runner::reset_outcome_lines( $rr_none ), 'a reset that found no link to change says so' );

// More entries left alone than a report names.
$rr_many_left = array();
for ( $rr_i = 0; $rr_i < 60; $rr_i++ ) {
	$rr_many_left[] = array(
		'name'   => 'entry-' . $rr_i,
		'reason' => 'build_missing',
	);
}
$rr_many         = ss_layout_report_job(
	Job::S_DONE,
	array(
		'reset'         => true,
		'reset_decided' => array(
			'plugins' => array(
				'counts' => Reset_Layout::counts( array(), array_fill( 0, 160, array() ) ),
				'left'   => $rr_many_left,
			),
			'themes'  => array(
				'counts' => Reset_Layout::counts( array(), $rr_many_left ),
				'left'   => $rr_many_left,
			),
		),
	)
);
$rr_many_summary = Sync_Runner::reset_summary( $rr_many );
ss_assert_same( 220, $rr_many_summary['counts']['left'], 'the count is of every entry left alone' );
ss_assert_same( 2 * Reset_Layout::MAX_LEFT, count( $rr_many_summary['left'] ), 'the entries named are capped per directory' );
ss_assert_same( array( Reset_Layout::MAX_LEFT, Reset_Layout::MAX_LEFT ), array( count( array_keys( array_column( $rr_many_summary['left'], 'dir' ), 'plugins', true ) ), count( array_keys( array_column( $rr_many_summary['left'], 'dir' ), 'themes', true ) ) ), 'at the same number for plugins/ and for themes/' );
$rr_many_lines = Sync_Runner::reset_outcome_lines( $rr_many );
ss_assert_same( 3, count( $rr_many_lines ), 'many entries left alone for one reason still make one sentence, after the counts' );
ss_assert_same( '120 more entries were left alone and are not named here.', end( $rr_many_lines ), 'and a last sentence counts the entries the summary does not hold' );

// A record that is not what this release writes is read without a warning.
$rr_odd = ss_layout_report_job(
	Job::S_DONE,
	array(
		'reset'         => true,
		'reset_decided' => array(
			'plugins'    => array(
				'counts' => 'many',
				'left'   => array( 'akismet', array( 'name' => 7 ), array( 'name' => 'kept', 'reason' => 'has_git' ) ),
			),
			'themes'     => 'nothing',
			'mu-plugins' => $rr_decided['plugins'],
		),
		'reset_links'   => 'none',
	)
);
ss_assert_same(
	array(
		'counts'     => Reset_Layout::counts( array(), array() ),
		'left'       => array(
			array(
				'dir'    => 'plugins',
				'name'   => 'kept',
				'reason' => 'has_git',
			),
		),
		'restored'   => null,
		'incomplete' => array(),
	),
	Sync_Runner::reset_summary( $rr_odd ),
	'a record with values of the wrong kind is read for what it holds: counts read as zero, entries without a name and a reason dropped, and no directory but plugins/ and themes/'
);

ss_test_section( 'Reset report: a reset that failed or was cancelled' );

foreach ( array( Job::S_FAILED, Job::S_CANCELLED ) as $rr_status ) {
	$rr_back = ss_layout_report_job(
		$rr_status,
		$rr_fields + array(
			'reset_links' => array(
				'plugins' => ss_layout_report_journal( 'plugins', 'undone' ),
				'themes'  => ss_layout_report_journal( 'themes', 'undone' ),
			),
		)
	);
	ss_assert_same(
		array(
			'counts'     => $rr_counts,
			'left'       => $rr_left,
			'restored'   => true,
			'incomplete' => array(),
		),
		Sync_Runner::reset_summary( $rr_back ),
		"a {$rr_status} reset whose links were all taken back reports the layout as restored"
	);
	ss_assert_same( array_merge( array( $rr_planned ), array_slice( $rr_said, 1 ), array( $rr_restored ) ), Sync_Runner::reset_outcome_lines( $rr_back ), "and says so after what it had decided, with its counts worded as planned: none of those entries is changed ({$rr_status})" );
	ss_assert_same( false, Sync_Runner::reset_line_warns( $rr_planned ), "the planned counts are no warning ({$rr_status})" );
	ss_assert_same(
		'Reset planned: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone',
		Sync_Runner::report_plugins_text(
			array(
				'status' => $rr_status,
				'reset'  => Sync_Runner::reset_summary( $rr_back ),
			)
		),
		"with no plugin comparison, the history cell of such a reset holds the planned counts alone ({$rr_status})"
	);
}

// Stopped before any directory was planned: nothing was moved.
$rr_stopped_early = ss_layout_report_job( Job::S_FAILED, array( 'reset' => true ) );
ss_assert_same( true, Sync_Runner::reset_summary( $rr_stopped_early )['restored'], 'a reset that failed before it planned a directory left the layout as it was' );
ss_assert_same( array( $rr_restored ), Sync_Runner::reset_outcome_lines( $rr_stopped_early ), 'and says that alone: it gives no count it never decided' );

// Stopped with links parked and none moved.
$rr_parked = ss_layout_report_job(
	Job::S_CANCELLED,
	$rr_fields + array( 'reset_links' => array( 'plugins' => ss_layout_report_journal( 'plugins', 'planned' ) ) )
);
ss_assert_same( true, Sync_Runner::reset_summary( $rr_parked )['restored'], 'a journal that was only planned moved nothing: the layout is as it was' );

// A directory whose links could not all be taken back.
$rr_themes_journal = ss_layout_report_journal( 'themes', 'applied' );
$rr_kept           = ss_layout_report_job(
	Job::S_FAILED,
	$rr_fields + array(
		'reset_links'         => array(
			'plugins' => ss_layout_report_journal( 'plugins', 'undone' ),
			'themes'  => $rr_themes_journal,
		),
		'rollback_incomplete' => array( 'themes' ),
	)
);
ss_assert_same( array( false, array( 'themes' ) ), array( Sync_Runner::reset_summary( $rr_kept )['restored'], Sync_Runner::reset_summary( $rr_kept )['incomplete'] ), 'a reset that could not take back the links of themes/ reports that directory as not restored' );
$rr_kept_lines = Sync_Runner::reset_outcome_lines( $rr_kept );
ss_assert_same( $rr_said, array_slice( $rr_kept_lines, 0, 3 ), 'its outcome starts like any other: entries may really be changed, so the counts are not worded as planned' );
ss_assert_same( 4, count( $rr_kept_lines ), 'and ends with one sentence for the directory' );
$rr_kept_last = (string) end( $rr_kept_lines );
ss_assert( false !== strpos( $rr_kept_last, 'themes/' ) && false !== strpos( $rr_kept_last, $rr_themes_journal['old'] ) && false !== strpos( $rr_kept_last, $rr_themes_journal['new'] ), 'which names the directory and both side directories that hold its parked entries' );
ss_assert( false === strpos( $rr_kept_last, 'plugins/' ), 'and not the directory that was put back' );
ss_assert( ! in_array( $rr_restored, $rr_kept_lines, true ), 'it does not say the layout was restored' );

// The same while the journal says the links are still being applied.
$rr_applying = ss_layout_report_job(
	Job::S_FAILED,
	array(
		'reset'       => true,
		'reset_links' => array( 'plugins' => ss_layout_report_journal( 'plugins', 'applying' ) ),
	)
);
ss_assert_same( array( false, array( 'plugins' ) ), array( Sync_Runner::reset_summary( $rr_applying )['restored'], Sync_Runner::reset_summary( $rr_applying )['incomplete'] ), 'a failed reset whose journal is still applying may hold moved entries: the directory is not reported as restored' );

// Nothing has tried to take those entries back yet: a start that takes over a
// stopped job writes its report before any directory is rolled back when the
// database could not be. No log line names an entry that could not be put back.
ss_assert_same( array( 'plugins' ), isset( Sync_Runner::reset_summary( $rr_applying )['pending'] ) ? Sync_Runner::reset_summary( $rr_applying )['pending'] : null, 'a directory no rollback was tried for is reported as still to be put back' );
$rr_applying_journal = $rr_applying['reset_links']['plugins'];
$rr_applying_lines   = Sync_Runner::reset_outcome_lines( $rr_applying );
$rr_applying_last    = (string) end( $rr_applying_lines );
ss_assert_same( 1, count( $rr_applying_lines ), 'its outcome is one sentence for the directory' );
ss_assert( false !== strpos( $rr_applying_last, 'plugins/' ) && false !== strpos( $rr_applying_last, $rr_applying_journal['old'] ) && false !== strpos( $rr_applying_last, $rr_applying_journal['new'] ), 'which names the directory and both side directories that hold its entries' );
ss_assert( false !== strpos( $rr_applying_last, 'not back yet' ) && false !== strpos( $rr_applying_last, 'next sync or reset to start puts them back' ), 'and says the next start puts them back' );
ss_assert( false === strpos( $rr_applying_last, 'log' ) && false === strpos( $rr_applying_last, 'was not restored' ), 'it does not send the person to a log line that was never written' );
foreach ( array( 'applying', 'applied' ) as $rr_state ) {
	$rr_untried = ss_layout_report_job(
		Job::S_CANCELLED,
		$rr_fields + array(
			'reset_links' => array(
				'plugins' => ss_layout_report_journal( 'plugins', 'undone' ),
				'themes'  => ss_layout_report_journal( 'themes', $rr_state ),
			),
		)
	);
	ss_assert_same(
		array( false, array( 'themes' ), array( 'themes' ) ),
		array( Sync_Runner::reset_summary( $rr_untried )['restored'], Sync_Runner::reset_summary( $rr_untried )['incomplete'], isset( Sync_Runner::reset_summary( $rr_untried )['pending'] ) ? Sync_Runner::reset_summary( $rr_untried )['pending'] : null ),
		"only the directory whose journal is {$rr_state} with no rollback tried is still to be put back"
	);
}
// A rollback that was tried and could not finish is not one that is still to come.
$rr_tried_journal               = ss_layout_report_journal( 'plugins', 'applied' );
$rr_tried_journal['incomplete'] = array( 'to-folder' );
$rr_tried                       = ss_layout_report_job(
	Job::S_FAILED,
	array(
		'reset'       => true,
		'reset_links' => array( 'plugins' => $rr_tried_journal ),
	)
);
ss_assert( array( 'plugins' ) === Sync_Runner::reset_summary( $rr_tried )['incomplete'] && ! array_key_exists( 'pending', Sync_Runner::reset_summary( $rr_tried ) ), 'a journal that names an entry the rollback could not put back is incomplete, not still to come' );
ss_assert( false !== strpos( (string) current( Sync_Runner::reset_outcome_lines( $rr_tried ) ), 'was not restored' ), 'and its outcome says the layout was not restored' );
ss_assert( ! array_key_exists( 'pending', Sync_Runner::reset_summary( $rr_kept ) ), 'nor is a directory the job lists as not rolled back whole' );
foreach (
	array(
		'finished'                  => $rr_done,
		'rolled back'               => $rr_back,
		'stopped before its plan'   => $rr_stopped_early,
		'stopped with links parked' => $rr_parked,
	) as $rr_how => $rr_settled
) {
	ss_assert( ! array_key_exists( 'pending', Sync_Runner::reset_summary( $rr_settled ) ), 'a reset with nothing left to put back has no such list: ' . $rr_how );
}

// The links were taken back, but the content of the directory was not.
$rr_content = ss_layout_report_job(
	Job::S_FAILED,
	$rr_fields + array(
		'reset_links'         => array( 'plugins' => ss_layout_report_journal( 'plugins', 'undone' ) ),
		'rollback_incomplete' => array( 'uploads', 'plugins', 'plugins' ),
	)
);
ss_assert_same( array( false, array( 'plugins' ) ), array( Sync_Runner::reset_summary( $rr_content )['restored'], Sync_Runner::reset_summary( $rr_content )['incomplete'] ), 'a directory of the layout whose content rollback could not finish is not reported as restored, once, and no other directory is named' );
$rr_content_lines = Sync_Runner::reset_outcome_lines( $rr_content );
$rr_content_last  = (string) end( $rr_content_lines );
ss_assert( 4 === count( $rr_content_lines ) && false !== strpos( $rr_content_last, 'plugins/' ) && false !== strpos( $rr_content_last, 'log' ) && false === strpos( $rr_content_last, Reset_Layout::SIDE_PREFIX ), 'with no side directory left to name, the sentence sends the person to the log of the sync' );

// A reset that had finished keeps its layout, whatever status it ended with.
$rr_final = ss_layout_report_job(
	Job::S_FAILED,
	$rr_fields + array( 'reset_links' => array( 'plugins' => ss_layout_report_journal( 'plugins', 'final' ) ) )
);
ss_assert_same( array( null, array() ), array( Sync_Runner::reset_summary( $rr_final )['restored'], Sync_Runner::reset_summary( $rr_final )['incomplete'] ), 'a reset whose links are final was not taken back, and nothing of it is incomplete' );
ss_assert_same( $rr_said, Sync_Runner::reset_outcome_lines( $rr_final ), 'so it says neither' );

ss_test_section( 'Reset report: the outcome of a reset run through its plan, its links and a rollback' );

$rr_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$rr_job = $rr_run['job'];
ss_assert_same(
	array(
		'counts'     => array(
			'relinked'         => 2,
			'folders_to_links' => 2,
			'links_to_folders' => 1,
			'links_created'    => 1,
			'left'             => 0,
		),
		'left'       => array(),
		'restored'   => null,
		'incomplete' => array(),
	),
	Sync_Runner::reset_summary( $rr_job ),
	'once its plan step ran, a reset reports what it decided for the directory'
);
ss_assert_same( array( 'Reset: 2 re-pointed, 2 folders to links, 1 link to folder, 1 link created.' ), Sync_Runner::reset_outcome_lines( $rr_job ), 'in the words of the check before the start' );
$re_apply->invokeArgs( null, array( &$rr_job, 'plugins', $re_all_answer ) );
// Something took the name of the link that gave way, then the sync failed.
mkdir( $rr_run['plugins'] . '/to-folder', 0755 );
$rr_job['status'] = Job::S_FAILED;
$re_rollback->invokeArgs( null, array( &$rr_job ) );
ss_assert_same( array( false, array( 'plugins' ) ), array( Sync_Runner::reset_summary( $rr_job )['restored'], Sync_Runner::reset_summary( $rr_job )['incomplete'] ), 'a rollback that could not put a link back leaves the reset reporting plugins/ as not restored' );
$rr_job_lines = Sync_Runner::reset_outcome_lines( $rr_job );
$rr_job_last  = (string) end( $rr_job_lines );
ss_assert_same( 'Reset: 2 re-pointed, 2 folders to links, 1 link to folder, 1 link created.', $rr_job_lines[0], 'while a link is not back, the counts read as they did' );
ss_assert( 2 === count( $rr_job_lines ) && false !== strpos( $rr_job_last, 'plugins/' ) && false !== strpos( $rr_job_last, $rr_run['sides']['old'] ) && false !== strpos( $rr_job_last, $rr_run['sides']['new'] ), 'and its outcome names the side directories that still hold the parked link' );
ss_assert( is_link( $rr_run['sides']['old'] . '/to-folder' ), 'which is where the link is' );
ss_assert( ! array_key_exists( 'pending', Sync_Runner::reset_summary( $rr_job ) ), 'the rollback was tried: the directory is not one that is still to be put back' );
// The person frees the name, and the rollback runs again: the next start
// does that for the record of a reset that stopped.
rmdir( $rr_run['plugins'] . '/to-folder' );
$re_rollback->invokeArgs( null, array( &$rr_job ) );
ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'a rollback that runs again once the name is free puts the link back' );
ss_assert( 'undone' === $rr_job['reset_links']['plugins']['state'] && ! file_exists( $rr_run['sides']['old'] ) && ! file_exists( $rr_run['sides']['new'] ), 'its journal is undone and the side directories are gone' );
ss_assert( empty( $rr_job['rollback_incomplete'] ), 'the job no longer lists plugins/ as not rolled back whole' );
ss_assert_same( array( 'state', 'release', 'target', 'new', 'old', 'ops', 'left' ), array_keys( $rr_job['reset_links']['plugins'] ), 'and the journal keeps no note of the rollback that could not finish' );
ss_assert_same( array( true, array() ), array( Sync_Runner::reset_summary( $rr_job )['restored'], Sync_Runner::reset_summary( $rr_job )['incomplete'] ), 'the reset now reports the layout as restored' );
ss_assert_same( array( 'Reset planned: 2 re-pointed, 2 folders to links, 1 link to folder, 1 link created.', $rr_restored ), Sync_Runner::reset_outcome_lines( $rr_job ), 'and its outcome says so, with no directory left to name and the counts as what was planned' );
$rr_state = Job::public_state( $rr_job );
ss_assert_same( $rr_restored, end( $rr_state['reset_notices'] ), 'which is what the page and the command line are told' );
ss_layout_engine_end( $rr_run );

// The same through a start: it puts the parked link back, and is then refused
// for a reason of its own. The record of the reset stays, and is what the
// page and `status` read.
$rr_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$rr_job = $rr_run['job'];
$re_apply->invokeArgs( null, array( &$rr_job, 'plugins', $re_all_answer ) );
mkdir( $rr_run['plugins'] . '/to-folder', 0755 );
$rr_job['status'] = Job::S_FAILED;
$re_rollback->invokeArgs( null, array( &$rr_job ) );
Job::save( $rr_job );
Job::release_slice_lock();
$rr_state = Job::public_state( Job::get() );
ss_assert( false !== strpos( (string) end( $rr_state['reset_notices'] ), 'was not restored' ), 'the stored record of a reset whose link could not return says plugins/ was not restored' );
rmdir( $rr_run['plugins'] . '/to-folder' );
$rr_refused = Sync_Runner::start_job(
	array(
		'db'              => false,
		'dirs'            => array(),
		'skip_disk_check' => true,
	),
	false,
	1,
	'page'
);
ss_assert_same( 'nothing_selected', ss_layout_code( $rr_refused ), 'a start that selects nothing is refused' );
ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'after it put the link back: plugins/ is as it was before the reset' );
$rr_stored = Job::get();
ss_assert( is_array( $rr_stored ) && $rr_job['id'] === $rr_stored['id'] && 'undone' === $rr_stored['reset_links']['plugins']['state'] && empty( $rr_stored['rollback_incomplete'] ), 'the record of the reset stays, with its journal undone and no directory listed as not rolled back whole' );
$rr_state = Job::public_state( $rr_stored );
ss_assert_same( $rr_restored, end( $rr_state['reset_notices'] ), 'and now tells the page and the command line that the layout was restored' );
ss_layout_engine_end( $rr_run );

// The same, in a directory whose content could not be put back either: that
// part is not made good by the links returning.
$rr_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$rr_job = $rr_run['job'];
$re_apply->invokeArgs( null, array( &$rr_job, 'plugins', $re_all_answer ) );
mkdir( $rr_run['plugins'] . '/to-folder', 0755 );
$rr_job['status']              = Job::S_FAILED;
$rr_job['rollback_incomplete'] = array( 'plugins' );
$re_rollback->invokeArgs( null, array( &$rr_job ) );
ss_assert( 'applied' === $rr_job['reset_links']['plugins']['state'] && array( 'plugins' ) === $rr_job['rollback_incomplete'], 'a directory the content rollback had listed is listed once when its links cannot all return either' );
rmdir( $rr_run['plugins'] . '/to-folder' );
$re_rollback->invokeArgs( null, array( &$rr_job ) );
ss_assert( 'undone' === $rr_job['reset_links']['plugins']['state'] && array( 'plugins' ) === $rr_job['rollback_incomplete'], 'once its links are back, the directory stays listed for its content' );
ss_assert_same( array( false, array( 'plugins' ) ), array( Sync_Runner::reset_summary( $rr_job )['restored'], Sync_Runner::reset_summary( $rr_job )['incomplete'] ), 'and the reset still reports plugins/ as not restored' );
$rr_job_lines = Sync_Runner::reset_outcome_lines( $rr_job );
ss_assert( false !== strpos( (string) end( $rr_job_lines ), 'log' ), 'sending the person to the log of the sync, which names what the content rollback kept' );
ss_layout_engine_end( $rr_run );

// The same reset, failed and rolled back whole.
$rr_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$rr_job = $rr_run['job'];
$re_apply->invokeArgs( null, array( &$rr_job, 'plugins', $re_all_answer ) );
$rr_job['status'] = Job::S_FAILED;
$re_rollback->invokeArgs( null, array( &$rr_job ) );
ss_assert_same( $rr_run['seeded'], ss_layout_fs_listing( $rr_run['plugins'] ), 'a failed reset put every entry of plugins/ back' );
ss_assert_same( array( 'Reset planned: 2 re-pointed, 2 folders to links, 1 link to folder, 1 link created.', $rr_restored ), Sync_Runner::reset_outcome_lines( $rr_job ), 'and its outcome gives the counts as planned, then says the layout was restored' );
ss_layout_engine_end( $rr_run );

// And finalized.
$rr_run = ss_layout_engine_plan(
	$re_root,
	$re_all_answer,
	array(
		'ops'    => $re_all_ops,
		'staged' => false,
	)
);
$rr_job = $rr_run['job'];
$re_apply->invokeArgs( null, array( &$rr_job, 'plugins', $re_all_answer ) );
$re_finalize->invokeArgs( null, array( &$rr_job ) );
$rr_job['status'] = Job::S_DONE;
ss_assert_same( array( 'Reset: 2 re-pointed, 2 folders to links, 1 link to folder, 1 link created.' ), Sync_Runner::reset_outcome_lines( $rr_job ), 'a reset that went through tells its counts and nothing about a rollback' );
ss_layout_engine_end( $rr_run );

ss_test_section( 'Reset report: the report and the history of a reset' );

$rr_write   = ss_layout_runner( 'write_report' );
$rr_changes = array(
	'version_changes' => 2,
	'channel'         => 'Alpha',
);

// An ordinary sync: its report is what it was before there was a reset.
$rr_plain_changes = $rr_changes + array( 'kept_symlinks' => 14 );
$rr_write->invoke( null, ss_layout_report_job( Job::S_DONE, array( 'plugin_changes' => $rr_plain_changes ) ) );
$rr_report  = get_option( Sync_Runner::OPT_LAST_REPORT );
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
ss_assert( is_array( $rr_report ) && array() === preg_grep( '/^reset/', array_keys( $rr_report ) ), 'the report of an ordinary sync has no key of a reset' );
ss_assert( is_array( $rr_history ) && 1 === count( $rr_history ) && array() === preg_grep( '/^reset/', array_keys( $rr_history[0] ) ), 'nor has its history entry' );
ss_assert_same( '2 changed version, 14 kept as symlinks; sandbox release channel: Alpha', Sync_Runner::report_plugins_text( $rr_report ), 'its history cell reads as before' );
ss_assert_same( array(), Sync_Runner::reset_report_lines( $rr_report ), 'with nothing under it' );
$rr_write->invoke( null, ss_layout_report_job( Job::S_FAILED, array( 'rollback_incomplete' => array( 'plugins' ) ) ), 'failed' );
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
ss_assert( array() === preg_grep( '/^reset/', array_keys( $rr_history[1] ) ), 'an ordinary sync that failed reports no key of a reset either' );
ss_assert_same( '', Sync_Runner::report_plugins_text( $rr_history[1] ), 'a report with no plugin comparison and no reset has nothing for the cell' );
ss_assert_same( array(), Sync_Runner::reset_report_lines( $rr_history[1] ), 'and nothing under it' );
ss_assert_same( array( '', array() ), array( Sync_Runner::report_plugins_text( null ), Sync_Runner::reset_report_lines( 'not a report' ) ), 'a history entry that is no report is read as one with nothing to say' );
ss_assert_same(
	'2 planned to change version, 14 kept as symlinks; sandbox release channel: Alpha',
	Sync_Runner::report_plugins_text(
		array(
			'status'         => Job::S_FAILED,
			'plugin_changes' => $rr_plain_changes,
		)
	),
	'the cell of an ordinary sync that failed reads as before as well'
);
ss_assert_same(
	'2 changed version, 14 kept as symlinks; sandbox release channel: Alpha',
	Sync_Runner::report_plugins_text(
		array(
			'status'         => Job::S_FAILED,
			'plugin_changes' => $rr_plain_changes,
		),
		Job::S_DONE
	),
	'a status given with the report is the one the cell is worded for'
);

// A reset that went through. The finalize step writes the report while the job
// still runs. The manifest step read the sandbox's channel while its links
// pointed at alpha builds; the reset has put them on the builds live uses since.
ss_test_reset_options();
$rr_site = sys_get_temp_dir() . '/ss-reset-report-' . bin2hex( random_bytes( 4 ) );
mkdir( $rr_site . '/plugins', 0755, true );
mkdir( $rr_site . '/themes', 0755 );
symlink( ss_layout_text( 'newspack-plugin', 'latest' ), $rr_site . '/plugins/newspack-plugin' );
symlink( ss_layout_text( 'newspack-theme', 'latest', 'themes' ), $rr_site . '/themes/newspack-theme' );
$rr_reset_job = ss_layout_report_job( Job::S_RUNNING, $rr_fields + array( 'plugin_changes' => $rr_changes ) );
$rr_write->invoke( null, $rr_reset_job, 'done', $rr_site );
$rr_report  = get_option( Sync_Runner::OPT_LAST_REPORT );
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
ss_assert_same( Sync_Runner::reset_summary( $rr_done ), isset( $rr_report['reset'] ) ? $rr_report['reset'] : null, 'the report of a finished reset carries its summary' );
ss_assert_same( Sync_Runner::reset_summary( $rr_done ), isset( $rr_history[0]['reset'] ) ? $rr_history[0]['reset'] : null, 'and so does its history entry' );
ss_assert_same( '2 changed version; Reset: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone; sandbox release channel: Release', Sync_Runner::report_plugins_text( $rr_report ), 'its history cell gives the counts of the reset where an ordinary sync counts the links it kept, and the channel the reset left the sandbox on' );
ss_assert_same( array_slice( $rr_said, 1 ), Sync_Runner::reset_report_lines( $rr_report ), 'and under it the entries left alone, by name and reason' );
// The lines are text, not markup. A name that carries the characters of a
// tag reaches the cell without them, and the history table escapes each line
// where it prints it all the same.
$rr_markup = json_decode( str_replace( '"2024"', '"<b>2024"', (string) wp_json_encode( $rr_report ) ), true );
ss_assert_same( 'Left alone, because the sandbox folder is a Git checkout: plugins/?b?2024. Remove the folder or its .git to let a reset replace it.', Sync_Runner::reset_report_lines( $rr_markup )[1], 'a name stored with the characters of a tag is given to the history cell without them' );
$rr_page_source = (string) file_get_contents( SANDBOX_SYNC_TEST_MU_DIR . '/class-admin-page.php' );
ss_assert( false !== strpos( $rr_page_source, "foreach ( Sync_Runner::reset_report_lines( \$report ) as \$reset_line ) {\n\t\t\t\t\t\t\t\t\t\t\t\techo '<br><small>' . esc_html( \$reset_line ) . '</small>';\n" ), 'the history table prints each of those lines escaped, on a line of its own under the counts' );
ss_assert_same( 2, substr_count( $rr_page_source, '$reset_line' ), 'and prints a line of a reset nowhere else' );
ss_assert_same(
	array(
		'version_changes' => 2,
		'channel'         => 'Release',
	),
	isset( $rr_history[0]['plugin_changes'] ) ? $rr_history[0]['plugin_changes'] : null,
	'the history entry holds the channel read once the links were final, not the one from before the reset'
);
ss_assert_same( '2 changed version; Reset: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone; sandbox release channel: Release', Sync_Runner::report_plugins_text( $rr_report, Job::S_DONE ), 'which is also what `status` prints for the last sync' );

// A reset that left a link on another channel reports the one the sandbox is on.
symlink( ss_layout_text( 'newspack-blocks', 'canary' ), $rr_site . '/plugins/newspack-blocks' );
$rr_write->invoke( null, $rr_reset_job, 'done', $rr_site );
ss_assert_same( 'Canary', get_option( Sync_Runner::OPT_LAST_REPORT )['plugin_changes']['channel'], 'the channel of a finished reset is read from the links as they are, an entry left alone included' );
unlink( $rr_site . '/plugins/newspack-blocks' );

// Only a reset that went through has its channel read again.
$rr_write->invoke( null, ss_layout_report_job( Job::S_RUNNING, array( 'plugin_changes' => $rr_plain_changes ) ), 'done', $rr_site );
ss_assert_same( $rr_plain_changes, get_option( Sync_Runner::OPT_LAST_REPORT )['plugin_changes'], 'an ordinary sync keeps the channel its manifest step recorded: it changes no link' );
$rr_write->invoke(
	null,
	ss_layout_report_job(
		Job::S_FAILED,
		$rr_fields + array(
			'plugin_changes' => $rr_changes,
			'reset_links'    => array( 'plugins' => ss_layout_report_journal( 'plugins', 'undone' ) ),
		)
	),
	'failed',
	$rr_site
);
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
ss_assert_same( $rr_changes, end( $rr_history )['plugin_changes'], 'a reset that failed keeps the channel from before it: that is the one its rollback put back' );

// No link of the sandbox names a channel once the reset is through.
unlink( $rr_site . '/plugins/newspack-plugin' );
unlink( $rr_site . '/themes/newspack-theme' );
$rr_write->invoke( null, $rr_reset_job, 'done', $rr_site );
$rr_report = get_option( Sync_Runner::OPT_LAST_REPORT );
ss_assert_same( '2 changed version; Reset: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone', Sync_Runner::report_plugins_text( $rr_report ), 'a finished reset that left no link on a channel names none, whatever the sandbox was on before' );
ss_test_rmrf( $rr_site );
ss_assert( ! file_exists( $rr_site ), 'the sandbox of the report is removed' );

// A reset whose live plugin list could not be read still has its cell.
$rr_unread = ss_layout_report_job( Job::S_DONE, $rr_fields );
$rr_write->invoke( null, $rr_unread );
$rr_report = get_option( Sync_Runner::OPT_LAST_REPORT );
ss_assert_same( 'Reset: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone', Sync_Runner::report_plugins_text( $rr_report ), 'with no plugin comparison, the cell of a reset holds its counts alone' );

// A reset that failed and was rolled back.
$rr_failed_job = ss_layout_report_job(
	Job::S_FAILED,
	$rr_fields + array(
		'plugin_changes' => $rr_changes,
		'reset_links'    => array( 'plugins' => ss_layout_report_journal( 'plugins', 'undone' ) ),
	)
);
$rr_write->invoke( null, $rr_failed_job, 'failed' );
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
$rr_entry   = end( $rr_history );
ss_assert_same( Sync_Runner::reset_summary( $rr_failed_job ), isset( $rr_entry['reset'] ) ? $rr_entry['reset'] : null, 'the history entry of a failed reset carries its summary' );
ss_assert_same( true, isset( $rr_entry['reset']['restored'] ) ? $rr_entry['reset']['restored'] : null, 'which says the layout was restored' );
ss_assert_same( '2 planned to change version; Reset planned: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone; sandbox release channel: Alpha', Sync_Runner::report_plugins_text( $rr_entry ), 'its cell gives what the reset had decided as planned, like the version changes beside it' );
ss_assert_same( array_merge( array_slice( $rr_said, 1 ), array( $rr_restored ) ), Sync_Runner::reset_report_lines( $rr_entry ), 'and under it the entries left alone, then that the layout was restored' );
ss_assert( is_array( get_option( Sync_Runner::OPT_LAST_REPORT ) ) && Job::S_DONE === get_option( Sync_Runner::OPT_LAST_REPORT )['status'], 'a failed reset does not replace the last report' );

// A reset whose rollback could not finish.
$rr_write->invoke( null, $rr_kept, 'failed' );
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
$rr_entry   = end( $rr_history );
ss_assert_same( array( 'themes' ), isset( $rr_entry['reset']['incomplete'] ) ? $rr_entry['reset']['incomplete'] : null, 'the history entry of a reset that could not take a directory back names it' );
ss_assert_same( 'Reset: 3 re-pointed, 1 folder to link, 1 link to folder, 1 link created, 3 left alone', Sync_Runner::report_plugins_text( $rr_entry ), 'its cell keeps the counts as they read for a finished reset: some of those entries may be changed' );
$rr_entry_lines = Sync_Runner::reset_report_lines( $rr_entry );
$rr_entry_last  = (string) end( $rr_entry_lines );
ss_assert( 3 === count( $rr_entry_lines ) && false !== strpos( $rr_entry_last, 'themes/' ) && false !== strpos( $rr_entry_last, 'log' ) && ! in_array( $rr_restored, $rr_entry_lines, true ), 'and the line under its cell names the directory and sends the person to the log of the sync' );

// A reset whose report is written before anything tried to take its links back.
$rr_write->invoke( null, $rr_applying, 'failed' );
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
$rr_entry   = end( $rr_history );
ss_assert_same( array( array( 'plugins' ), array( 'plugins' ) ), array( isset( $rr_entry['reset']['incomplete'] ) ? $rr_entry['reset']['incomplete'] : null, isset( $rr_entry['reset']['pending'] ) ? $rr_entry['reset']['pending'] : null ), 'the history entry of a reset whose links no rollback was tried for names the directory as still to be put back' );
$rr_entry_lines = Sync_Runner::reset_report_lines( $rr_entry );
$rr_entry_last  = (string) end( $rr_entry_lines );
ss_assert( 1 === count( $rr_entry_lines ) && false !== strpos( $rr_entry_last, 'plugins/' ) && false !== strpos( $rr_entry_last, 'next sync or reset to start puts back' ), 'the line under its cell names the directory and says the next start puts its entries back' );
ss_assert( false === strpos( $rr_entry_last, 'log' ) && false === strpos( $rr_entry_last, 'was not restored' ) && ! in_array( $rr_restored, $rr_entry_lines, true ), 'it points to no log line, and does not say the layout was restored either' );

// A job taken over while its record still reads as running is reported as failed.
$rr_write->invoke( null, $rr_running_undone, 'failed' );
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
$rr_entry   = end( $rr_history );
ss_assert_same( array( 'failed', true ), array( $rr_entry['status'], isset( $rr_entry['reset']['restored'] ) ? $rr_entry['reset']['restored'] : null ), 'the summary in a report is read with the status the report is written with, not the one the job still holds' );
$rr_entry_lines = Sync_Runner::reset_report_lines( $rr_entry );
ss_assert_same( $rr_restored, end( $rr_entry_lines ), 'so its history entry says the layout was restored' );

// A reset that failed before it planned a directory.
$rr_write->invoke( null, $rr_stopped_early, 'failed' );
$rr_history = get_option( Sync_Runner::OPT_HISTORY );
$rr_entry   = end( $rr_history );
ss_assert_same( '', Sync_Runner::report_plugins_text( $rr_entry ), 'a reset that decided nothing has no count for its cell' );
ss_assert_same( array( $rr_restored ), Sync_Runner::reset_report_lines( $rr_entry ), 'and one line under it: the layout is as it was' );

// A summary in a stored report that is not what this release writes.
ss_assert_same(
	array( '', array() ),
	array(
		Sync_Runner::report_plugins_text( array( 'reset' => true ) ),
		Sync_Runner::reset_report_lines( array( 'reset' => 'yes' ) ),
	),
	'a report whose reset key holds no summary is read as that of an ordinary sync'
);
ss_assert_same(
	array( 'Left alone, because the sandbox folder is a Git checkout: plugins/kept. Remove the folder or its .git to let a reset replace it.' ),
	Sync_Runner::reset_report_lines(
		array(
			'status' => Job::S_DONE,
			'reset'  => array(
				'counts'     => 'many',
				'left'       => array(
					'akismet',
					array(
						'dir'    => 'uploads',
						'name'   => 'x',
						'reason' => 'has_git',
					),
					array(
						'dir'    => 'plugins',
						'name'   => 'kept',
						'reason' => 'has_git',
					),
				),
				'restored'   => 'no',
				'incomplete' => 'themes',
			),
		)
	),
	'a summary with values of the wrong kind is read for the entries it holds, without a warning'
);

ss_test_rmrf( $re_root );
ss_test_rmrf( WP_CONTENT_DIR . '/.sandbox-sync-work' );
Auth::disconnect();
ss_test_reset_options();
ss_assert( ! file_exists( $re_root ), 'the reset report fixtures are removed' );
ss_assert_same( array(), glob( WP_CONTENT_DIR . $re_side_glob ), 'and no side directory is left in wp-content' );

ss_test_section( 'Reset from the command line: the flags a reset is given with' );

// The flags of `wp sandbox-sync run`, read from its docblock in the order it
// lists them: that is the order a refusal goes by, and a flag added to the
// command later is covered here without being named.
$rc_source = (string) file_get_contents( SANDBOX_SYNC_TEST_MU_DIR . '/class-cli.php' );
$rc_start  = strpos( $rc_source, 'Runs a sync from the connected source site' );
$rc_end    = strpos( $rc_source, 'public function run(' );
ss_assert( false !== $rc_start && false !== $rc_end && $rc_start < $rc_end, 'the docblock of the run command is found' );
preg_match_all( '/^\t \* \[--([a-z-]+)/m', substr( $rc_source, (int) $rc_start, (int) $rc_end - (int) $rc_start ), $rc_matches );
$rc_documented = $rc_matches[1];
ss_assert( in_array( 'reset', $rc_documented, true ), 'the run command documents --reset' );
ss_assert( count( $rc_documented ) >= 18 && count( $rc_documented ) === count( array_unique( $rc_documented ) ), 'every flag of the run command is read from its docblock, once' );

$rc_allowed = array( 'reset', 'yes', 'dry-run', 'skip-disk-check' );
ss_assert_same( array(), array_values( array_diff( $rc_allowed, $rc_documented ) ), 'the flags a reset takes are flags of the run command' );
ss_assert_same( null, Sync_Runner::reset_flag_refusal( array( 'reset' => true ) ), 'a reset given alone is not refused' );
ss_assert_same(
	null,
	Sync_Runner::reset_flag_refusal(
		array(
			'reset'           => true,
			'yes'             => true,
			'dry-run'         => true,
			'skip-disk-check' => true,
		)
	),
	'--yes, --dry-run and --skip-disk-check may be given with a reset'
);
ss_assert_same( null, Sync_Runner::reset_flag_refusal( array() ), 'no flag at all is not refused either' );

// What WP-CLI hands the command for a flag as typed: --no-safety arrives as
// safety => false, a flag with a value as that string, a bare flag as true.
$rc_refused = array();
foreach ( $rc_documented as $rc_flag ) {
	if ( in_array( $rc_flag, $rc_allowed, true ) ) {
		continue;
	}
	$rc_negated   = 0 === strpos( $rc_flag, 'no-' );
	$rc_refused[] = array(
		'typed' => $rc_flag,
		'key'   => $rc_negated ? substr( $rc_flag, 3 ) : $rc_flag,
		'value' => $rc_negated ? false : ( false !== strpos( $rc_source, '[--' . $rc_flag . '=<' ) ? 'a,b' : true ),
	);
}
ss_assert( count( $rc_refused ) >= 14, 'every other flag of the run command is one a reset refuses' );
foreach ( $rc_refused as $rc_one ) {
	$rc_error = Sync_Runner::reset_flag_refusal(
		array(
			'yes'          => true,
			$rc_one['key'] => $rc_one['value'],
			'reset'        => true,
		)
	);
	ss_assert( is_wp_error( $rc_error ) && 'reset_flags' === $rc_error->get_error_code(), "--{$rc_one['typed']} with --reset is refused" );
	ss_assert_same( '--reset cannot be combined with --' . $rc_one['typed'] . '.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, "and the refusal names --{$rc_one['typed']} as it was typed" );
}
foreach ( array( 'db-only', 'files-only', 'skip-uploads', 'full', 'audit-uploads', 'adopt-uploads', 'exclude-tables', 'schema-only-tables', 'safety', 'no-safety', 'erase-connections', 'plugins', 'uploads', 'constants' ) as $rc_known ) {
	ss_assert( in_array( $rc_known, array_column( $rc_refused, 'typed' ), true ), "--{$rc_known} is among the flags a reset refuses" );
}

// Several at once: the one the docblock lists first is named, whatever the
// order they were typed in.
$rc_given = array( 'reset' => true );
foreach ( array_reverse( $rc_refused ) as $rc_one ) {
	if ( ! array_key_exists( $rc_one['key'], $rc_given ) ) {
		$rc_given[ $rc_one['key'] ] = $rc_one['value'];
	}
}
$rc_named = array();
$rc_order = array();
foreach ( $rc_refused as $rc_one ) {
	// --safety=<rules> and --no-safety are one key: the first of the two stands for both.
	if ( ! array_key_exists( $rc_one['key'], $rc_given ) ) {
		continue;
	}
	$rc_error   = Sync_Runner::reset_flag_refusal( $rc_given );
	$rc_named[] = is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null;
	$rc_order[] = '--reset cannot be combined with --' . ( false === $rc_given[ $rc_one['key'] ] ? 'no-' : '' ) . $rc_one['key'] . '.';
	unset( $rc_given[ $rc_one['key'] ] );
}
ss_assert_same( $rc_order, $rc_named, 'of several refused flags, the first in the order of the docblock is the one named' );
ss_assert_same( null, Sync_Runner::reset_flag_refusal( $rc_given ), 'and with the last of them gone the reset is accepted' );

// A flag is refused for being there, whatever it holds.
foreach ( array( '', '0', false, null, array(), true ) as $rc_value ) {
	$rc_error = Sync_Runner::reset_flag_refusal(
		array(
			'reset'   => true,
			'plugins' => $rc_value,
		)
	);
	ss_assert( is_wp_error( $rc_error ) && 'reset_flags' === $rc_error->get_error_code(), 'a refused flag is refused with an empty value too: ' . var_export( $rc_value, true ) );
}
$rc_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset' => true,
		'full'  => false,
	)
);
ss_assert_same( '--reset cannot be combined with --no-full.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, 'a flag typed with no- in front is named that way' );
$rc_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset'  => true,
		'safety' => 'emails',
	)
);
ss_assert_same( '--reset cannot be combined with --safety.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, 'a list of safety rules is refused as --safety' );

// What WP-CLI reads for itself is no flag of the run command.
ss_assert_same(
	null,
	Sync_Runner::reset_flag_refusal(
		array(
			'reset' => true,
			'user'  => 'admin',
			'url'   => 'https://sandbox.example',
			'path'  => '/srv/htdocs',
			'debug' => true,
			'quiet' => true,
			'color' => false,
		)
	),
	'the global parameters of WP-CLI are not refused'
);

// Anything else is refused as well: a reset takes nothing it does not know.
$rc_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset'      => true,
		'not-a-flag' => 'x',
		2024         => true,
	)
);
ss_assert( is_wp_error( $rc_error ) && 'reset_flags' === $rc_error->get_error_code(), 'a flag the run command does not have is refused with a reset' );
ss_assert_same( '--reset cannot be combined with --not-a-flag.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, 'and named' );
$rc_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset'      => true,
		'not-a-flag' => 'x',
		'uploads'    => '2024',
	)
);
ss_assert_same( '--reset cannot be combined with --uploads.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, 'a flag of the run command is named before one it does not have' );
$rc_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset' => true,
		2024    => true,
	)
);
ss_assert_same( '--reset cannot be combined with --2024.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, 'a flag made of digits is named as it was typed' );

// A flag that needs a value and is typed without one (--plugins) never
// reaches the command: WP-CLI warns, and drops it from what it hands over.
// The flags as typed, which the command passes beside its own, still hold it
// as true.
$rc_valued = array();
foreach ( $rc_refused as $rc_one ) {
	if ( 'a,b' === $rc_one['value'] ) {
		$rc_valued[] = $rc_one['key'];
	}
}
ss_assert( count( $rc_valued ) >= 7, 'the flags of the run command that need a value are read from its docblock' );
foreach ( array( 'exclude-tables', 'schema-only-tables', 'safety', 'erase-connections', 'plugins', 'uploads', 'constants' ) as $rc_known ) {
	ss_assert( in_array( $rc_known, $rc_valued, true ), "--{$rc_known} is among the flags that need a value" );
}
$rc_handed = array(
	'reset' => true,
	'yes'   => true,
);
foreach ( $rc_valued as $rc_key ) {
	$rc_error = Sync_Runner::reset_flag_refusal(
		$rc_handed,
		array(
			'reset' => true,
			$rc_key => true,
			'yes'   => true,
		)
	);
	ss_assert( is_wp_error( $rc_error ) && 'reset_flags' === $rc_error->get_error_code(), "--{$rc_key} typed without its value is refused with a reset, although WP-CLI dropped it" );
	ss_assert_same( '--reset cannot be combined with --' . $rc_key . '.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, "and the refusal names --{$rc_key}" );
}
ss_assert_same( null, Sync_Runner::reset_flag_refusal( $rc_handed, $rc_handed ), 'flags typed as the command got them leave a reset accepted' );
ss_assert_same(
	null,
	Sync_Runner::reset_flag_refusal(
		$rc_handed,
		array(
			'reset'           => true,
			'yes'             => true,
			'dry-run'         => true,
			'skip-disk-check' => true,
			'user'            => 'admin',
		)
	),
	'so do the flags a reset takes and the global parameters of WP-CLI, when only typed'
);
$rc_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset'     => true,
		'constants' => 'WP_DEBUG',
	),
	array(
		'reset'     => true,
		'constants' => 'WP_DEBUG',
		'plugins'   => true,
	)
);
ss_assert_same( '--reset cannot be combined with --plugins.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, 'a flag WP-CLI dropped is named before a later one it handed over' );
$rc_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset' => true,
		'full'  => false,
	),
	array(
		'reset' => true,
		'full'  => true,
	)
);
ss_assert_same( '--reset cannot be combined with --no-full.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, 'for a flag in both, what the command got is what the refusal goes by' );

// A command run from inside another one is handed its own flags, while the
// flags as typed are still those of the outer command. They are no flags of
// this reset: they count only when --reset is among them.
ss_assert_same(
	null,
	Sync_Runner::reset_flag_refusal(
		$rc_handed,
		array(
			'plugins'    => 'akismet',
			'not-a-flag' => true,
		)
	),
	'flags typed for another command, without --reset, do not refuse a reset'
);
ss_assert_same(
	null,
	Sync_Runner::reset_flag_refusal(
		$rc_handed,
		array(
			'reset'   => false,
			'plugins' => true,
		)
	),
	'nor do flags typed with --no-reset'
);
foreach ( array( null, array(), 'plugins', true ) as $rc_typed ) {
	ss_assert_same( null, Sync_Runner::reset_flag_refusal( $rc_handed, $rc_typed ), 'without flags as typed, a reset goes by the flags it was handed: ' . var_export( $rc_typed, true ) );
}
$rc_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset'   => true,
		'uploads' => '2024',
	),
	null
);
ss_assert_same( '--reset cannot be combined with --uploads.', is_wp_error( $rc_error ) ? $rc_error->get_error_message() : null, 'and still refuses one of those' );

// The refusal has a category and a next step of its own, like every code of a reset.
$rc_record = Error_Info::from_wp_error(
	Sync_Runner::reset_flag_refusal(
		array(
			'reset'   => true,
			'plugins' => 'akismet',
		)
	)
);
ss_assert_same( array( 'reset_flags', 'configuration', false ), array( $rc_record['code'], $rc_record['category'], $rc_record['retryable'] ), 'the refusal is a matter of how the command was given, and is not retried' );
ss_assert( false !== strpos( $rc_record['remediation'], '--yes' ) && false !== strpos( $rc_record['remediation'], '--dry-run' ) && false !== strpos( $rc_record['remediation'], '--skip-disk-check' ), 'its next step names the flags a reset takes' );

ss_test_section( 'Reset from the command line: what an error that stops a start prints' );

// The run command prints an error that stops it before a job runs. A code of
// a reset comes with its next step, also when it stops an ordinary sync: a
// reset that could not put its entries back refuses whatever starts next.
$rc_reset_codes = array();
foreach ( Error_Info::CODE_REMEDIATION as $rc_code => $rc_step ) {
	if ( 0 === strpos( $rc_code, 'reset_' ) ) {
		$rc_reset_codes[] = $rc_code;
		ss_assert_same( 'What stopped it. ' . $rc_step, Sync_Runner::reset_error_text( new WP_Error( $rc_code, 'What stopped it.' ) ), "an error with the code {$rc_code} is printed with its next step" );
	}
}
ss_assert( count( $rc_reset_codes ) >= 9 && in_array( 'reset_restore_incomplete', $rc_reset_codes, true ) && in_array( 'reset_flags', $rc_reset_codes, true ), 'every code of a reset that has a next step is covered' );
ss_assert_same(
	'A reset that stopped could not put back every entry it had moved. Nothing new is started. ' . Error_Info::CODE_REMEDIATION['reset_restore_incomplete'],
	Sync_Runner::reset_error_text( new WP_Error( 'reset_restore_incomplete', 'A reset that stopped could not put back every entry it had moved. Nothing new is started.' ) ),
	'a start refused for entries a reset did not put back says to move them back by hand'
);
ss_assert( false !== strpos( Sync_Runner::reset_error_text( new WP_Error( 'reset_restore_incomplete', 'Refused.' ) ), 'docs/RECOVERY.md' ), 'and where that is described' );
$rc_flags_error = Sync_Runner::reset_flag_refusal(
	array(
		'reset'   => true,
		'plugins' => 'akismet',
	)
);
ss_assert_same( '--reset cannot be combined with --plugins. ' . Error_Info::CODE_REMEDIATION['reset_flags'], Sync_Runner::reset_error_text( $rc_flags_error ), 'a refused flag is printed with the flags a reset takes' );
// A start whose check is out of date moved nothing; the same code stops a
// reset whose database is swapped already. The next step is true of both.
ss_assert_same(
	'What a reset would change is different now. Check again. What the reset would change is no longer what was checked, so it stopped. Start the reset again.',
	Sync_Runner::reset_error_text( new WP_Error( 'reset_layout_changed', 'What a reset would change is different now. Check again.' ) ),
	'a start refused because its check is out of date is printed with a next step that claims nothing about what was moved'
);

// `wp sandbox-sync cleanup` is refused with a code of a reset as well, while a
// reset that stopped still holds entries it could not put back.
$rc_cleanup_from = strpos( $rc_source, 'public function cleanup()' );
$rc_cleanup_to   = false === $rc_cleanup_from ? false : strpos( $rc_source, "\n\t}\n", $rc_cleanup_from );
$rc_cleanup      = false !== $rc_cleanup_from && false !== $rc_cleanup_to ? substr( $rc_source, $rc_cleanup_from, $rc_cleanup_to - $rc_cleanup_from ) : '';
ss_assert( false !== strpos( $rc_cleanup, '\WP_CLI::error( Sync_Runner::reset_error_text( $result ) );' ), 'a clean-up the command line cannot run prints the error with the next step of a code of a reset' );
ss_assert_same( 0, substr_count( $rc_cleanup, 'get_error_message()' ), 'and never the message alone' );

// `wp sandbox-sync restore-earlier-tables` is refused with a code of a reset
// while a reset on record holds an entry it cannot put back.
$rc_restore_from = strpos( $rc_source, 'public function restore_earlier_tables(' );
$rc_restore_to   = false === $rc_restore_from ? false : strpos( $rc_source, "\n\t}\n", $rc_restore_from );
$rc_restore      = false !== $rc_restore_from && false !== $rc_restore_to ? substr( $rc_source, $rc_restore_from, $rc_restore_to - $rc_restore_from ) : '';
ss_assert( false !== strpos( $rc_restore, '\WP_CLI::error( Sync_Runner::reset_error_text( $result ) );' ), 'a restore of the earlier tables the command line cannot run prints the error with the next step of a code of a reset' );
ss_assert_same( 0, substr_count( $rc_restore, 'get_error_message()' ), 'and never the message alone' );

// Every other error is printed as it is: an ordinary sync says what it said before.
ss_assert_same( 'The live site answered 500.', Sync_Runner::reset_error_text( new WP_Error( 'http_500', 'The live site answered 500.' ) ), 'an error that is not of a reset is printed alone' );
ss_assert_same( 'Not enough free space.', Sync_Runner::reset_error_text( new WP_Error( 'disk_space_short', 'Not enough free space.' ) ), 'so is a refusal for disk space' );
foreach ( array( 'disk_space', 'disk_full', 'database_left_swapped' ) as $rc_code ) {
	ss_assert( isset( Error_Info::CODE_REMEDIATION[ $rc_code ] ), "the code {$rc_code} has a next step of its own" );
	ss_assert_same( 'What stopped it.', Sync_Runner::reset_error_text( new WP_Error( $rc_code, 'What stopped it.' ) ), "and is printed alone all the same: {$rc_code} is not a code of a reset" );
}
ss_assert( ! isset( Error_Info::CODE_REMEDIATION['reset_code_without_a_step'] ) && ! isset( Error_Info::CODE_REMEDIATION['reset_'] ), 'a code of a reset may have no next step of its own' );
ss_assert_same( 'What stopped it.', Sync_Runner::reset_error_text( new WP_Error( 'reset_code_without_a_step', 'What stopped it.' ) ), 'a code of a reset without one is printed alone' );
ss_assert_same( 'What stopped it.', Sync_Runner::reset_error_text( new WP_Error( 'reset_', 'What stopped it.' ) ), 'so is a code that is only the start of one' );
ss_assert_same( 'What stopped it.', Sync_Runner::reset_error_text( new WP_Error( 'not_reset_flags', 'What stopped it.' ) ), 'and a code that only holds the name of one' );
ss_assert_same( '', Sync_Runner::reset_error_text( new WP_Error() ), 'an error with no code and no message prints nothing' );

ss_test_section( 'Reset from the command line: which sentences are warnings' );

// The command line prints what a reset says before its prompt and once it
// stopped. A sentence that tells of something left as it was, or not put back,
// is printed as a warning; the counts and the ordinary course are not.
ss_assert_same( false, Sync_Runner::reset_line_warns( $rr_said[0] ), 'the counts of a reset are no warning, although they count the entries left alone' );
ss_assert_same( false, Sync_Runner::reset_line_warns( 'Reset: no plugin or theme link to change.' ), 'nor is a reset with no link to change' );
ss_assert_same( false, Sync_Runner::reset_line_warns( $rr_restored ), 'nor that the layout was restored' );
ss_assert_same( false, Sync_Runner::reset_line_warns( $rp_safety_line ), 'nor what a reset does to safety rules and connections' );
ss_assert_same( true, Sync_Runner::reset_line_warns( $rp_closed_line ), 'that the sandbox is closed and loses every connection is a warning' );
$rc_left = array();
foreach ( array_keys( Reset_Layout::LEFT_SENTENCES ) as $rc_reason ) {
	$rc_left[] = array(
		'name'   => 'plugins/' . $rc_reason,
		'reason' => $rc_reason,
	);
}
$rc_left[]         = array(
	'name'   => 'plugins/other',
	'reason' => 'a_reason_of_another_release',
);
$rc_left_sentences = Reset_Layout::left_sentences( $rc_left );
ss_assert_same( count( Reset_Layout::LEFT_SENTENCES ) + 1, count( $rc_left_sentences ), 'every reason an entry is left alone has its sentence' );
ss_assert_same( array_fill( 0, count( $rc_left_sentences ), true ), array_map( array( Sync_Runner::class, 'reset_line_warns' ), $rc_left_sentences ), 'each of them is a warning, one of a reason this release does not know included' );
ss_assert_same( array( true, true ), array( Sync_Runner::reset_line_warns( end( $rr_many_lines ) ), Sync_Runner::reset_line_warns( '1 more entry was left alone and is not named here.' ) ), 'so is the sentence that counts the entries left alone and not named' );
ss_assert_same( array( false, true, true, true ), array_map( array( Sync_Runner::class, 'reset_line_warns' ), $rr_kept_lines ), 'of a reset that could not put a directory back: the counts are not a warning, the entries left alone and the directory are' );
ss_assert_same( array( true ), array_map( array( Sync_Runner::class, 'reset_line_warns' ), $rr_applying_lines ), 'a directory that is not back yet is a warning' );
ss_assert_same( true, Sync_Runner::reset_line_warns( $rr_content_last ), 'and so is one the log of the sync has the detail of' );
$rc_report_lines = Sync_Runner::reset_report_lines(
	array(
		'reset' => array(
			'counts'     => null,
			'left'       => array(),
			'restored'   => false,
			'incomplete' => array( 'plugins' ),
			'pending'    => array( 'plugins' ),
		),
	)
);
ss_assert_same( array( true ), array_map( array( Sync_Runner::class, 'reset_line_warns' ), $rc_report_lines ), 'the same holds for the sentence a report gives without the side directories' );
ss_assert_same( array( false, false, false ), array( Sync_Runner::reset_line_warns( '' ), Sync_Runner::reset_line_warns( null ), Sync_Runner::reset_line_warns( array( 'Left alone' ) ) ), 'what is no sentence is no warning' );

// -- A reset from the page ----------------------------------------------------------

ss_test_section( 'Reset from the page: the free space line of a reset' );

// The page says the comparison in one sentence. A reset has no selection, so
// its sentence names the files of a reset where a sync's names the selected ones.
$pd_said = array(
	'status'        => 'short',
	'reason'        => '',
	'error'         => '',
	'live_code'     => 1000,
	'live_uploads'  => 50000,
	'local_uploads' => 20000,
	'touched'       => 2,
	'selected'      => 5,
	'live_complete' => true,
	'incomplete'    => false,
	'free_content'  => 5000,
	'free_uploads'  => 5000,
	'same_volume'   => true,
	'simulated'     => false,
	'need'          => 99000,
	'headroom'      => 1000,
	'need_uploads'  => null,
);
$pd_need = size_format( 99000, 1 );
$pd_free = size_format( 5000, 1 );
$pd_each = array(
	'a fit'              => array(
		'status' => 'fits',
		'need'   => 4000,
	),
	'nothing to add'     => array(
		'status'   => 'fits',
		'need'     => 0,
		'headroom' => 0,
	),
	'a shortfall'        => array(),
	'an unfinished check' => array(
		'status'     => 'unknown',
		'incomplete' => true,
	),
	'unknown free space' => array(
		'status'       => 'unknown',
		'free_content' => null,
	),
	'a hidden quota'     => array(
		'status'       => 'unknown',
		'free_content' => null,
		'quota_hidden' => true,
	),
	'no size from live'  => array(
		'status'       => 'unknown',
		'live_code'    => null,
		'live_uploads' => null,
		'reason'       => 'error',
		'error'        => 'timeout',
	),
);
$pd_reset = array(
	'a fit'              => 'Free space looks sufficient for the files of a reset (about ' . size_format( 4000, 1 ) . ' needed, ' . $pd_free . ' free).',
	'nothing to add'     => 'Free space looks sufficient for the files of a reset (no new space needed, ' . $pd_free . ' free).',
	'a shortfall'        => 'Not enough free space for the files of a reset (at least ' . $pd_need . ' needed, ' . $pd_free . ' free).',
	'an unfinished check' => 'Free space not compared: the check did not finish.',
	'unknown free space' => 'The files of a reset need at least ' . $pd_need . '. Free space on this sandbox is unknown, so it is not compared.',
	'a hidden quota'     => 'The files of a reset need at least ' . $pd_need . ' of free space.',
	'no size from live'  => 'Free space not compared: live did not report the size of the files of a reset.',
);
foreach ( $pd_each as $pd_case => $pd_change ) {
	$pd_result = array_merge( $pd_said, $pd_change );
	ss_assert_same( $pd_reset[ $pd_case ], Disk_Space::page_line( $pd_result, true ), "the line of a reset: {$pd_case}" );
	ss_assert( false === strpos( Disk_Space::page_line( $pd_result, true ), 'selected' ), "it speaks of no selection ({$pd_case})" );
	ss_assert_same( str_replace( array( 'the files of a reset', 'The files of a reset' ), array( 'the selected files', 'The selected files' ), $pd_reset[ $pd_case ] ), Disk_Space::page_line( $pd_result ), "the line of a sync reads as it did ({$pd_case})" );
	ss_assert_same( Disk_Space::page_line( $pd_result ), Disk_Space::page_line( $pd_result, false ), "also when the caller says it is no reset ({$pd_case})" );
}
ss_assert_same( '', Disk_Space::page_line( array( 'status' => 'none' ), true ), 'nothing compared gives no sentence for a reset either' );
ss_assert( (bool) preg_match( '/SANDBOX_SYNC_TEST_FREE_SPACE/', Disk_Space::page_line( array_merge( $pd_said, array( 'simulated' => true ) ), true ) ), 'simulated free space still says so in the line of a reset' );

ss_test_section( 'Reset from the page: the check behind the first press' );
ss_test_reset_options();
$GLOBALS['ss_test_scheduled'] = array();

// A sandbox with no host tree beside its wp-content. plugins/ holds a managed
// link where live holds a folder, a link to a build this host lacks, a
// folder only this sandbox has, which a first sync removes, and a folder both
// sites hold, which is what the disk comparison of a reset has to count.
$pg_plugins = WP_CONTENT_DIR . '/plugins';
$pg_themes  = WP_CONTENT_DIR . '/themes';
ss_test_rmrf( $pg_plugins );
ss_test_rmrf( $pg_themes );
mkdir( $pg_plugins . '/own-plugin', 0755, true );
mkdir( $pg_themes, 0755, true );
symlink( ss_layout_text( 'gone-to-folder', 'latest' ), $pg_plugins . '/gone-to-folder' );
symlink( ss_layout_text( 'on-alpha', 'alpha' ), $pg_plugins . '/on-alpha' );
$pg_answer = ss_layout_live_answer( array( array( 'on-alpha', ss_layout_text( 'on-alpha', 'latest' ) ) ), array( 'gone-to-folder' ) );
mkdir( $pg_plugins . '/both-sides' );
file_put_contents( $pg_plugins . '/both-sides/both-sides.php', str_repeat( 'x', 1048576 ) );
$pg_answer['tops']['plugins']['dirs'][] = 'both-sides';
$pg_old                                 = $pg_answer;
unset( $pg_old['reset_layout'] );

// Live's files, for the disk comparison: more code than a small disk has room for.
$pg_live = sys_get_temp_dir() . '/ss-reset-page-live-' . bin2hex( random_bytes( 4 ) );
mkdir( $pg_live . '/plugins/gone-to-folder', 0755, true );
file_put_contents( $pg_live . '/plugins/gone-to-folder/gone-to-folder.php', str_repeat( 'x', 3 * 1048576 ) );
mkdir( $pg_live . '/plugins/both-sides' );
file_put_contents( $pg_live . '/plugins/both-sides/both-sides.php', str_repeat( 'y', 1048576 ) );
$pg_sizes                       = 0;
$GLOBALS['ss_test_remote_post'] = function ( $url, $args ) use ( $pg_live, &$pg_sizes ) {
	++$pg_sizes;
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode( Disk_Space::live_sizes( Disk_Space::clean_request( json_decode( $args['body'], true ) ), microtime( true ) + 60, null, $pg_live, null ) ),
	);
};
$GLOBALS['ss_test_capacity']    = 1073741824;
$pg_asked                       = 0;
ss_layout_live_stub( $pg_answer, $pg_asked );

// The page remembers the options of its last sync, which a reset must not touch.
Auth::save_connection( 'https://live.example', 'test-token' );
Auth::set_sandbox_flag( true );
$pg_plain = Sync_Runner::start_job(
	array_merge(
		Sync_Runner::default_options(),
		array(
			'db'              => false,
			'dirs'            => array( 'mu-plugins' ),
			'safety'          => array( 'scrub_secrets' ),
			'skip_disk_check' => true,
		)
	),
	false,
	1,
	'page'
);
ss_assert( is_array( $pg_plain ), 'an ordinary sync started from the page leaves its options remembered' );
ss_layout_forget_job( $pg_plain );
$pg_remembered = Remembered_Options::stored();
$pg_asked      = 0;
$pg_sizes      = 0;

$pg_preview = Sync_Runner::reset_preview( $pg_answer );
$pg_check   = Admin_Page::reset_check();
ss_assert( is_array( $pg_preview ) && is_array( $pg_check ), 'the first press gets an answer' );
ss_assert_same( array( 'lines', 'first_sync', 'first_sync_removals', 'fingerprint', 'disk' ), is_array( $pg_check ) ? array_keys( $pg_check ) : null, 'the answer holds the lines to show, the removals of a first sync as sentences and as names, the fingerprint, and the disk comparison' );
ss_assert_same(
	array(
		'Reset: 1 link to folder, 1 left alone.',
		'Left alone, because this sandbox\'s host does not hold the build live uses: plugins/on-alpha.',
		'A reset applies the default safety rules and keeps this sandbox\'s own connections.',
	),
	is_array( $pg_check ) ? $pg_check['lines'] : null,
	'the lines are those of the preview: the counts, the entries left alone by reason, and what a reset does to safety rules and connections'
);
ss_assert_same( $pg_preview['lines'], $pg_check['lines'], 'they are the lines the command line prints before its prompt' );
ss_assert_same( array( 'No earlier sync is recorded for plugins/, so this one still removes the plugins only this sandbox has: own-plugin.' ), $pg_check['first_sync'], 'with no sync recorded, the answer says what a first sync removes, in the words of any full sync' );
ss_assert_same(
	array(
		'plugins' => array( 'own-plugin' ),
		'themes'  => array(),
	),
	$pg_check['first_sync_removals'],
	'and names the entries per directory, for the line the confirmation of any first sync has'
);
ss_assert_same( Sync_Runner::preview_first_sync_removals( $pg_answer ), $pg_check['first_sync_removals'], 'they are the names an ordinary sync is confirmed with' );
ss_assert_same( $pg_preview['fingerprint'], $pg_check['fingerprint'], 'the fingerprint is the one of the preview, for the start to be held to' );
ss_assert_same( 1, $pg_asked, 'live is asked once where its links point: the lines and the removals come from one answer' );
ss_assert( $pg_sizes > 0, 'and once for the size of what a reset copies' );
ss_assert_same( array( 'line', 'refusal' ), array_keys( $pg_check['disk'] ), 'the disk comparison is its line and, when a reset cannot fit, the refusal' );
ss_assert( 0 === strpos( $pg_check['disk']['line'], 'Free space looks sufficient for the files of a reset (' ), 'on a disk with room, the line says a reset fits, in the words of a reset' );
ss_assert_same( '', $pg_check['disk']['refusal'], 'and there is no refusal' );
ss_assert_same( Disk_Space::page_line( Disk_Space::check( Sync_Runner::options_for_reset() ), true ), $pg_check['disk']['line'], 'what is compared is what a reset copies: every directory, whatever the form holds' );
// The sync the page remembers left plugins/ out, and with it the plugin both
// sites hold: a comparison made for that selection needs less room.
$pg_reset_need = Disk_Space::check( Sync_Runner::options_for_reset() )['need'];
$pg_form_need  = Disk_Space::check( $pg_plain['options'] )['need'];
ss_assert( is_int( $pg_reset_need ) && is_int( $pg_form_need ) && $pg_reset_need > $pg_form_need, 'a reset needs more room than the sync the page remembers, which copied mu-plugins/ alone' );
ss_assert( Disk_Space::page_line( Disk_Space::check( $pg_plain['options'] ), true ) !== $pg_check['disk']['line'], 'so the line is not the one the remembered selection would get' );
ss_assert_same( array(), array_values( array_intersect( array( 'dirs', 'counts', 'closed' ), array_keys( $pg_check ) ) ), 'the decisions per entry stay on the server' );
ss_assert_same( null, Job::get(), 'a check creates no job' );
ss_assert_same( array(), glob( WP_CONTENT_DIR . '/.sandbox-sync-links-*' ), 'parks nothing' );
ss_assert_same( 'link ' . ss_layout_text( 'gone-to-folder', 'latest' ), ss_layout_fs_at( $pg_plugins . '/gone-to-folder' ), 'and moves nothing' );
ss_assert_same( $pg_remembered, Remembered_Options::stored(), 'nor does it change what the page remembers' );
ss_assert_same( $pg_check, Admin_Page::reset_check(), 'a second check of the same sandbox and the same live gives the same answer' );

// A disk too small for a reset.
$GLOBALS['ss_test_capacity'] = 1048576;
$pg_short                    = Admin_Page::reset_check();
ss_assert( is_array( $pg_short ) && 0 === strpos( $pg_short['disk']['refusal'], 'Reset not started: the reset needs ' ), 'on a disk too small, the answer carries the refusal of a reset' );
ss_assert( is_array( $pg_short ) && false === strpos( $pg_short['disk']['refusal'], 'select fewer files' ) && false === strpos( $pg_short['disk']['refusal'], '--skip-disk-check' ), 'which asks for space only, and hands out no command' );
ss_assert( is_array( $pg_short ) && 0 === strpos( $pg_short['disk']['line'], 'Not enough free space for the files of a reset (' ), 'and its line says so in the words of a reset' );
ss_assert( is_array( $pg_short ) && $pg_check['lines'] === $pg_short['lines'] && $pg_check['fingerprint'] === $pg_short['fingerprint'], 'what the reset would change is said all the same, with the same fingerprint' );
$GLOBALS['ss_test_capacity'] = 1073741824;

// A closed sandbox.
update_option( Sync_Runner::OPT_LEFT_SWAPPED, ss_layout_closed_state() );
$pg_closed = Admin_Page::reset_check();
ss_assert( is_array( $pg_closed ) && 'A failed sync left this sandbox closed: this reset erases every connection and imports everything in full.' === end( $pg_closed['lines'] ), 'on a sandbox a failed sync left closed, the last line says what this reset does there' );
ss_assert( is_array( $pg_closed ) && $pg_check['fingerprint'] !== $pg_closed['fingerprint'], 'under another fingerprint' );
$pg_full = Disk_Space::check( Sync_Runner::options_for_reset() );
ss_assert_same( Disk_Space::page_line( $pg_full, true ), is_array( $pg_closed ) ? $pg_closed['disk']['line'] : null, 'the free space line there is for a reset that copies every file again' );
ss_assert( $pg_full['need'] > $pg_reset_need && is_array( $pg_closed ) && $pg_check['disk']['line'] !== $pg_closed['disk']['line'], 'which needs more room than one that skips the files that did not change' );
delete_option( Sync_Runner::OPT_LEFT_SWAPPED );

// What refuses a check. Live's sizes are kept for a few minutes, and the
// checks above left theirs: they are forgotten first, so that a comparison
// made for a refused check would have to ask live, and be counted.
foreach ( array_keys( $GLOBALS['ss_test_transients'] ) as $pg_kept ) {
	if ( 0 === strpos( $pg_kept, 'sandbox_sync_disk_' ) ) {
		delete_transient( $pg_kept );
	}
}
$pg_asked = 0;
$pg_sizes = 0;
Auth::set_sandbox_flag( false );
ss_assert_same( 'not_a_sandbox', ss_layout_code( Admin_Page::reset_check() ), 'a site that is not marked as a sandbox gets no check' );
Auth::set_sandbox_flag( true );
$pg_running = Job::create( array( 'dirs' => array( 'uploads' ) ), 1, false );
ss_assert_same( 'job_running', ss_layout_code( Admin_Page::reset_check() ), 'nor does a sandbox with a sync running' );
ss_layout_forget_job( $pg_running );
ss_assert_same( array( 0, 0 ), array( $pg_asked, $pg_sizes ), 'live is asked nothing for either' );
ss_layout_live_stub( $pg_old, $pg_asked );
ss_assert_same( 'reset_needs_newer_live', ss_layout_code( Admin_Page::reset_check() ), 'a live site that does not report its links gives no check' );
ss_assert_same( 0, $pg_sizes, 'and is not asked to count anything' );
ss_layout_live_stub( new WP_Error( 'http_request_failed', 'Live did not answer.' ), $pg_asked );
ss_assert_same( 'http_request_failed', ss_layout_code( Admin_Page::reset_check() ), 'a live site that does not answer gives none either' );
ss_assert_same( 0, $pg_sizes, 'nor is it asked to count anything' );
ss_layout_live_stub( $pg_answer, $pg_asked );
ss_assert( is_array( Admin_Page::reset_check() ) && $pg_sizes > 0, 'a check that is answered then has live count again: none of the refused ones could compare without asking' );

ss_test_section( 'Reset from the page: the start behind the second press' );

// A start from the page is held to a check: without the fingerprint of one,
// nothing was shown to confirm.
$pg_asked = 0;
foreach ( array( '', 'abc', str_repeat( 'g', 64 ), strtoupper( $pg_check['fingerprint'] ), $pg_check['fingerprint'] . "\n", array( $pg_check['fingerprint'] ), null ) as $pg_i => $pg_bad ) {
	$pg_refused = Admin_Page::reset_start( $pg_bad, false, 1 );
	ss_assert_same( 'reset_check_missing', ss_layout_code( $pg_refused ), "a start that brings no fingerprint of a check is refused (case {$pg_i})" );
}
ss_assert( is_wp_error( $pg_refused ) && false !== strpos( $pg_refused->get_error_message(), 'Reset sandbox from live' ), 'the refusal names the button to press for a check' );
ss_assert_same( 0, $pg_asked, 'live is not asked for any of them' );
ss_assert_same( null, Job::get(), 'and no job is created' );

$pg_refused = Admin_Page::reset_start( str_repeat( 'a', 64 ), false, 1 );
ss_assert_same( 'reset_layout_changed', ss_layout_code( $pg_refused ), 'a start with another fingerprint than the server now computes is refused' );
ss_assert_same( 'What a reset would change is different now. Check again.', is_wp_error( $pg_refused ) ? $pg_refused->get_error_message() : null, 'in the words that ask for a new check' );
ss_assert_same( null, Job::get(), 'and creates no job' );

// A disk too small for a reset refuses the start too, until the person
// chooses to reset anyway.
$GLOBALS['ss_test_capacity'] = 1048576;
$pg_refused                  = Admin_Page::reset_start( $pg_check['fingerprint'], false, 1 );
ss_assert_same( 'disk_space_short', ss_layout_code( $pg_refused ), 'a reset that does not fit is not started' );
ss_assert_same( null, Job::get(), 'no job is created for it' );
$pg_error = is_wp_error( $pg_refused ) ? Admin_Page::reset_error_data( $pg_refused ) : null;
ss_assert_same( array( 'message', 'disk' ), is_array( $pg_error ) ? array_keys( $pg_error ) : null, 'the page is sent the refusal and the comparison' );
ss_assert( is_array( $pg_error ) && 0 === strpos( $pg_error['message'], 'Reset not started: the reset needs ' ) && false === strpos( $pg_error['message'], 'select fewer files' ), 'the refusal is that of a reset: it names no selection to reduce' );
ss_assert_same( is_wp_error( $pg_refused ) ? Disk_Space::refusal( $pg_refused->get_error_data(), 'admin', true ) : null, is_array( $pg_error ) ? $pg_error['disk']['refusal'] : null, 'the comparison carries the same refusal, for the Reset anyway choice' );
ss_assert( is_array( $pg_error ) && $pg_error['message'] === $pg_error['disk']['refusal'] && 0 === strpos( $pg_error['disk']['line'], 'Not enough free space for the files of a reset (' ), 'and its line, in the words of a reset' );

$GLOBALS['ss_test_scheduled'] = array();
$pg_job                       = Admin_Page::reset_start( $pg_check['fingerprint'], true, 7 );
ss_assert( is_array( $pg_job ) && ! empty( $pg_job['reset'] ), 'told to reset anyway, with the fingerprint of the check, the reset starts' );
ss_assert_same( Sync_Runner::options_for_reset(), is_array( $pg_job ) ? $pg_job['options'] : null, 'with the options of a reset: the page sends none' );
ss_assert_same( true, is_array( $pg_job ) ? $pg_job['background'] : null, 'a reset from the page always runs in the background' );
ss_assert( isset( $GLOBALS['ss_test_scheduled'][ Sync_Runner::CRON_HOOK ] ), 'so its worker is scheduled' );
ss_assert_same( 7, is_array( $pg_job ) ? $pg_job['user_id'] : null, 'for the administrator who pressed the button' );
ss_assert_same( $pg_job, Job::get(), 'the job is stored as it was returned' );
$pg_state = Job::public_state( $pg_job );
ss_assert( is_array( $pg_state ) && true === $pg_state['reset'] && is_array( $pg_state['reset_notices'] ), 'the state the page gets says the job is a reset' );
ss_assert_same( $pg_remembered, Remembered_Options::stored(), 'a reset from the page leaves the options the page remembers as they were' );
ss_assert_same( 'job_running', ss_layout_code( Admin_Page::reset_start( $pg_check['fingerprint'], true, 7 ) ), 'a second press while it runs starts nothing more' );
ss_layout_forget_job( $pg_job );

$GLOBALS['ss_test_capacity'] = 1073741824;
$pg_job                      = Admin_Page::reset_start( $pg_check['fingerprint'], false, 7 );
ss_assert( is_array( $pg_job ) && ! empty( $pg_job['reset'] ) && true === $pg_job['background'], 'on a disk with room the reset starts without that choice' );
ss_layout_forget_job( $pg_job );
ss_assert_same( $pg_remembered, Remembered_Options::stored(), 'and changes nothing the page remembers either' );

ss_test_section( 'Reset from the page: what the start reads from its request' );

$pg_print = $pg_check['fingerprint'];
$pg_reads = array(
	'the fingerprint alone'                    => array(
		array( 'fingerprint' => $pg_print ),
		$pg_print,
		false,
	),
	'the fingerprint and the choice as 1'      => array(
		array(
			'fingerprint'     => $pg_print,
			'skip_disk_check' => '1',
		),
		$pg_print,
		true,
	),
	'the fingerprint and the choice as 0'      => array(
		array(
			'fingerprint'     => $pg_print,
			'skip_disk_check' => '0',
		),
		$pg_print,
		false,
	),
	'the fingerprint and an empty choice'      => array(
		array(
			'fingerprint'     => $pg_print,
			'skip_disk_check' => '',
		),
		$pg_print,
		false,
	),
	'the choice alone'                         => array(
		array( 'skip_disk_check' => '1' ),
		'',
		true,
	),
	'a fingerprint that is not a string'       => array(
		array( 'fingerprint' => array( $pg_print ) ),
		'',
		false,
	),
	'nothing'                                  => array(
		array(),
		'',
		false,
	),
	'no request at all'                        => array(
		null,
		'',
		false,
	),
	'sync options and a background choice too' => array(
		array(
			'fingerprint' => $pg_print,
			'options'     => '{"dirs":[],"db":false,"skip_disk_check":true}',
			'background'  => '0',
		),
		$pg_print,
		false,
	),
);
foreach ( $pg_reads as $pg_case => $pg_read ) {
	ss_assert_same(
		array(
			'fingerprint'     => $pg_read[1],
			'skip_disk_check' => $pg_read[2],
		),
		Admin_Page::reset_posted( $pg_read[0] ),
		"a request with {$pg_case} is read as a fingerprint and the Reset anyway choice, and nothing else"
	);
}

// Read that way and handed to the start, on a disk too small for a reset.
$GLOBALS['ss_test_capacity'] = 1048576;
$pg_read                     = Admin_Page::reset_posted( $pg_reads['sync options and a background choice too'][0] );
ss_assert_same( 'disk_space_short', ss_layout_code( Admin_Page::reset_start( $pg_read['fingerprint'], $pg_read['skip_disk_check'], 7 ) ), 'a choice to skip the comparison that is posted among sync options starts nothing' );
$pg_read = Admin_Page::reset_posted( $pg_reads['the fingerprint and the choice as 0'][0] );
ss_assert_same( 'disk_space_short', ss_layout_code( Admin_Page::reset_start( $pg_read['fingerprint'], $pg_read['skip_disk_check'], 7 ) ), 'nor does the choice posted as 0' );
$pg_read = Admin_Page::reset_posted( $pg_reads['the choice alone'][0] );
ss_assert_same( 'reset_check_missing', ss_layout_code( Admin_Page::reset_start( $pg_read['fingerprint'], $pg_read['skip_disk_check'], 7 ) ), 'the choice without the fingerprint of a check is refused as any start without one' );
ss_assert_same( null, Job::get(), 'no job is created for any of them' );
$pg_read = Admin_Page::reset_posted( $pg_reads['the fingerprint and the choice as 1'][0] );
$pg_job  = Admin_Page::reset_start( $pg_read['fingerprint'], $pg_read['skip_disk_check'], 7 );
ss_assert( is_array( $pg_job ) && ! empty( $pg_job['reset'] ), 'the fingerprint with the choice as 1, which is what Reset anyway posts, starts the reset' );
ss_assert_same( Sync_Runner::options_for_reset(), is_array( $pg_job ) ? $pg_job['options'] : null, 'with the options of a reset' );
ss_layout_forget_job( $pg_job );
$GLOBALS['ss_test_capacity'] = 1073741824;

ss_test_section( 'Reset from the page: what a refused check or start tells the page' );

// An error of a reset is sent with its next step, as the command line prints it.
$pg_newer = Admin_Page::reset_error_data( new WP_Error( 'reset_needs_newer_live', 'The live site does not report where its links point.' ) );
ss_assert_same( array( 'message' ), array_keys( $pg_newer ), 'an error that is no disk refusal is one message' );
ss_assert_same( 'The live site does not report where its links point. If the live site runs an earlier Sandbox Sync release than this sandbox, update it there. If both run the same release, the live site could not list its plugins/ or themes/ directory or read one of their links: check them on the live site. Then start the reset again.', $pg_newer['message'], 'a code of a reset is followed by its next step' );
ss_assert_same( Sync_Runner::reset_error_text( new WP_Error( 'reset_release_differs', 'The sites run different versions.' ) ), Admin_Page::reset_error_data( new WP_Error( 'reset_release_differs', 'The sites run different versions.' ) )['message'], 'in the words the command line prints for it' );
ss_assert_same( array( 'message' => 'A sync is already running.' ), Admin_Page::reset_error_data( new WP_Error( 'job_running', 'A sync is already running.' ) ), 'any other error is its message alone' );
ss_assert_same( array( 'message' => 'No figures.' ), Admin_Page::reset_error_data( new WP_Error( 'disk_space_short', 'No figures.' ) ), 'a disk refusal that came without its comparison is its message alone too' );

ss_test_section( 'Reset from the page: the section, the two requests and the script' );

// The page is rendered by WordPress and driven by a script: what both must
// hold is read from their source.
$pg_page   = (string) file_get_contents( SANDBOX_SYNC_TEST_MU_DIR . '/class-admin-page.php' );
$pg_script = (string) file_get_contents( SANDBOX_SYNC_TEST_MU_DIR . '/assets/admin.js' );
$pg_at     = array(
	'hint'   => strpos( $pg_page, 'id="sbs-disk-hint"' ),
	'title'  => strpos( $pg_page, '<h3>Reset sandbox</h3>' ),
	'button' => strpos( $pg_page, 'id="sbs-reset"' ),
	'result' => strpos( $pg_page, 'id="sbs-reset-result"' ),
	'job'    => strpos( $pg_page, 'id="sbs-job"' ),
);
ss_assert( ! in_array( false, $pg_at, true ), 'the page has a Reset sandbox section with a button and a place for what the check answers' );
$pg_sorted = $pg_at;
sort( $pg_sorted );
ss_assert_same( array_values( $pg_at ), $pg_sorted, 'the section comes after the free space line of the sync form and before the job panel' );
ss_assert_same( 1, preg_match( '/<button[^>]*id="sbs-reset" <\?php disabled\( ! \$is_sandbox \); \?>>Reset sandbox from live<\/button>/', $pg_page ), 'the button reads Reset sandbox from live and is off on a site not marked as a sandbox, like Start' );
ss_assert_same( 1, substr_count( $pg_page, 'id="sbs-reset"' ), 'there is one such button' );
ss_assert( false !== strpos( $pg_page, "case 'reset_check':" ) && false !== strpos( $pg_page, "case 'reset_start':" ), 'the page answers the two requests of a reset' );
// Each request as the page answers it: from its label to its break.
$pg_cases = array();
foreach ( array( 'reset_check', 'reset_start' ) as $pg_op ) {
	$pg_case_from       = strpos( $pg_page, "case '{$pg_op}':" );
	$pg_case_to         = false === $pg_case_from ? false : strpos( $pg_page, 'break;', $pg_case_from );
	$pg_cases[ $pg_op ] = false !== $pg_case_from && false !== $pg_case_to ? substr( $pg_page, $pg_case_from, $pg_case_to - $pg_case_from ) : '';
}
ss_assert_same( 1, preg_match( '/\$checked = self::reset_check\(\);\s+if \( is_wp_error\( \$checked \) \) \{\s+wp_send_json_error\( self::reset_error_data\( \$checked \) \);\s+\}\s+wp_send_json_success\( \$checked \);/', $pg_cases['reset_check'] ), 'a check is answered with what reset_check() returns, and a refused one with what reset_error_data() makes of the error' );
ss_assert_same( 0, substr_count( $pg_cases['reset_check'], '$_POST' ), 'nothing of the request is read for a check' );
ss_assert_same( 1, preg_match( '/\$posted = self::reset_posted\( \$_POST \);\s+\$job\s+= self::reset_start\( \$posted\[\'fingerprint\'\], \$posted\[\'skip_disk_check\'\], get_current_user_id\(\) \);/', $pg_cases['reset_start'] ), 'a start is handed the two values read from the request, and the administrator who pressed the button' );
ss_assert_same( 1, substr_count( $pg_cases['reset_start'], '$_POST' ), 'the request is read nowhere else for a start' );
ss_assert_same( 1, preg_match( '/if \( is_wp_error\( \$job \) \) \{\s+wp_send_json_error\( self::reset_error_data\( \$job \) \);\s+\}/', $pg_cases['reset_start'] ), 'a refused start is sent as reset_error_data() describes it, so a disk refusal reaches the page with its comparison, for Reset anyway' );
foreach ( $pg_cases as $pg_op => $pg_case ) {
	ss_assert_same( 1, substr_count( $pg_case, 'wp_send_json_error(' ), "{$pg_op} sends an error in that one way" );
}
// An ordinary sync and a clean-up are refused with a code of a reset too,
// while a reset that stopped still holds entries it could not put back. The
// page sends that refusal with its next step, as the command line prints it.
foreach ( array( 'start_job' => '$job', 'cleanup' => '$result' ) as $pg_op => $pg_error ) {
	$pg_case_from = strpos( $pg_page, "case '{$pg_op}':" );
	$pg_case_to   = false === $pg_case_from ? false : strpos( $pg_page, 'break;', $pg_case_from );
	$pg_case      = false !== $pg_case_from && false !== $pg_case_to ? substr( $pg_page, $pg_case_from, $pg_case_to - $pg_case_from ) : '';
	ss_assert( false !== strpos( $pg_case, "wp_send_json_error( array( 'message' => Sync_Runner::reset_error_text( {$pg_error} ) ) );" ), "a refused {$pg_op} is sent with the next step of a code of a reset" );
	ss_assert_same( 0, substr_count( $pg_case, 'get_error_message()' ), "and never as its message alone ({$pg_op})" );
}
$pg_refused_message = 'A reset that stopped could not put back every entry it had moved. Nothing new is started, and its record is kept, until they are back.';
$pg_refused_text    = Sync_Runner::reset_error_text( new WP_Error( 'reset_restore_incomplete', $pg_refused_message ) );
ss_assert( 0 === strpos( $pg_refused_text, $pg_refused_message . ' ' ) && false !== strpos( $pg_refused_text, 'Then move the entries back by hand (docs/RECOVERY.md)' ), 'so the person who pressed Start is told to move the entries back, and where that is described' );
ss_assert_same( 'Nothing selected: enable the database and/or at least one directory.', Sync_Runner::reset_error_text( new WP_Error( 'nothing_selected', 'Nothing selected: enable the database and/or at least one directory.' ) ), 'a refusal that has nothing to do with a reset reaches the page as its message alone, as before' );
ss_assert( false !== strpos( $pg_page, '<a href="#" id="sbs-reset-options">Use the default options</a>' ), 'the link that puts the form back to its defaults reads Use the default options, under the id it had' );
foreach ( array( 'class-admin-page.php' => $pg_page, 'assets/admin.js' => $pg_script, 'class-remembered-options.php' => (string) file_get_contents( SANDBOX_SYNC_TEST_MU_DIR . '/class-remembered-options.php' ) ) as $pg_file => $pg_text ) {
	ss_assert( false === stripos( $pg_text, 'Reset to defaults' ), "nothing in {$pg_file} is called Reset to defaults any more: the page has one thing called reset" );
}
ss_assert( false !== strpos( $pg_script, 'Use the default options' ), 'the script names the link by its new text where it points to it' );

// The script: the part that drives a reset, from its heading to the next one.
$pg_from = strpos( $pg_script, '// -- Reset sandbox' );
$pg_to   = false === $pg_from ? false : strpos( $pg_script, "\n// -- ", $pg_from + 1 );
ss_assert( false !== $pg_from && false !== $pg_to, 'the script has a part for the reset' );
$pg_part = false !== $pg_from && false !== $pg_to ? substr( $pg_script, $pg_from, $pg_to - $pg_from ) : '';
ss_assert( false !== strpos( $pg_part, "op: 'reset_check'" ) && false !== strpos( $pg_part, "op: 'reset_start'" ), 'it posts the two requests of a reset' );
ss_assert( false !== strpos( $pg_part, 'fingerprint' ) && false !== strpos( $pg_part, 'skip_disk_check' ), 'the start carries the fingerprint of the check and, for Reset anyway, the choice to skip the comparison' );
foreach ( array( 'collectOptions(', 'startSync(', 'rememberedStarted(', 'rememberedListsMissing(', 'diskHint(', 'sbs-disk-hint', 'diskNotice', 'diskCheck', "op: 'start_job'", "op: 'disk_check'", 'options:' ) as $pg_call ) {
	ss_assert( false === strpos( $pg_part, $pg_call ), "the reset reads and writes nothing of the sync form ({$pg_call})" );
}
ss_assert( false !== strpos( $pg_part, 'reset_question' ) && false !== strpos( $pg_part, 'reset_notice' ), 'the confirmation is built from the two sentences of a reset' );
ss_assert_same( 1, preg_match( '/! text \|\| ! text\.reset_question \|\| ! text\.reset_notice/', $pg_part ), 'and is not opened when the page was served without them, right after an update' );
ss_assert( false !== strpos( $pg_part, 'Press Reset sandbox from live again to start.' ), 'after a check the script says to press the button again' );
ss_assert( false !== strpos( $pg_part, 'Reset anyway' ), 'a disk refusal comes with the choice to reset anyway' );
ss_assert( substr_count( $pg_part, 'window.confirm(' ) >= 1 && false === strpos( $pg_part, 'renderedLogLines' ), 'the script confirms before a start and assigns no undeclared variable' );
ss_assert( false !== strpos( $pg_script, 'job.reset_notices || []' ), 'when the job ends, the notice adds what the reset says, and nothing for a job that has no such sentences' );
// What the script does with a job that starts or ends. How the page behaves
// with it is checked by running the script: tests/test-admin-script.js.
$pg_job_from = strpos( $pg_script, 'function renderJob(' );
$pg_job_to   = false === $pg_job_from ? false : strpos( $pg_script, 'function startPolling(', $pg_job_from );
$pg_render   = false !== $pg_job_from && false !== $pg_job_to ? substr( $pg_script, $pg_job_from, $pg_job_to - $pg_job_from ) : '';
ss_assert_same( 1, preg_match( '/if \( justEnded \|\| \( active && ! jobIsActive \) \) \{\s+dropResetCheck\(\);[^}]*\sclearDiskNotice\(\);\s+\}/', $pg_render ), 'when a job starts or ends, the script drops the check of a reset and takes a refusal of the sync form out of the notice bar, so that what a reset says at its end stays there' );
ss_assert( false !== strpos( $pg_render, 'clearDiskNotice();' ) && strpos( $pg_render, 'clearDiskNotice();' ) < strpos( $pg_render, "'Sync complete.'" ), 'that is done before the notice of the end is written' );
// Every place that turns Start off or on does the same to the reset button.
ss_assert_same( 0, preg_match( "/getElementById\\( 'sbs-start' \\)\\.disabled\\s*=/", $pg_script ), 'Start is never switched alone: the reset button is off wherever Start is' );

unset( $GLOBALS['ss_test_capacity'], $GLOBALS['ss_test_remote_post'], $GLOBALS['ss_test_remote_get'] );
$GLOBALS['ss_test_scheduled'] = array();
ss_test_rmrf( $pg_live );
ss_test_rmrf( $pg_plugins );
ss_test_rmrf( $pg_themes );
Auth::disconnect();
ss_test_reset_options();
ss_assert( ! file_exists( $pg_live ) && ! file_exists( $pg_plugins ) && ! file_exists( $pg_themes ), 'the page fixtures are removed' );
