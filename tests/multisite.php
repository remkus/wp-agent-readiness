<?php
/**
 * Exercise two independent sites in a real subdirectory network.
 *
 * Set WP_TEST_MULTISITE=1 when running tools/integration.sh. This fixture
 * creates one blog and changes both blogs' settings in the disposable database.
 *
 * @package WPAgentReadiness
 */

use WPAgentReadiness\ArchiveAgent;
use WPAgentReadiness\Documents;
use WPAgentReadiness\Settings;
use WPAgentReadiness\Site;

( defined( 'WP_CLI' ) && WP_CLI ) || exit;

if ( ! is_file( ABSPATH . '.wp-agent-readiness-test' ) || 'local' !== wp_get_environment_type()
	|| ! is_multisite() || ! is_main_site() || is_subdomain_install() || ! is_super_admin()
	|| 'https://archive.example.test' !== get_option( 'home' ) ) {
	throw new RuntimeException( 'Use the disposable network created by tools/integration.sh.' );
}

$checks = 0;
$expect = static function ( bool $condition, string $reason ) use ( &$checks ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $reason ) );
	}
	++$checks;
};

$main_id = get_current_blog_id();
$docs    = new Documents();
$options = array(
	'enabled'    => true,
	'a2a'        => false,
	'intro'      => 'Network home',
	'post_types' => array( 'post' ),
	'access'     => true,
	'poppy'      => true,
	'signals'    => true,
);
update_option( Settings::OPTION, $options );
$root_settings = Settings::get();
$expect( Site::is_public() && Site::enabled( 'signals' ), 'The root should publish after opt-in.' );
$expect( null !== $docs->get( '/auth.md' ) && null !== $docs->get( '/.well-known/poppy.json' ), 'Missing root documents.' );
$expect( null === $docs->get( ArchiveAgent::CARD_PATH ), 'A2A should be disabled on the main site.' );

$child_id = wp_insert_site(
	array(
		'domain'  => 'archive.example.test',
		'path'    => '/library/',
		'public'  => 1,
		'title'   => 'Library',
		'user_id' => get_current_user_id(),
	)
);
if ( is_wp_error( $child_id ) ) {
	throw new RuntimeException( esc_html( $child_id->get_error_message() ) );
}

switch_to_blog( $child_id );
try {
	$expect( 'https://archive.example.test/library/' === Site::url(), 'Switching blogs should change the canonical address.' );
	$expect( '1' === (string) get_option( 'blog_public' ), 'The fresh blog must allow indexing to test the plugin default.' );
	$expect( false === get_option( Settings::OPTION ), 'A new blog should have no saved plugin settings.' );
	$expect( ! Settings::get()['enabled'] && ! Site::is_public(), 'New network sites must start with discovery disabled.' );

	$options['a2a']        = true;
	$options['intro']      = 'Library introduction';
	$options['post_types'] = array( 'page' );
	update_option( Settings::OPTION, $options );
	$child_settings = Settings::get();
	$expect( Site::is_public() && Site::enabled( 'a2a' ), 'Enabling a subsite should enable its own agent.' );
	$expect( array( 'page' ) === $child_settings['post_types'] && 'Library introduction' === Site::description(), 'Wrong subsite preferences.' );
	foreach ( array( 'access', 'poppy', 'signals' ) as $feature ) {
		$expect( $child_settings[ $feature ] && ! Site::enabled( $feature ), 'Root-only feature available on a subsite ' . $feature );
	}
	$expect( null === $docs->get( '/auth.md' ) && null === $docs->get( '/.well-known/poppy.json' ), 'Subsite claimed a root document.' );
	$expect( null === Site::path( 'archive.example.test', '/index.md' ), 'Subsite matched a root path.' );
	$expect( '/index.md' === Site::path( 'archive.example.test', '/library/index.md' ), 'Subsite path did not resolve.' );

	// Reuse the same provider instance to catch cached metadata from the root.
	$card = $docs->get( ArchiveAgent::CARD_PATH );
	$expect( null !== $card, 'Subsite agent card is missing.' );
	$body = json_decode( $card[1], true, 32, JSON_THROW_ON_ERROR );
	$expect( 'https://archive.example.test/library/agents/search' === $body['supportedInterfaces'][0]['url'], 'Subsite lost its path in the agent card.' );
} finally {
	restore_current_blog();
}

$expect( get_current_blog_id() === $main_id && Settings::get() === $root_settings, 'Writing subsite settings changed the root.' );
$expect( 'Network home' === Site::description() && null === $docs->get( ArchiveAgent::CARD_PATH ), 'Subsite metadata persisted on the root.' );
$expect( Site::enabled( 'signals' ) && null !== $docs->get( '/auth.md' ), 'Root-only features did not return after switching back.' );

// Re-read saved preferences and check that WordPress can veto a published site.
switch_to_blog( $child_id );
try {
	$expect( Settings::get() === $child_settings, 'The child lost its saved preferences.' );
	$archived = wp_update_site( $child_id, array( 'archived' => 1 ) );
	$expect( ! is_wp_error( $archived ) && ! Site::is_public(), 'An archived site must stop publishing.' );
} finally {
	restore_current_blog();
}
$expect( Site::is_public() && ! ms_is_switched(), 'Archiving a child affected the root.' );

WP_CLI::success( "Multisite isolation passed $checks checks." );
