<?php
/**
 * Verify provider configuration without changing a DNS, CDN or WordPress setting.
 *
 * @package WPAgentReadiness
 */

use WPAgentReadiness\Plugin;
use WPAgentReadiness\Setup;

( defined( 'WP_CLI' ) && WP_CLI ) || exit;

$checks = 0;
$expect = static function ( bool $ok, string $reason ) use ( &$checks ): void {
	if ( ! $ok ) {
		throw new RuntimeException( esc_html( $reason ) );
	}
	++$checks;
};
$home    = 'https://www.example.test';
$flags   = array( 'enabled' => true );
$address = static function () use ( &$home ) {
	return $home;
};
$options = static function () use ( &$flags ) {
	return $flags;
};
$render  = static function (): string {
	ob_start();
	Setup::render();
	return html_entity_decode( (string) ob_get_clean(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
};

add_filter( 'pre_option_home', $address );
add_filter( 'pre_option_wp_agent_readiness', $options );
$visitor = get_current_user_id();
try {
	$expect( current_user_can( 'manage_options' ), 'Run setup tests as the test administrator.' );
	wp_set_current_user( 0 );
	$expect( '' === $render(), 'Hide the entire handoff from anonymous visitors.' );
	wp_set_current_user( $visitor );
	$body = $render();
	foreach ( array(
		Plugin::SIGNAL,
		'Sitemap: https://www.example.test/wp-sitemap.xml',
		'http.host eq "www.example.test"',
		'concat("/wp-agent-readiness", http.request.uri.path)',
		'/.well-known/agent-skills/search-public-content/SKILL.md',
		'/.well-known/agent-card.json',
		'_index._agents.www.example.test. 300 IN SVCB 1 www.example.test.',
		'"txtvers=1" "path=/.well-known/ai-catalog.json"',
		'http.request.headers["accept"][0]',
		'http.response.code eq 200',
		'curl -fsS',
		'OAuth Protected Resource Metadata',
		'auth.md',
	) as $required ) {
		$expect( str_contains( $body, $required ), 'Missing expected snippet ' . $required );
	}
	$expect( ! str_contains( $body, '/.well-known/poppy.json' ), 'No inactive manifest in rewrite.' );
	$expect( ! str_contains( $body, '/.well-known/acme-challenge' ), 'Do not forward certificates.' );
	preg_match_all( '/aria-controls="([^"]+)"/', $body, $matches );
	$expect( count( $matches[1] ) >= 12, 'Missing copy controls.' );
	foreach ( $matches[1] as $id ) {
		$expect( 1 === substr_count( $body, 'id="' . $id . '"' ), 'Each button needs one unique field.' );
	}

	$flags = array(
		'markdown' => false,
		'a2a'      => false,
		'skills'   => false,
		'poppy'    => true,
		'prefix'   => true,
	);
	$body  = $render();
	$expect( str_contains( $body, '/.well-known/poppy.json' ) && str_contains( $body, '/wp-agent-readiness/.well-known/search' ), 'Include configured routes.' );
	foreach ( array( '/index.md', '/agent-card.json', '/agent-skills/', '/agents/search', 'text/markdown' ) as $path ) {
		$expect( ! str_contains( $body, $path ), 'Removed feature still present ' . $path );
	}
	foreach ( array( 'https://example.test/news/', 'https://example.test:7443', 'https://127.0.0.1', 'https://bad$host.test', 'https://u:pw@example.test' ) as $home ) {
		$body = $render();
		$expect( ! str_contains( $body, '<textarea' ) && str_contains( $body, 'OAuth' ), 'Suppress unsafe site or shared domain.' );
	}
	$home  = 'https://www.example.test';
	$flags = array( 'enabled' => false );
	$expect( ! str_contains( $render(), 'http.host eq' ), 'Paused installation must not suggest publishing routes.' );

	// Load the packaged Dutch translation independently of the test admin's locale.
	add_filter( 'plugin_locale', static fn() => 'nl_NL' );
	add_filter( 'locale', static fn() => 'nl_NL' );
	add_filter( 'determine_locale', static fn() => 'nl_NL' );
	unload_textdomain( 'wp-agent-readiness', true );
	Plugin::translations();
	$expect( 'Openbare inhoud' === __( 'Public content', 'wp-agent-readiness' ), 'The Dutch translation must load.' );
} finally {
	remove_filter( 'pre_option_home', $address );
	remove_filter( 'pre_option_wp_agent_readiness', $options );
	wp_set_current_user( $visitor );
}

WP_CLI::success( "Admin setup and localization passed $checks checks." );
