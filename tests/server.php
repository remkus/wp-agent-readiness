<?php
/**
 * Local HTTP fixture. Never install this file on a public server.
 *
 * The CLI server simulates a TLS terminator and a theme with wp_head().
 * The driver chooses an empty document root, so no local files are served.
 *
 * @package WPAgentReadiness
 */

if ( 'cli-server' !== PHP_SAPI || '127.0.0.1' !== ( $_SERVER['REMOTE_ADDR'] ?? '' ) ) {
	exit;
}

$site_path = getenv( 'WP_TEST_PATH' );
if ( ! $site_path || ! is_file( $site_path . '/.wp-agent-readiness-test' ) ) {
	http_response_code( 503 );
	exit;
}

$_SERVER['HTTPS']       = 'on';
$_SERVER['SERVER_PORT'] = '443';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF']    = '/index.php';
define( 'WP_USE_THEMES', true );

require $site_path . '/wp-load.php';

if ( 'https://archive.example.test' !== get_option( 'home' ) ) {
	http_response_code( 503 );
	exit;
}

// Exercise alternate configurations without mutating the database between HTTP requests.
$fixture = $_SERVER['HTTP_X_FIXTURE'] ?? '';
if ( 'hidden' === $fixture ) {
	add_filter( 'pre_option_blog_public', '__return_zero' );
} elseif ( 'optional' === $fixture || 'off' === $fixture ) {
	add_filter(
		'wp_agent_readiness_settings',
		static function ( array $settings ) use ( $fixture ): array {
			foreach ( array( 'prefix', 'signals', 'poppy', 'access', 'markdown', 'skills', 'webmcp', 'a2a' ) as $feature ) {
				$settings[ $feature ] = 'optional' === $fixture;
			}
			return $settings;
		}
	);
}

add_action(
	'template_redirect',
	static function (): void {
		if ( is_robots() ) {
			return;
		}
		// Make fall-through to WordPress observable independently of the installed theme.
		header( 'X-Test-Theme: reached' );
		echo '<!doctype html><html><head>';
		wp_head();
		echo '</head><body>';
		wp_footer();
		echo '</body></html>';
		exit;
	},
	99
);

wp();
require ABSPATH . WPINC . '/template-loader.php';
