<?php
/**
 * WordPress hook registration.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Register hooks once for regular, network-activated and must-use deployments.
 */
final class Plugin {

	/** Exact opt-in policy for both the virtual file and manual instructions. */
	public const SIGNAL = 'Content-Signal: search=yes, ai-input=yes, ai-train=no';

	/**
	 * Register front-end callbacks and the per-site settings screen.
	 *
	 * Uses exact paths on parse_request so no rewrite flush or activation hook is needed.
	 *
	 * @return void
	 */
	public static function register(): void {
		Settings::register();
		add_action( 'init', array( self::class, 'translations' ) );
		add_action( 'parse_request', array( Router::class, 'dispatch' ), 0, 0 );
		add_action( 'template_redirect', array( Homepage::class, 'prepare' ), 9, 0 );
		add_filter( 'robots_txt', array( self::class, 'signals' ), 100, 2 );
	}

	/**
	 * Locate bundled translations in either plugins directory.
	 *
	 * @return void
	 */
	public static function translations(): void {
		$directory = dirname( WP_AGENT_READINESS_FILE );
		if ( str_starts_with( wp_normalize_path( $directory ) . '/', trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) ) ) ) {
			load_muplugin_textdomain( 'wp-agent-readiness', basename( $directory ) . '/languages' );
			return;
		}
		load_plugin_textdomain( 'wp-agent-readiness', false, dirname( plugin_basename( WP_AGENT_READINESS_FILE ) ) . '/languages' );
	}

	/**
	 * Insert the approved policy once in a wildcard group of virtual robots.txt.
	 *
	 * Preserves all existing directives. A previous signal or usage declaration
	 * takes precedence even if another plugin expresses it in a different group.
	 *
	 * @param string $text      Existing virtual robots.txt.
	 * @param bool   $indexable WordPress public indexing flag.
	 * @return string Robots content, unchanged unless the administrator opted in.
	 */
	public static function signals( string $text, bool $indexable ): string {
		if ( ! $indexable || ! Site::enabled( 'signals' ) || preg_match( '/^[\t ]*content-(?:signal|usage)[\t ]*:/im', $text ) ) {
			return $text;
		}
		$directive = self::SIGNAL;
		$newline   = str_contains( $text, "\r\n" ) ? "\r\n" : "\n";
		$pattern   = '/^([\t ]*user-agent[\t ]*:[\t ]*\*[\t ]*(?:#[^\r\n]*)?)(?=\r?$)/im';
		return preg_replace( $pattern, '$1' . $newline . $directive, $text, 1 ) ?? $text;
	}
}
