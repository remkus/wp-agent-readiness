<?php
/**
 * Run with wp eval-file on a disposable HTTPS .test installation.
 *
 * @package WPAgentReadiness
 */

use WPAgentReadiness\Search;
use WPAgentReadiness\Site;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! str_ends_with( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '.test' ) ) {
	throw new RuntimeException( 'Only run these fixtures on a throwaway .test installation.' );
}

$checks = 0;
$expect = static function ( bool $ok, string $label ) use ( &$checks ): void {
	if ( ! $ok ) {
		throw new RuntimeException( esc_html( $label ) );
	}
	++$checks;
};

$original = get_current_user_id();
$admins   = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
	)
);
$ids      = array();
$token    = 'Aready' . wp_generate_password( 8, false );
$create   = static function ( string $title, array $overrides = array() ) use ( &$ids ): WP_Post {
	$id = wp_insert_post(
		$overrides + array(
			'post_title'  => $title,
			'post_status' => 'publish',
			'post_type'   => 'post',
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( esc_html( $id->get_error_message() ) );
	}
	$ids[] = $id;
	return get_post( $id );
};

try {
	$expect( Site::is_public() && ! empty( $admins ), 'Use a public HTTPS fixture with an administrator.' );
	$expect( Search::safe_type( 'post' ) && Search::safe_type( 'page' ), 'Permit ordinary public content types.' );
	foreach ( array( 'attachment', 'wp_navigation', 'user_request', 'shop_coupon', 'shop_order', 'shop_order_refund' ) as $internal ) {
		$expect( ! Search::safe_type( $internal ), 'Exclude internal type ' . $internal );
	}
	$expect( Search::valid( str_repeat( 'é', 160 ) ), 'Unicode limit is based on characters.' );
	foreach ( array( null, 123, array(), '', " \u{00A0}", "a\0b", "a\n", "\xC3\x28", "\u{202E}abc", str_repeat( 'é', 161 ) ) as $bad ) {
		$expect( ! Search::valid( $bad ), 'Reject empty, malformed and oversized queries.' );
	}
	try {
		Search::markdown( '' );
		$expect( false, 'Empty queries must throw.' );
	} catch ( InvalidArgumentException $expected ) {
		$expect( true, 'An empty query is invalid.' );
	}

	$public      = $create( "$token [Public](https://example.invalid)" );
	$body        = $create( 'Regular public post', array( 'post_content' => $token ) );
	$sample_page = $create( "$token Page", array( 'post_type' => 'page' ) );
	$draft       = $create( "$token Draft", array( 'post_status' => 'draft' ) );
	$denied      = array(
		$draft,
		$create( "$token Subscriber", array( 'post_password' => 'locked' ) ),
		$create( "$token Private", array( 'post_status' => 'private' ) ),
		$create( "$token Yoast", array( 'meta_input' => array( '_yoast_wpseo_meta-robots-noindex' => '1' ) ) ),
		$create( "$token Rank", array( 'meta_input' => array( 'rank_math_robots' => array( 'noindex' ) ) ) ),
		$create( "$token SEO", array( 'meta_input' => array( '_seopress_robots_index' => 'yes' ) ) ),
	);

	$admin_id = (int) $admins[0]->ID;
	wp_set_current_user( $admin_id );
	foreach ( $denied as $blocked ) {
		$expect( ! Search::is_allowed( $blocked ), 'Skip ' . $blocked->post_title );
	}
	$expect( Search::is_allowed( $sample_page ), 'Published page is viewable.' );
	$expect( str_contains( (string) Search::link( $public ), '\\[Public\\]' ), 'Escape Markdown link syntax in titles.' );

	$results = Search::markdown( $token );
	$expect( str_starts_with( $results, '# Search results' ), 'Include the search response heading.' );
	$expect( 2 === substr_count( $results, '## [' ), 'Return only public title matches.' );
	$expect( str_contains( $results, get_permalink( $sample_page ) ) && str_contains( $results, get_permalink( $public ) ), 'Both public links present.' );
	$expect( get_current_user_id() === $admin_id, 'Restore the visitor after searching.' );

	$mask = static function ( string $title, int $post_id ) use ( $public ): string {
		return ! is_user_logged_in() && $public->ID === $post_id ? '' : $title;
	};
	add_filter( 'the_title', $mask, 10, 2 );
	$expect( null === Search::link( $public ) && 1 === substr_count( Search::markdown( $token ), '## [' ), 'Honor anonymous title redactions.' );
	remove_filter( 'the_title', $mask );

	// Model an external index with stale status, altered titles and body-only hits.
	$stale                = clone $draft;
	$stale->post_status   = 'publish';
	$stale->post_title    = "$token Stale";
	$fake                 = clone $body;
	$fake->post_title     = "$token Body";
	$redacted             = clone $sample_page;
	$redacted->post_title = '';
	$supply               = static function () use ( $stale, $fake, $redacted, $public ): array {
		return array( $stale, $fake, $redacted, $public, $public );
	};
	add_filter( 'the_posts', $supply );
	$expect( 1 === substr_count( Search::markdown( $token ), '## [' ), 'Recheck status and titles, then deduplicate.' );
	remove_filter( 'the_posts', $supply );

	$deny_page = static function ( bool $allowed, WP_Post $candidate, string $url ) use ( $sample_page ): bool {
		if ( is_user_logged_in() || '' === $url ) {
			throw new RuntimeException( 'Post veto must receive an anonymous context and local URL.' );
		}
		return $allowed && $candidate->ID !== $sample_page->ID;
	};
	add_filter( 'wp_agent_readiness_allow_post', $deny_page, 10, 3 );
	$expect( null === Search::link( $sample_page ) && ! str_contains( Search::markdown( $token ), get_permalink( $sample_page ) ), 'Respect local membership vetoes on both surfaces.' );
	remove_filter( 'wp_agent_readiness_allow_post', $deny_page );

	foreach ( array( 'https://other.invalid/', Site::url( '/?preview=true' ), Site::url( '/%2e%2e/private/' ), Site::url( '/wp-admin/' ) ) as $unsafe ) {
		$replace = static fn(): string => $unsafe;
		add_filter( 'post_link', $replace );
		$expect( null === Search::link( $public ), 'Reject destination ' . $unsafe );
		remove_filter( 'post_link', $replace );
	}

	$no_types = static function ( array $settings ): array {
		$settings['post_types'] = array();
		return $settings;
	};
	add_filter( 'wp_agent_readiness_settings', $no_types );
	$expect( ! str_contains( Search::markdown( $token ), '## [' ), 'Empty selection must not broaden the query.' );
	remove_filter( 'wp_agent_readiness_settings', $no_types );

	$deny_term = static fn( bool $allowed, string $term ): bool => $allowed && $term !== $token;
	add_filter( 'wp_agent_readiness_allow_query', $deny_term, 10, 2 );
	$expect( ! str_contains( Search::markdown( $token ), $token ), 'A denied query yields no links or echoed query.' );
	remove_filter( 'wp_agent_readiness_allow_query', $deny_term );
	$failure = static function (): never {
		throw new RuntimeException( 'Fixture veto error.' );
	};
	add_filter( 'wp_agent_readiness_allow_query', $failure );
	try {
		Search::markdown( $token );
		$expect( false, 'Expected a controlled error.' );
	} catch ( RuntimeException $error ) {
		$expect( 'Fixture veto error.' === $error->getMessage(), 'Do not continue after a broken privacy hook.' );
	} finally {
		remove_filter( 'wp_agent_readiness_allow_query', $failure );
	}
	$expect( get_current_user_id() === $admin_id, 'Restore original user after exceptions.' );

	for ( $i = 0; $i < 12; $i++ ) {
		$create( "$token Entry $i" );
	}
	$expect( 10 === substr_count( Search::markdown( $token ), '## [' ), 'Limit output to ten links.' );
} finally {
	wp_set_current_user( $original );
	foreach ( $ids as $fixture_id ) {
		wp_delete_post( $fixture_id, true );
	}
}

WP_CLI::success( "Public search passed $checks checks." );
