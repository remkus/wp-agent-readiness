<?php
/**
 * Integration checks for site boundaries, homepage formats and content signals.
 *
 * Run wp eval-file tests/site.php in its own process on a disposable WordPress
 * installation. The last check simulates a legacy plugin until PHP exits.
 *
 * @package WPAgentReadiness
 */

use WPAgentReadiness\Homepage;
use WPAgentReadiness\Plugin;
use WPAgentReadiness\Settings;
use WPAgentReadiness\Site;

( defined( 'WP_CLI' ) && WP_CLI ) || exit;

$checks = 0;
$expect = static function ( bool $condition, string $reason ) use ( &$checks ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $reason ) );
	}
	++$checks;
};

$accepts = array(
	''                                        => false,
	'*/*'                                     => false,
	'text/*, application/json'                => false,
	'text/markdown'                           => true,
	'TEXT/MARKDOWN; charset=utf-8; Q=0.8'     => true,
	'text/markdown;q=0'                       => false,
	'text/markdown;q=1.1'                     => false,
	'text/markdown;q=invalid'                 => false,
	'text/html, text/markdown'                => false,
	'text/markdown, text/html'                => true,
	'text/markdown;q=0.5, text/html;q=0.75'   => false,
	'text/html;q=0.25, text/markdown;q=0.9'   => true,
	'text/markdown;q=0.4, */*;q=0.5'          => false,
	'text/markdown;q=0.4, text/html;q=0, */*' => true,
	'text/markdown;q=0.4, text/*;q=0.1, */*'  => true,
	'text/markdown;q=0, text/html;q=0'        => false,
);
foreach ( $accepts as $accept => $expected ) {
	$expect( Homepage::prefers_markdown( $accept ) === $expected, 'Unexpected representation for Accept ' . $accept );
}

$home    = 'https://example.test/';
$origin  = static function () use ( &$home ): string {
	return $home;
};
$options = array();
$stored  = static function () use ( &$options ): array {
	return $options;
};
$public  = '1';
$privacy = static function () use ( &$public ): string {
	return $public;
};
$head    = static function (): string {
	ob_start();
	Homepage::metadata();
	return (string) ob_get_clean();
};

$original = get_current_user_id();
$admins   = get_users(
	array(
		'role'   => 'administrator',
		'fields' => 'ID',
		'number' => 1,
	)
);
$expect( ! empty( $admins ), 'The disposable site needs an administrator.' );
$visitor = null;
$recent  = static function () use ( &$visitor ): array {
	$visitor = get_current_user_id();
	return array();
};

add_filter( 'home_url', $origin );
add_filter( 'pre_option_' . Settings::OPTION, $stored );
add_filter( 'pre_option_blog_public', $privacy );
try {
	$expect( Site::is_public() && ! Site::conflict(), 'Start with one owner of a public HTTPS site.' );
	$expect( '/' === Site::path( 'EXAMPLE.TEST', '/?page=2' ), 'Compare host names without case and strip the query.' );
	foreach ( array( '', 'other.test', 'example.test.evil.test', 'example.test:8443' ) as $authority ) {
		$expect( null === Site::path( $authority, '/index.md' ), 'Reject a different authority ' . $authority );
	}
	$home = 'https://example.test:8443/';
	$expect( '/index.md' === Site::path( 'example.test:8443', '/index.md' ), 'Accept the configured port.' );
	$expect( null === Site::path( 'example.test', '/index.md' ), 'Require the configured port.' );
	foreach ( array( 'http://example.test/', 'https://user@example.test/', 'https://example.test/?q=1', 'https://example.test/#fragment' ) as $invalid ) {
		$home = $invalid;
		$expect( ! Site::is_public(), 'Reject an unsuitable public home URL ' . $invalid );
	}

	$home      = 'https://example.test/';
	$robots    = "User-agent: *\nDisallow: /wp-admin/\n";
	$directive = 'Content-Signal: search=yes, ai-input=yes, ai-train=no';
	$expect( Plugin::signals( $robots, true ) === $robots, 'Content signals require explicit opt-in.' );
	$options = array_fill_keys( array( 'signals', 'access', 'poppy' ), true );
	$expect( Plugin::signals( $robots, false ) === $robots, 'Respect the WordPress robots visibility argument.' );
	$expect( "User-agent: *\n$directive\nDisallow: /wp-admin/\n" === Plugin::signals( $robots, true ), 'Insert the approved policy in the wildcard group.' );
	$group = "User-agent: ExampleBot\r\nDisallow: /\r\n\r\nUSER-AGENT: * # public\r\n";
	$rest  = "Allow: /news/\r\nUser-agent: *\r\nDisallow: /cart/\r\n";
	$once  = Plugin::signals( $group . $rest, true );
	$expect( $group . $directive . "\r\n" . $rest === $once, 'Preserve existing groups, comments and CRLF line endings.' );
	$expect( Plugin::signals( $once, true ) === $once, 'Repeat filtering must preserve the first directive.' );
	foreach ( array( "User-agent: ExampleBot\nDisallow: /\n", $robots . "  CONTENT-SIGNAL : search=no\n", "User-agent: Other\nContent-Usage: ai=n\n\n" . $robots ) as $existing ) {
		$expect( Plugin::signals( $existing, true ) === $existing, 'Preserve existing policy or a missing wildcard group.' );
	}

	$home = 'https://example.test/news/';
	$expect( '/' === Site::path( 'example.test', '/news/' ), 'Resolve the subsite homepage.' );
	$expect( '/.well-known/search' === Site::path( 'example.test', '/news/.well-known/search?q=topic' ), 'Strip the subsite prefix once.' );
	$expect( '/a%2Fb' === Site::path( 'example.test', '/news/a%2Fb' ), 'Do not decode path separators.' );
	foreach ( array( '/index.md', '/newsletter/index.md', '/other/news/index.md' ) as $foreign ) {
		$expect( null === Site::path( 'example.test', $foreign ), 'Reject another site path ' . $foreign );
	}
	$expect( Site::enabled( 'markdown' ) && ! Site::enabled( 'access' ) && ! Site::enabled( 'poppy' ), 'Keep origin-wide documents off subsites.' );
	$expect( Plugin::signals( $robots, true ) === $robots, 'Subsites cannot set origin-wide signals.' );

	wp_set_current_user( (int) $admins[0] );
	$options['intro'] = 'Read [our] *guide*';
	add_filter( 'posts_pre_query', $recent );
	$markdown = Homepage::markdown();
	remove_filter( 'posts_pre_query', $recent );
	$expect( 0 === $visitor && get_current_user_id() === (int) $admins[0], 'Run recent posts anonymously and restore the administrator.' );
	$expect( str_contains( $markdown, 'Read \[our\] \*guide\*' ), 'Escape Markdown in the introduction.' );
	$template = $home . '.well-known/search?q={query}';
	$html     = $head();
	$expect( str_contains( $markdown, $template ) && str_contains( $html, $template ), 'Use the same subsite search template in both formats.' );
	$expect( str_contains( $html, $home . 'index.md' ), 'Advertise the subsite Markdown URL.' );
	$options['markdown'] = false;
	$expect( ! str_contains( $head(), 'index.md' ), 'Stop advertising Markdown when disabled.' );

	$home   = 'https://example.test/';
	$public = '0';
	$expect( ! Site::is_public() && Plugin::signals( $robots, true ) === $robots, 'Suppress discovery and signals on private sites.' );
	$public             = '1';
	$options['enabled'] = false;
	$expect( ! Site::is_public() && ! Site::enabled( 'a2a' ), 'Disabling publication must suppress every feature.' );
	$options['enabled'] = true;
	add_filter( 'wp_agent_readiness_is_public', '__return_false' );
	$expect( ! Site::is_public() && ! Site::enabled( 'signals' ), 'Honor a membership plugin veto.' );
	remove_filter( 'wp_agent_readiness_is_public', '__return_false' );

	// PHP cannot remove an alias. Keep this final check isolated in the CLI process.
	$expect( Site::is_public() && Site::enabled( 'signals' ), 'Restore public settings before checking conflicts.' );
	class_alias( Site::class, 'SiteTools\AgentDiscovery\Plugin' );
	$expect( Site::conflict() && ! Site::is_public() && Plugin::signals( $robots, true ) === $robots, 'Yield all public output to a known legacy plugin.' );
} finally {
	remove_filter( 'wp_agent_readiness_is_public', '__return_false' );
	remove_filter( 'posts_pre_query', $recent );
	remove_filter( 'pre_option_blog_public', $privacy );
	remove_filter( 'pre_option_' . Settings::OPTION, $stored );
	remove_filter( 'home_url', $origin );
	wp_set_current_user( $original );
}

WP_CLI::success( "Site boundaries, homepage and content signals passed $checks checks." );
