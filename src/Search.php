<?php
/**
 * Anonymous, title-only lookup shared by the public discovery interfaces.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

use InvalidArgumentException;
use RuntimeException;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Check every result independently of the search provider and the requesting user.
 *
 * The same publication rules apply when linking to a post outside search results.
 * No excerpts, body text, snippets, match counts or post metadata are returned.
 */
final class Search {
	/** Maximum number of unique links included in one response. */
	private const LIMIT = 10;

	/**
	 * Reject internal objects even if an extension marks their type public.
	 *
	 * Types outside this denylist must also be public, viewable, searchable
	 * and selected for this site.
	 *
	 * @param string $name Registered post type slug.
	 * @return bool Whether the type may be considered for publication.
	 */
	public static function safe_type( string $name ): bool {
		return ! in_array(
			$name,
			array(
				'attachment',
				'revision',
				'nav_menu_item',
				'custom_css',
				'customize_changeset',
				'oembed_cache',
				'user_request',
				'wp_block',
				'wp_template',
				'wp_template_part',
				'wp_global_styles',
				'wp_navigation',
				'wp_font_family',
				'wp_font_face',
				'product_variation',
				'shop_order',
				'shop_order_refund',
				'shop_coupon',
				'shop_subscription',
				'shop_order_placehold',
			),
			true
		);
	}

	/**
	 * Validate one line of UTF-8 before normalization or database access.
	 *
	 * Count Unicode code points independently of the optional mbstring extension.
	 * Reject format controls, line separators and whitespace-only input.
	 *
	 * @param mixed $query Raw unslashed search parameter.
	 * @return bool Whether the input contains 1–160 valid characters.
	 */
	public static function valid( mixed $query ): bool {
		return is_string( $query )
			&& strlen( $query ) <= 640
			&& 1 === preg_match( '/\A[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]{1,160}\z/u', $query )
			&& 1 === preg_match( '/\S/u', $query );
	}

	/**
	 * Return up to ten links with a stable heading for Search for Agents.
	 *
	 * @param string $query Unslashed plain-text query.
	 * @return string UTF-8 Markdown without any reflection of the supplied query.
	 * @throws InvalidArgumentException If the input is malformed.
	 * @throws RuntimeException If the site's public interface is unavailable.
	 */
	public static function markdown( string $query ): string {
		if ( ! self::valid( $query ) ) {
			throw new InvalidArgumentException( esc_html__( 'Enter a single line of 1 to 160 characters.', 'wp-agent-readiness' ) );
		}

		$visitor = get_current_user_id();
		try {
			if ( $visitor ) {
				wp_set_current_user( 0 );
			}
			if ( ! Site::is_public() ) {
				throw new RuntimeException( esc_html__( 'Public search is unavailable.', 'wp-agent-readiness' ) );
			}
			$links = self::find( trim( sanitize_text_field( $query ) ) );
		} finally {
			if ( $visitor ) {
				wp_set_current_user( $visitor );
			}
		}

		// The protocol identifies responses by this literal heading, including empty results.
		$lines = array( '# Search results' );
		foreach ( $links as $link ) {
			$lines[] = '## ' . $link;
		}
		if ( ! $links ) {
			$lines[] = __( 'No public titles matched. Try a shorter phrase.', 'wp-agent-readiness' );
		}

		return implode( "\n\n", $lines ) . "\n";
	}

	/**
	 * Query a bounded candidate set without disabling third-party query filters.
	 *
	 * WordPress interprets an empty post-type array as a request for other types.
	 * Return early in that case and repeat the title test after all search filters.
	 *
	 * @param string $term Normalized search phrase.
	 * @return list<string> Unique Markdown links in the site's search order.
	 */
	private static function find( string $term ): array {
		$types = Settings::get()['post_types'];
		if ( ! $types || ! self::valid( $term ) || ! preg_match( '/[\p{L}\p{N}]/u', $term ) ) {
			return array();
		}

		/**
		 * Veto a query before running a search. A veto produces ordinary empty results.
		 *
		 * @param bool   $allowed Whether the query may run. Preserve previous vetoes.
		 * @param string $term    Sanitized search phrase.
		 */
		if ( true !== apply_filters( 'wp_agent_readiness_allow_query', true, $term ) ) {
			return array();
		}

		$search = new WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'has_password'           => false,
				's'                      => $term,
				'sentence'               => true,
				'search_columns'         => array( 'post_title' ),
				'posts_per_page'         => self::LIMIT * 2,
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'cache_results'          => true,
				'update_post_term_cache' => false,
			)
		);

		$links = array();
		foreach ( $search->posts as $hit ) {
			if ( ! $hit instanceof WP_Post ) {
				continue;
			}
			$link = self::public_link( $hit, $types, $term );
			if ( null !== $link ) {
				$links[ $link ] = $link;
			}
			if ( count( $links ) >= self::LIMIT ) {
				break;
			}
		}

		return array_values( $links );
	}

	/**
	 * Check whether this site may publish the supplied post's title and permalink.
	 *
	 * @param WP_Post $post Candidate from the current site.
	 * @return bool Whether the post has an eligible title and local link.
	 */
	public static function is_allowed( WP_Post $post ): bool {
		return null !== self::link( $post );
	}

	/**
	 * Build a Markdown link using the same anonymous policy as the search endpoint.
	 *
	 * @param WP_Post $post Candidate from the current site.
	 * @return string|null Safe Markdown link or null when the post is excluded.
	 */
	public static function link( WP_Post $post ): ?string {
		$visitor = get_current_user_id();
		try {
			if ( $visitor ) {
				wp_set_current_user( 0 );
			}
			return Site::is_public() ? self::public_link( $post, Settings::get()['post_types'] ) : null;
		} finally {
			if ( $visitor ) {
				wp_set_current_user( $visitor );
			}
		}
	}

	/**
	 * Recheck the stored post after any search plugin has supplied its candidates.
	 *
	 * Use a freshly resolved post and title. An external index can be out of date,
	 * supply replacement titles or match terms in a field that must stay hidden.
	 *
	 * @param WP_Post  $candidate Candidate post. Only its ID is trusted as a lookup key.
	 * @param string[] $types     Selected public post types.
	 * @param string   $term      Required phrase, or an empty string outside search.
	 * @return string|null Escaped title and canonical local destination, or null.
	 */
	private static function public_link( WP_Post $candidate, array $types, string $term = '' ): ?string {
		if ( $candidate->ID <= 0 ) {
			return null;
		}
		$post = get_post( $candidate->ID );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password
			|| $candidate->post_title !== $post->post_title || ! self::safe_type( $post->post_type )
			|| ! in_array( $post->post_type, $types, true )
			|| ! is_post_publicly_viewable( $post ) ) {
			return null;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->public || $type->exclude_from_search || self::excluded( $post ) ) {
			return null;
		}

		// Respect redactions made by the site's title filters for logged-out visitors.
		$title = self::plain_title( get_the_title( $post ) );
		if ( '' === $title || ( '' !== $term && 1 !== preg_match( '/' . preg_quote( remove_accents( $term ), '/' ) . '/iu', remove_accents( $title ) ) ) ) {
			return null;
		}

		$url = get_permalink( $post );
		if ( ! self::local_url( $url, $post->ID ) ) {
			return null;
		}

		/**
		 * Veto an otherwise eligible post before it reaches any public document.
		 *
		 * @param bool    $allowed Whether to publish this link. Preserve previous vetoes.
		 * @param WP_Post $post    Copy of the published post.
		 * @param string  $url     Validated local permalink.
		 */
		if ( true !== apply_filters( 'wp_agent_readiness_allow_post', true, clone $post, $url ) ) {
			return null;
		}

		$label = htmlspecialchars( $title, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		return '[' . addcslashes( $label, "\\\x60*_[]#!|~" ) . '](<' . $url . '>)';
	}

	/**
	 * Normalize a filtered title to one line, discarding malformed filter values.
	 *
	 * @param mixed $value Value returned by the site's title filters.
	 * @return string Plain text or an empty string when the title is hidden.
	 */
	private static function plain_title( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$title = html_entity_decode( wp_strip_all_tags( $value, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/[\p{Z}\p{Cc}\p{Cf}]+/u', ' ', $title ) );
	}

	/**
	 * Enforce explicit per-post indexing flags and WooCommerce search visibility.
	 *
	 * @param WP_Post $post Published post under consideration.
	 * @return bool Whether an explicit exclusion was found.
	 */
	private static function excluded( WP_Post $post ): bool {
		$id = $post->ID;
		if ( '1' === get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true )
			|| 'yes' === get_post_meta( $id, '_seopress_robots_index', true )
			|| '1' === get_post_meta( $id, '_aioseop_noindex', true ) ) {
			return true;
		}
		$robots = (array) get_post_meta( $id, 'rank_math_robots', true );
		if ( in_array( 'noindex', $robots, true ) || in_array( 'none', $robots, true ) ) {
			return true;
		}

		return 'product' === $post->post_type && taxonomy_exists( 'product_visibility' )
			&& false !== is_object_in_term( $id, 'product_visibility', 'exclude-from-search' );
	}

	/**
	 * Require a canonical permalink under this site's HTTPS home directory.
	 *
	 * Plain WordPress links may carry a single ID parameter for the current post.
	 * Reject arbitrary query strings, preview links and parent-directory traversal.
	 *
	 * @param mixed $url     Permalink after WordPress filters.
	 * @param int   $post_id Expected post ID for plain permalinks.
	 * @return bool Whether the URL is safe to use as a Markdown destination.
	 */
	private static function local_url( mixed $url, int $post_id ): bool {
		$base = trailingslashit( Site::url() );
		if ( ! is_string( $url ) || ! str_starts_with( $url, $base ) || preg_match( '/[<>\\\\\s#\x00-\x1F\x7F]/', $url ) ) {
			return false;
		}

		$path = substr( $url, strlen( $base ) );
		if ( str_contains( $path, '?' ) ) {
			return '?p=' . $post_id === $path || '?page_id=' . $post_id === $path;
		}
		if ( preg_match( '/%(?:2f|5c|25|00|0a|0d)/i', $path ) ) {
			return false;
		}
		return ! preg_match( '~(?:^|/)\.{1,2}(?:/|$)|^(?:/|wp-admin\b|wp-json\b|[^/]*\.php\b)~i', rawurldecode( $path ) );
	}
}
