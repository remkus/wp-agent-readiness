<?php
/**
 * Homepage representation and front-end discovery.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Expose a compact, public directory without rendering blocks or executing shortcodes.
 */
final class Homepage {

	/**
	 * Register front-end assets and negotiate only the canonical homepage.
	 *
	 * @return void
	 */
	public static function prepare(): void {
		if ( ! is_front_page() || is_paged() || is_preview() || is_search() || is_feed() || is_embed()
			|| is_404() || is_trackback() || '/' !== Site::request_path() || ! Site::is_public()
			|| ! in_array( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ), array( 'GET', 'HEAD' ), true ) ) {
			return;
		}

		$markdown = Site::enabled( 'markdown' );
		if ( ! headers_sent() ) {
			if ( $markdown ) {
				header( 'Vary: Accept', false );
				$accept = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ?? '' ) );
				if ( self::prefers_markdown( $accept ) ) {
					self::send_markdown();
				}
				header( 'Link: <' . Site::url( '/index.md' ) . '>; rel="alternate"; type="text/markdown"', false );
			}
			header( 'Link: <' . Site::url( '/.well-known/api-catalog' ) . '>; rel="api-catalog"; type="application/linkset+json"', false );
			header( 'Link: <' . Site::url( '/.well-known/ai-catalog.json' ) . '>; rel="ai-catalog"; type="application/ai-catalog+json"', false );
		}
		add_action( 'wp_head', array( self::class, 'metadata' ), 3 );
		if ( Site::enabled( 'webmcp' ) ) {
			add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		}
	}

	/**
	 * Require an explicit Markdown preference. HTML wins when it is listed first at equal weight.
	 *
	 * Wildcard media ranges alone never select Markdown. An explicit HTML range
	 * takes precedence over its wildcard fallback. Ignore invalid quality values.
	 *
	 * @param string $accept HTTP Accept field value.
	 * @return bool Whether to serve a directory instead of the themed HTML page.
	 */
	public static function prefers_markdown( string $accept ): bool {
		$weights = array();
		foreach ( explode( ',', strtolower( $accept ) ) as $index => $item ) {
			$parts = array_map( 'trim', explode( ';', $item ) );
			$type  = array_shift( $parts );
			if ( ! in_array( $type, array( 'text/markdown', 'text/html', 'text/*', '*/*' ), true ) ) {
				continue;
			}
			$weight = 1.0;
			foreach ( $parts as $part ) {
				if ( str_starts_with( $part, 'q=' ) ) {
					$weight = preg_match( '/^q=(?:0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)$/D', $part ) ? (float) substr( $part, 2 ) : 0.0;
					break;
				}
			}
			if ( ! isset( $weights[ $type ] ) || $weight > $weights[ $type ][0] ) {
				$weights[ $type ] = array( $weight, $index );
			}
		}
		$md   = $weights['text/markdown'] ?? array( 0.0, PHP_INT_MAX );
		$html = $weights['text/html'] ?? $weights['text/*'] ?? $weights['*/*'] ?? array( 0.0, PHP_INT_MAX );
		return $md[0] > $html[0] || ( $md[0] > 0 && $md[0] === $html[0] && $md[1] < $html[1] );
	}

	/**
	 * Get matching metadata for HTML and Markdown.
	 *
	 * @return array<string,string> Instructions and URL template for public search.
	 */
	private static function metadata_fields(): array {
		return array(
			'instructions'  => __( 'Search public titles by keyword. Results include up to ten links in Markdown.', 'wp-agent-readiness' ),
			'endpoint'      => Site::url( '/.well-known/search' ) . '?q={query}',
			'method'        => 'GET',
			'documentation' => Site::url( '/.well-known/agent-search-openapi.json' ),
		);
	}

	/**
	 * Insert discovery links and a browser-readable search template into the document head.
	 *
	 * @return void
	 */
	public static function metadata(): void {
		foreach ( self::metadata_fields() as $key => $value ) {
			printf( '<meta name="agent:%s" content="%s">' . "\n", esc_attr( $key ), esc_attr( $value ) );
		}
		foreach ( array(
			'api-catalog' => 'api-catalog',
			'ai-catalog'  => 'ai-catalog.json',
			'ard'         => 'ard.json',
		) as $rel => $path ) {
			printf( '<link rel="%s" href="%s">' . "\n", esc_attr( $rel ), esc_url( Site::url( '/.well-known/' . $path ) ) );
		}
		if ( Site::enabled( 'markdown' ) ) {
			printf( '<link rel="alternate" type="text/markdown" href="%s">' . "\n", esc_url( Site::url( '/index.md' ) ) );
		}
	}

	/**
	 * Use an external browser script without injecting executable site content.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		wp_enqueue_script(
			'wp-agent-readiness',
			plugins_url( 'assets/search.js', WP_AGENT_READINESS_FILE ),
			array(),
			WP_AGENT_READINESS_VERSION,
			array( 'strategy' => 'defer' )
		);
	}

	/**
	 * Escape a one-line site title or introduction as Markdown text.
	 *
	 * @param string $value Plain text.
	 * @return string Safe inline content.
	 */
	private static function literal( string $value ): string {
		return addcslashes( htmlspecialchars( $value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ), "\\\x60*_[]#!|>~" );
	}

	/**
	 * Build a directory from site metadata and up to five recent, independently vetted links.
	 *
	 * @return string UTF-8 Markdown including search front matter.
	 */
	public static function markdown(): string {
		$lines = array( '---', 'agent:' );
		foreach ( self::metadata_fields() as $key => $value ) {
			$lines[] = '  ' . $key . ': ' . wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		$lines[] = '---';
		$lines[] = '# ' . self::literal( Site::name() );
		$intro   = Site::description();
		if ( '' !== $intro ) {
			$lines[] = "\n" . self::literal( $intro );
		}
		$lines[] = "\n[" . __( 'Visit the website', 'wp-agent-readiness' ) . '](<' . Site::url() . '>)';
		$links   = self::recent();
		if ( $links ) {
			$lines[] = "\n## " . __( 'Recent publications', 'wp-agent-readiness' ) . "\n";
			$lines   = array_merge( $lines, $links );
		}
		$lines[] = "\n## " . __( 'Search', 'wp-agent-readiness' ) . "\n";
		$lines[] = self::metadata_fields()['instructions'];
		$lines[] = "\n[" . __( 'Search documentation', 'wp-agent-readiness' ) . '](<' . Site::url( '/.well-known/agent-search-openapi.json' ) . '>)';
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Avoid template rendering and keep the anonymous user context for the entire query.
	 *
	 * @return list<string> Validated Markdown list items.
	 */
	private static function recent(): array {
		$types = Settings::get()['post_types'];
		if ( ! $types ) {
			return array();
		}
		$visitor = get_current_user_id();
		try {
			if ( $visitor ) {
				wp_set_current_user( 0 );
			}
			$query = new \WP_Query(
				array(
					'post_type'              => $types,
					'post_status'            => 'publish',
					'has_password'           => false,
					'posts_per_page'         => 12,
					'ignore_sticky_posts'    => true,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);
			$links = array();
			foreach ( $query->posts as $post ) {
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				$link = Search::link( $post );
				if ( null !== $link ) {
					$links[] = '- ' . $link;
				}
				if ( 5 === count( $links ) ) {
					break;
				}
			}
			return $links;
		} finally {
			if ( $visitor ) {
				wp_set_current_user( $visitor );
			}
		}
	}

	/**
	 * Return the directory without allowing caches to confuse it with HTML.
	 *
	 * @return never
	 */
	public static function send_markdown(): never {
		try {
			$body = self::markdown();
		} catch ( \Throwable $error ) {
			Router::unavailable();
		}
		header( 'Link: <' . Site::url() . '>; rel="alternate"; type="text/html"', false );
		Router::send( 200, 'text/markdown', $body );
	}
}
