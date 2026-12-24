<?php
/**
 * A2A 1.0 JSON-RPC binding for one anonymous search operation.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Answers each message immediately with the same results as public GET search.
 *
 * No tasks, sessions or subscriptions are created. A supplied context ID is
 * returned solely for client-side correlation. Parts containing files, URLs
 * or arbitrary structured data are rejected before calling the search service.
 *
 * @link https://a2a-protocol.org/latest/specification/
 */
final class ArchiveAgent {

	/** Relative path of the publicly discoverable agent card. */
	public const CARD_PATH = '/.well-known/agent-card.json';

	/** Relative path of the JSON-RPC transport. */
	public const ENDPOINT = '/agents/search';

	/** A2A protocol version used by both transport and card. */
	private const PROTOCOL = '1.0';

	/** Maximum length of a user-supplied correlation ID, in bytes. */
	private const ID_LIMIT = 256;

	/**
	 * Name shared by the card and the AI Catalog.
	 *
	 * @return string Localized site-specific name.
	 */
	public static function name(): string {
		/* translators: %s: Site name. */
		return sprintf( __( '%s public search', 'wp-agent-readiness' ), Site::name() );
	}

	/**
	 * Describe the one synchronous skill implemented by this endpoint.
	 *
	 * @return array<string, mixed> Public agent card.
	 */
	public static function card(): array {
		$interface = array(
			'url'             => Site::url( self::ENDPOINT ),
			'protocolBinding' => 'JSONRPC',
			'protocolVersion' => self::PROTOCOL,
		);

		$skill = array(
			'id'          => 'search-public-content',
			'name'        => __( 'Search public content', 'wp-agent-readiness' ),
			'description' => __( 'Send a single line of up to 160 characters to find published titles and source links.', 'wp-agent-readiness' ),
			'tags'        => array( 'search', 'public-content' ),
		);

		return array(
			'name'                => self::name(),
			'version'             => WP_AGENT_READINESS_VERSION,
			'description'         => __( 'Find public pages by keyword. Each message starts a new search.', 'wp-agent-readiness' ),
			'supportedInterfaces' => array( $interface ),
			'capabilities'        => array(
				'streaming'         => false,
				'pushNotifications' => false,
				'extendedAgentCard' => false,
			),
			'defaultInputModes'   => array( 'text/plain' ),
			'defaultOutputModes'  => array( 'text/markdown', 'text/plain' ),
			'skills'              => array( $skill ),
		);
	}

	/**
	 * Validate one request and return the HTTP status and JSON-RPC envelope.
	 *
	 * The router checks the HTTP method, content type and body size before
	 * dispatch. A JSON-RPC notification has no ID and gets an empty response.
	 *
	 * @param string $json    Raw JSON request body, up to 8192 bytes.
	 * @param string $version Client-supplied A2A-Version service parameter.
	 * @return array{0: int, 1: array<string, mixed>|null} HTTP response tuple.
	 */
	public static function handle( string $json, string $version ): array {
		if ( strlen( $json ) > 8192 ) {
			return array( 413, null );
		}

		try {
			$request = json_decode( $json, false, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			return self::error( null, -32700, __( 'Invalid JSON.', 'wp-agent-readiness' ) );
		}

		$id = $request->id ?? null;
		if ( ! is_object( $request ) || '2.0' !== ( $request->jsonrpc ?? null )
			|| ! is_string( $request->method ?? null ) || '' === $request->method
			|| ( null !== $id && ! is_int( $id ) && ! is_string( $id ) )
			|| ( is_string( $id ) && strlen( $id ) > self::ID_LIMIT ) ) {
			return self::error( null, -32600, __( 'Invalid JSON-RPC request.', 'wp-agent-readiness' ) );
		}
		if ( ! property_exists( $request, 'id' ) ) {
			return array( 204, null );
		}
		if ( self::PROTOCOL !== $version ) {
			return self::error( $id, -32009, __( 'Use A2A-Version: 1.0.', 'wp-agent-readiness' ) );
		}
		if ( isset( $request->params ) && ! is_object( $request->params ) ) {
			return self::error( $id, -32602, __( 'Supply parameters as an object.', 'wp-agent-readiness' ) );
		}

		switch ( $request->method ) {
			case 'SendMessage':
				return self::message( $id, $request->params ?? new \stdClass() );
			case 'ListTasks':
				// Stateless searches never issue tasks or pagination tokens.
				$page_size = $request->params->{'pageSize'} ?? 50;
				$history   = $request->params->{'historyLength'} ?? 0;
				if ( ! is_int( $page_size ) || $page_size < 1 || $page_size > 100
					|| ! is_int( $history ) || $history < 0 || '' !== ( $request->params->{'pageToken'} ?? '' ) ) {
					return self::error( $id, -32602, __( 'Invalid task pagination parameters.', 'wp-agent-readiness' ) );
				}
				return self::success(
					$id,
					array(
						'tasks'         => array(),
						'totalSize'     => 0,
						'pageSize'      => $page_size,
						'nextPageToken' => '',
					)
				);
			case 'GetTask':
			case 'CancelTask':
				if ( ! self::valid_id( $request->params->id ?? null ) ) {
					return self::error( $id, -32602, __( 'Supply a task ID.', 'wp-agent-readiness' ) );
				}
				return self::error( $id, -32001, __( 'Task not found.', 'wp-agent-readiness' ) );
			case 'GetExtendedAgentCard':
				return self::error( $id, -32007, __( 'No extended agent card is configured.', 'wp-agent-readiness' ) );
			case 'SendStreamingMessage':
			case 'SubscribeToTask':
				return self::error( $id, -32004, __( 'This endpoint supports synchronous search only.', 'wp-agent-readiness' ) );
			case 'CreateTaskPushNotificationConfig':
			case 'GetTaskPushNotificationConfig':
			case 'ListTaskPushNotificationConfigs':
			case 'DeleteTaskPushNotificationConfig':
				return self::error( $id, -32003, __( 'Push notifications are unavailable.', 'wp-agent-readiness' ) );
			default:
				return self::error( $id, -32601, __( 'Method not found.', 'wp-agent-readiness' ) );
		}
	}

	/**
	 * Check an opaque identifier before echoing it to the caller.
	 *
	 * @param mixed $value Message ID or context ID.
	 * @return bool Whether the value is a nonempty string without control bytes.
	 */
	private static function valid_id( mixed $value ): bool {
		return is_string( $value ) && '' !== trim( $value ) && strlen( $value ) <= self::ID_LIMIT
			&& ! preg_match( '/[\x00-\x1f\x7f]/', $value );
	}

	/**
	 * Validate a text-only SendMessage operation and run the public query.
	 *
	 * @param int|string|null $id     JSON-RPC request ID.
	 * @param object          $params Decoded parameters.
	 * @return array{0: int, 1: array<string, mixed>} Success or error envelope.
	 */
	private static function message( int|string|null $id, object $params ): array {
		$message = $params->message ?? null;
		$config  = $params->configuration ?? new \stdClass();
		if ( ! is_object( $message ) || ! is_object( $config ) ) {
			return self::error( $id, -32602, __( 'Supply a message object and an optional configuration object.', 'wp-agent-readiness' ) );
		}

		// Retain the A2A wire field names, including their original casing.
		$message = get_object_vars( $message );
		$config  = get_object_vars( $config );
		$context = $message['contextId'] ?? null;
		if ( 'ROLE_USER' !== ( $message['role'] ?? null )
			|| ! self::valid_id( $message['messageId'] ?? null )
			|| ( null !== $context && ! self::valid_id( $context ) )
			|| ! is_array( $message['parts'] ?? null ) || ! $message['parts'] ) {
			return self::error( $id, -32602, __( 'Provide a user message with a message ID and plain text parts.', 'wp-agent-readiness' ) );
		}

		if ( isset( $message['taskId'] ) && '' !== $message['taskId'] ) {
			return self::error( $id, -32001, __( 'Task not found.', 'wp-agent-readiness' ) );
		}
		if ( isset( $config['taskPushNotificationConfig'] ) ) {
			return self::error( $id, -32003, __( 'Push notifications are unavailable.', 'wp-agent-readiness' ) );
		}

		$modes = $config['acceptedOutputModes'] ?? array();
		if ( ! is_array( $modes ) || array_filter( $modes, 'is_string' ) !== $modes ) {
			return self::error( $id, -32602, __( 'Supply acceptedOutputModes as a list of media types.', 'wp-agent-readiness' ) );
		}
		$type = 'text/markdown';
		if ( $modes && ! array_intersect( array( 'text/markdown', 'text/*', '*/*' ), $modes ) ) {
			if ( ! in_array( 'text/plain', $modes, true ) ) {
				return self::error( $id, -32005, __( 'Choose text/markdown or text/plain.', 'wp-agent-readiness' ) );
			}
			$type = 'text/plain';
		}

		$words = array();
		foreach ( $message['parts'] as $part ) {
			if ( ! is_object( $part ) || ! is_string( $part->text ?? null )
				|| 'text/plain' !== ( $part->{'mediaType'} ?? 'text/plain' )
				|| property_exists( $part, 'raw' ) || property_exists( $part, 'url' ) || property_exists( $part, 'data' ) ) {
				return self::error( $id, -32005, __( 'Only plain text search terms are supported.', 'wp-agent-readiness' ) );
			}
			$words[] = $part->text;
		}

		$query = implode( ' ', $words );
		if ( ! Search::valid( $query ) ) {
			return self::error( $id, -32602, __( 'Send one line of 1 to 160 characters.', 'wp-agent-readiness' ) );
		}

		try {
			$text = Search::markdown( trim( $query ) );
		} catch ( \Throwable $exception ) {
			return self::error( $id, -32603, __( 'Search is temporarily unavailable.', 'wp-agent-readiness' ) );
		}

		return self::success(
			$id,
			array(
				'message' => array(
					'role'      => 'ROLE_AGENT',
					'messageId' => wp_generate_uuid4(),
					'contextId' => $context ?? wp_generate_uuid4(),
					'parts'     => array(
						array(
							'text'      => $text,
							'mediaType' => $type,
						),
					),
				),
			)
		);
	}

	/**
	 * Wrap a result without converting numeric-looking string IDs to integers.
	 *
	 * @param int|string|null      $id     Client-provided request ID.
	 * @param array<string, mixed> $result A2A operation result.
	 * @return array{0: int, 1: array<string, mixed>} HTTP status and response.
	 */
	private static function success( int|string|null $id, array $result ): array {
		return array(
			200,
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
		);
	}

	/**
	 * Return a protocol error without leaking internal exception details.
	 *
	 * @param int|string|null $id      Original request ID, or null if unavailable.
	 * @param int             $code    JSON-RPC or A2A error number.
	 * @param string          $message Short error message.
	 * @return array{0: int, 1: array<string, mixed>} HTTP status and response.
	 */
	private static function error( int|string|null $id, int $code, string $message ): array {
		return array(
			200,
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => array(
					'code'    => $code,
					'message' => $message,
				),
			),
		);
	}
}
