<?php
/**
 * Site identity, request boundaries and publishing policy.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Resolve every URL and policy against the current blog, including after switch_to_blog().
 */
final class Site {

	/**
	 * Build a public URL from the configured home address, independent of incoming proxy headers.
	 *
	 * @param string $path Internal application path, relative to this blog.
	 * @return string Absolute site URL.
	 */
	public static function url( string $path = '/' ): string {
		return rtrim( home_url( '/' ), '/' ) . '/' . ltrim( $path, '/' );
	}

	/**
	 * Read a site name suitable for JSON, Markdown and plain-text descriptions.
	 *
	 * @return string Site title, falling back to the configured host.
	 */
	public static function name(): string {
		$name = self::plain( get_bloginfo( 'name' ) );
		return '' !== $name ? $name : (string) wp_parse_url( self::url(), PHP_URL_HOST );
	}

	/**
	 * Get the administrator's introduction or the site's public tagline.
	 *
	 * @return string Single line of plain text, possibly empty.
	 */
	public static function description(): string {
		$intro = Settings::get()['intro'];
		return self::plain( '' !== $intro ? $intro : get_bloginfo( 'description' ) );
	}

	/**
	 * Normalize site-controlled labels before escaping for a specific output context.
	 *
	 * @param string $value Text from a WordPress option.
	 * @return string Single line without tags or control characters.
	 */
	private static function plain( string $value ): string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[\s\p{Cc}]+/u', ' ', wp_strip_all_tags( $value, true ) ) );
	}

	/**
	 * Get the public site's language rather than the current visitor's dashboard language.
	 *
	 * @return string BCP 47 style language tag.
	 */
	public static function language(): string {
		$tag = str_replace( '_', '-', get_bloginfo( 'language' ) );
		return preg_match( '/^[a-z]{2,3}(?:-[a-z0-9]{1,8})*$/iD', $tag ) ? $tag : 'en';
	}

	/**
	 * Detect earlier discovery packages that own overlapping routes.
	 *
	 * @return bool Whether a known legacy package has loaded.
	 */
	public static function conflict(): bool {
		$owners = array(
			'SiteTools\PublicSite\Plugin',
			'SiteTools\AgentDiscovery\Plugin',
			'SiteTools\HomepageMarkdown\Homepage',
			'SiteTools\PublicMarkdown\Representation',
			'KrachtArchief\Discovery\PublicSite',
		);
		foreach ( $owners as $class ) {
			if ( class_exists( $class, false ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Require public indexing, HTTPS and a single owner of the public routes.
	 *
	 * @return bool Whether the current site may publish discovery responses.
	 */
	public static function is_public(): bool {
		if ( self::conflict() || '1' !== (string) get_option( 'blog_public' ) || ! Settings::get()['enabled'] ) {
			return false;
		}

		if ( is_multisite() ) {
			$site = get_site();
			if ( ! $site || $site->deleted || $site->spam || $site->archived || ! $site->public ) {
				return false;
			}
		}

		$parts = wp_parse_url( self::url() );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] )
			|| array_intersect( array( 'user', 'pass', 'query', 'fragment' ), array_keys( $parts ) ) ) {
			return false;
		}

		/**
		 * Veto all publication, for example on a members-only site.
		 *
		 * @param bool $allowed Whether the site may publish.
		 */
		return true === apply_filters( 'wp_agent_readiness_is_public', true );
	}

	/**
	 * Check a feature flag after applying site and origin constraints.
	 *
	 * @param string $feature Boolean settings key.
	 * @return bool True if this blog can serve the feature.
	 */
	public static function enabled( string $feature ): bool {
		if ( ! self::is_public() || true !== ( Settings::get()[ $feature ] ?? null ) ) {
			return false;
		}
		$root_only = in_array( $feature, array( 'access', 'poppy', 'signals' ), true );
		return ! $root_only || '/' === wp_parse_url( self::url(), PHP_URL_PATH );
	}

	/**
	 * Return an exact path on the canonical authority, without decoding slashes or dot segments.
	 *
	 * @param string $authority Host and optional port supplied by the HTTP request.
	 * @param string $uri       Request target, including any query string.
	 * @return string|null Blog-relative path or null for a different host or blog.
	 */
	public static function path( string $authority, string $uri ): ?string {
		$parts = wp_parse_url( self::url() );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$origin = $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}
		$base = $parts['path'] ?? '/';
		$path = explode( '?', $uri, 2 )[0];
		if ( 0 !== strcasecmp( $authority, $origin ) || ! str_starts_with( $path, $base ) ) {
			return null;
		}
		return '/' . substr( $path, strlen( $base ) );
	}

	/**
	 * Inspect the current HTTP request without accepting forwarded host headers.
	 *
	 * @return string|null Blog-relative path, or null when the host does not match.
	 */
	public static function request_path(): ?string {
		// Exact comparisons only. Sanitization could turn a malformed path into a valid route.
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return self::path(
			wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ),
			wp_unslash( $_SERVER['REQUEST_URI'] ?? '' )
		);
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}
}
