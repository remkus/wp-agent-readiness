<?php
/**
 * WordPress-facing HTTP transport for exact discovery routes.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Serve only recognized paths. WordPress owns every other request.
 *
 * Public metadata contains no credentials. Queries and messages always use
 * private, non-storable responses even for anonymous visitors.
 */
final class Router {

	/** Limit the entire JSON-RPC envelope, including metadata, to eight KiB. */
	public const BODY_LIMIT = 8192;

	/** Optional origin prefix for servers that reserve the .well-known directory. */
	public const PREFIX = '/wp-agent-readiness';

	/**
	 * Dispatch before core REST handling. Never interpret a user-supplied route parameter.
	 *
	 * @return void
	 */
	public static function dispatch(): void {
		$path = Site::request_path();
		if ( null === $path || headers_sent() ) {
			return;
		}
		if ( str_starts_with( $path, self::PREFIX . '/.well-known/' ) && Site::enabled( 'prefix' ) ) {
			$path = substr( $path, strlen( self::PREFIX ) );
		}
		if ( ! str_starts_with( $path, '/.well-known/' )
			&& ! in_array( $path, array( '/auth.md', '/index.md', ArchiveAgent::ENDPOINT ), true ) ) {
			return;
		}
		if ( ! Site::is_public() ) {
			return;
		}
		try {
			if ( ArchiveAgent::ENDPOINT === $path && Site::enabled( 'a2a' ) ) {
				self::message();
			}
			if ( '/.well-known/search' === $path ) {
				self::allow( 'GET, HEAD' );
				// Public, read-only search. Validate the unslashed input before normalization.
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$query = wp_unslash( $_GET['q'] ?? '' );
				if ( ! is_string( $query ) || ! Search::valid( $query ) ) {
					self::send( 400, 'text/plain', __( 'Use q with one line of 1 to 160 characters.', 'wp-agent-readiness' ) );
				}
				self::send( 200, 'text/markdown', Search::markdown( $query ) );
			}
			if ( '/index.md' === $path && Site::enabled( 'markdown' ) ) {
				self::allow( 'GET, HEAD' );
				Homepage::send_markdown();
			}
			$document = ( new Documents() )->get( $path );
			if ( null !== $document ) {
				self::allow( 'GET, HEAD' );
				header( 'Access-Control-Allow-Origin: *' );
				self::send( 200, $document[0], $document[1], true );
			}
		} catch ( \Throwable $error ) {
			self::unavailable();
		}
	}

	/**
	 * Bound and validate the incoming protocol envelope before parsing it.
	 *
	 * @return never
	 */
	private static function message(): never {
		self::allow( 'POST' );
		$type = sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ?? '' ) );
		if ( 'application/json' !== strtolower( trim( explode( ';', $type, 2 )[0] ) ) ) {
			self::send( 415, 'text/plain', __( 'Send application/json.', 'wp-agent-readiness' ) );
		}

		// Read one extra byte so chunked requests cannot bypass the actual size limit.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- php://input is a request stream.
		$raw = file_get_contents( 'php://input', false, null, 0, self::BODY_LIMIT + 1 );
		if ( false === $raw ) {
			self::send( 400, 'text/plain', __( 'Could not read the message.', 'wp-agent-readiness' ) );
		}
		if ( strlen( $raw ) > self::BODY_LIMIT ) {
			self::send( 413, 'text/plain', __( 'Messages may contain up to 8192 bytes.', 'wp-agent-readiness' ) );
		}
		$version = sanitize_text_field( wp_unslash( $_SERVER['HTTP_A2A_VERSION'] ?? '' ) );

		list( $status, $payload ) = ArchiveAgent::handle( $raw, $version );
		$body                     = null === $payload ? '' : wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $body ) {
			self::unavailable();
		}
		self::send( $status, 'application/json', $body );
	}

	/**
	 * Advertise the actual HTTP methods and reject unsupported ones.
	 *
	 * @param string $methods Comma-separated uppercase method names.
	 * @return void
	 */
	private static function allow( string $methods ): void {
		header( 'Allow: ' . $methods );
		if ( ! in_array( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ), explode( ', ', $methods ), true ) ) {
			self::send( 405, 'text/plain', __( 'Method not allowed.', 'wp-agent-readiness' ) );
		}
	}

	/**
	 * Send a temporary generic error without leaking internal exception details.
	 *
	 * @return never
	 */
	public static function unavailable(): never {
		header( 'Retry-After: 60' );
		self::send( 503, 'text/plain', __( 'Public discovery is temporarily unavailable.', 'wp-agent-readiness' ) );
	}

	/**
	 * Send a serialized document and stop WordPress before rendering the theme.
	 *
	 * @param int    $status   HTTP status.
	 * @param string $mime     Known media type.
	 * @param string $body     Pre-encoded bytes. Never passed through HTML filters.
	 * @param bool   $metadata Whether this is a public static discovery document.
	 * @return never
	 */
	public static function send( int $status, string $mime, string $body, bool $metadata = false ): never {
		status_header( $status );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: ' . $mime . '; charset=utf-8' );
		if ( $metadata && ! is_user_logged_in() && ! isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			header( 'Cache-Control: public, max-age=300' );
		} else {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
			header( 'Cache-Control: private, no-store, max-age=0' );
		}
		if ( 'HEAD' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) && 204 !== $status ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Protocol bytes have been encoded for their declared media type.
			echo $body;
		}
		exit;
	}
}
