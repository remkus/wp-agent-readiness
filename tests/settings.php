<?php
/**
 * Integration checks for the native settings screen.
 *
 * Run with wp eval-file tests/settings.php on a disposable WordPress site with
 * the plugin loaded. All option values are supplied in memory for this process.
 *
 * @package WPAgentReadiness
 */

use WPAgentReadiness\Settings;

( defined( 'WP_CLI' ) && WP_CLI ) || exit;

$expect = static function ( bool $condition, string $reason ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $reason ) );
	}
};

$option = array();
$stored = static function () use ( &$option ) {
	return $option;
};
$policy = static function ( array $settings ): array {
	$settings['post_types'] = array( 'wpar_public', 'wpar_hidden', 'page' );
	$settings['signals']    = true;
	return $settings;
};

$fixtures = array(
	'wpar_public'   => array( 'public' => true ),
	'wpar_hidden'   => array( 'public' => false ),
	'wpar_excluded' => array(
		'public'              => true,
		'exclude_from_search' => true,
	),
	'wpar_internal' => array(
		'public'             => true,
		'publicly_queryable' => false,
	),
);
foreach ( $fixtures as $slug => $args ) {
	$expect( ! post_type_exists( $slug ), 'Unexpected existing test type.' );
	register_post_type( $slug, $args );
}

$original_user = get_current_user_id();
add_filter( 'pre_option_' . Settings::OPTION, $stored );
try {
	$defaults = Settings::get();
	$expect( array( 'post', 'page' ) === $defaults['post_types'], 'A new public post type must require opt-in.' );
	foreach ( array( 'enabled', 'markdown', 'skills', 'a2a', 'webmcp' ) as $flag ) {
		$expect( true === $defaults[ $flag ], 'Incorrect default for ' . $flag );
	}
	foreach ( array( 'poppy', 'access', 'prefix', 'signals' ) as $flag ) {
		$expect( false === $defaults[ $flag ], 'Unexpected opt-in for ' . $flag );
	}

	$option    = array(
		'unknown'    => 'drop',
		'enabled'    => '1',
		'webmcp'     => '0',
		'a2a'        => array( 1 ),
		'prefix'     => 'false',
		'intro'      => " <b>First</b>\nline ",
		'post_types' => array( '', 'page', 'wpar_public', 'wpar_public', 'wpar_hidden', 'wpar_internal', 'wpar_excluded', 'attachment', 'unknown', array() ),
	);
	$effective = Settings::get();
	$expect( array( 'page', 'wpar_public' ) === $effective['post_types'], 'Only eligible, distinct types may remain.' );
	$expect( ! isset( $effective['unknown'] ), 'Unexpected key survived validation.' );
	$expect( $effective['enabled'] && ! $effective['webmcp'] && ! $effective['a2a'] && ! $effective['prefix'], 'Invalid flags must stay off.' );
	$expect( 'First line' === $effective['intro'], 'Intro must be a single line of plain text.' );
	$expect( Settings::sanitize( $effective ) === $effective, 'Settings must survive a second sanitization pass.' );
	$long = Settings::sanitize( array( 'intro' => str_repeat( 'ë', 340 ) ) );
	$expect( str_repeat( 'ë', 320 ) === $long['intro'], 'The introduction must be bounded by characters.' );
	foreach ( array( array(), array( '' ), array( 'attachment' ), 'any', null ) as $selection ) {
		$option = array( 'post_types' => $selection );
		$expect( array() === Settings::get()['post_types'], 'An empty or invalid selection must stay empty.' );
	}
	$expect( ! Settings::sanitize( 'corrupt' )['enabled'], 'Malformed option must disable public output.' );

	$option = array( 'post_types' => array( 'post' ) );
	add_filter( 'wp_agent_readiness_settings', $policy );
	$expect( array( 'wpar_public', 'page' ) === Settings::get()['post_types'], 'Runtime overrides need validation.' );
	$expect( Settings::get()['signals'], 'A runtime policy may opt in to content signals.' );
	remove_filter( 'wp_agent_readiness_settings', $policy );
	$expect( array( 'post' ) === Settings::get()['post_types'], 'Runtime overrides must not change saved preferences.' );

	wp_set_current_user( 0 );
	ob_start();
	Settings::render();
	$expect( '' === ob_get_clean(), 'Anonymous visitors cannot render the settings screen.' );

	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/template.php';
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'fields' => 'ID',
			'number' => 1,
		)
	);
	$expect( ! empty( $admins ), 'The disposable site needs an administrator.' );
	wp_set_current_user( (int) $admins[0] );
	Settings::register_option();
	$registration = get_registered_settings()[ Settings::OPTION ];
	$expect( false === $registration['show_in_rest'], 'The settings must stay out of REST.' );
	$expect( array( Settings::class, 'sanitize' ) === $registration['sanitize_callback'], 'Missing Settings API validation.' );
	ob_start();
	Settings::render();
	$html = (string) ob_get_clean();
	$expect( str_contains( $html, 'name="_wpnonce"' ) && str_contains( $html, 'options.php' ), 'Missing native settings nonce or destination.' );
	$expect( str_contains( $html, 'value="wpar_public"' ) && ! str_contains( $html, 'value="wpar_internal"' ), 'The form must list only eligible post types.' );
	$expect( str_contains( $html, 'name="wp_agent_readiness[post_types][]" value=""' ), 'A fully unchecked list needs an empty form value.' );
} finally {
	remove_filter( 'wp_agent_readiness_settings', $policy );
	remove_filter( 'pre_option_' . Settings::OPTION, $stored );
	wp_set_current_user( $original_user );
	foreach ( array_keys( $fixtures ) as $slug ) {
		unregister_post_type( $slug );
	}
}

WP_CLI::success( 'Settings, permissions, policy overrides and option validation passed.' );
