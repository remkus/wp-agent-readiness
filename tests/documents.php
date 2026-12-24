<?php
/**
 * Discovery and A2A integration tests for a disposable public HTTPS WordPress site.
 *
 * Run with wp eval-file tests/documents.php after activating the plugin.
 * Overrides are request-local and search runs through the actual provider.
 *
 * @package WPAgentReadiness
 */

use WPAgentReadiness\ArchiveAgent;
use WPAgentReadiness\Documents;
use WPAgentReadiness\Site;

( defined( 'WP_CLI' ) && WP_CLI ) || exit;

$expect = static function ( bool $pass, string $reason ): void {
	if ( ! $pass ) {
		throw new RuntimeException( esc_html( $reason ) );
	}
};

$flags   = array_fill_keys( array( 'enabled', 'a2a', 'access', 'poppy', 'skills' ), true );
$policy  = static function ( array $settings ) use ( &$flags ): array {
	return $flags + $settings;
};
$docs    = new Documents();
$read    = static function ( string $route, string $type ) use ( $docs, $expect ): string {
	$doc = $docs->get( $route );
	$expect( null !== $doc && $type === $doc[0] && '' !== $doc[1], 'Bad media type or missing document at ' . $route );
	return $doc[1];
};
$decode  = static function ( string $route, string $type = 'application/json' ) use ( $read ): array {
	return json_decode( $read( $route, $type ), true, 32, JSON_THROW_ON_ERROR );
};
$send    = static function ( array $request, string $version = '1.0' ): array {
	return ArchiveAgent::handle( wp_json_encode( $request, JSON_THROW_ON_ERROR ), $version );
};
$failure = static function ( array $response, int $code ) use ( $expect ): void {
	$expect( 200 === $response[0] && $code === $response[1]['error']['code'] && ! isset( $response[1]['result'] ), 'Expected JSON-RPC error ' . $code );
};

add_filter( 'wp_agent_readiness_settings', $policy );
try {
	$expect( Site::is_public(), 'Use a public HTTPS fixture.' );
	$schema = '/.well-known/agent-search-openapi.json';
	$api    = '/.well-known/api-catalog';
	$ai     = '/.well-known/ai-catalog.json';
	$ard    = '/.well-known/ard.json';
	$card   = '/.well-known/agent-card.json';
	$index  = '/.well-known/agent-skills/index.json';
	$skill  = '/.well-known/agent-skills/search-public-content/SKILL.md';
	$poppy  = '/.well-known/poppy.json';
	$lookup = '/.well-known/search';
	$root   = '' === trim( (string) wp_parse_url( Site::url(), PHP_URL_PATH ), '/' );

	foreach ( array( '/', '/.well-known/unknown', '/.well-known/oauth-authorization-server', '/.well-known/mcp/server-card.json', $api . '/', $card . '?x' ) as $unrelated ) {
		$expect( null === $docs->get( $unrelated ), 'Unexpected route ownership for ' . $unrelated );
	}

	$openapi = $decode( $schema, 'application/vnd.oai.openapi+json' );
	$expect( '3.1.0' === $openapi['openapi'], 'Unexpected OpenAPI version.' );
	$expect( Site::url( $lookup ) === $openapi['servers'][0]['url'] . $lookup, 'OpenAPI server lost the blog URL.' );
	$param = $openapi['paths'][ $lookup ]['get']['parameters'][0];
	$expect( 'q' === $param['name'] && $param['required'] && 160 === $param['schema']['maxLength'], 'Query contract mismatch.' );

	$linkset = $decode( $api, 'application/linkset+json' )['linkset'];
	$expect( array( Site::url( $lookup ), Site::url( '/agents/search' ) ) === array_column( $linkset, 'anchor' ), 'Unexpected API catalog anchors.' );
	$expect( Site::url( $schema ) === $linkset[0]['service-desc'][0]['href'], 'Missing OpenAPI link.' );
	$expect( Site::url( $skill ) === $linkset[0]['service-doc'][0]['href'], 'Missing usage guide.' );
	$catalog = $decode( $ai, 'application/ai-catalog+json' );
	$expect( $catalog === $decode( $ard ), 'Inconsistent AI catalog aliases.' );
	$expect( array( Site::url( $schema ), Site::url( $card ) ) === array_column( $catalog['entries'], 'url' ), 'Catalog advertised an unexpected service.' );
	$expect( 2 === count( array_unique( array_column( $catalog['entries'], 'identifier' ) ) ), 'Catalog identifiers must be unique.' );

	$guide = $read( $skill, 'text/markdown' );
	$entry = $decode( $index )['skills'][0];
	$expect( Site::url( $skill ) === $entry['url'] && str_contains( $guide, Site::url( $lookup ) ), 'Skill links lost their site URL.' );
	$expect( 'sha256:' . hash( 'sha256', $guide ) === $entry['digest'], 'Skill digest must cover the exact response bytes.' );

	if ( $root ) {
		$manifest = json_decode( $read( $poppy, 'application/json' ), false, 32, JSON_THROW_ON_ERROR );
		$expect( Site::enabled( 'poppy' ) && wp_parse_url( Site::url(), PHP_URL_HOST ) === $manifest->organization->domain, 'Website manifest identifies the wrong host.' );
		$expect( is_object( $manifest->web ) && ! isset( $manifest->auth ), 'Website manifest must omit sign-in.' );
		$expect( str_contains( $read( '/auth.md', 'text/markdown' ), Site::url( $card ) ), 'Missing access instructions.' );
	} else {
		$expect( null === $docs->get( $poppy ) && null === $docs->get( '/auth.md' ), 'The subsite must leave root-only metadata alone.' );
	}

	$agent     = $decode( $card );
	$interface = $agent['supportedInterfaces'][0];
	$expect( 'JSONRPC' === $interface['protocolBinding'] && '1.0' === $interface['protocolVersion'], 'Wrong A2A transport.' );
	$expect( Site::url( '/agents/search' ) === $interface['url'] && ! $agent['capabilities']['streaming'], 'Wrong A2A interface.' );
	$request = array(
		'jsonrpc' => '2.0',
		'id'      => '001',
		'method'  => 'SendMessage',
		'params'  => array(
			'message' => array(
				'role'      => 'ROLE_USER',
				'messageId' => 'example-1',
				'contextId' => '0',
				'parts'     => array( array( 'text' => 'public' ), array( 'text' => 'search' ) ),
			),
		),
	);

	[ $http_status, $response ] = $send( $request );
	$reply                      = $response['result']['message'];
	$expect( 200 === $http_status && '001' === $response['id'] && '0' === $reply['contextId'], 'Lost a numeric-looking string ID.' );
	$expect( 'ROLE_AGENT' === $reply['role'] && wp_is_uuid( $reply['messageId'] ), 'Invalid A2A reply.' );
	$expect( 'text/markdown' === $reply['parts'][0]['mediaType'] && str_starts_with( $reply['parts'][0]['text'], '# Search results' ), 'The agent must return public Markdown search results.' );

	$alternate = $request;
	unset( $alternate['params']['message']['contextId'] );
	$alternate['params']['configuration']['acceptedOutputModes'] = array( 'text/plain' );
	$alternate['params']['message']['parts']                     = array( array( 'text' => str_repeat( 'ë', 160 ) ) );
	$reply = $send( $alternate )[1]['result']['message'];
	$expect( wp_is_uuid( $reply['contextId'] ) && 'text/plain' === $reply['parts'][0]['mediaType'], 'Expected a generated context ID and plain text.' );

	$failure( ArchiveAgent::handle( '{', '1.0' ), -32700 );
	$failure( ArchiveAgent::handle( '[]', '1.0' ), -32600 );
	$failure( $send( array( 'id' => array() ) + $request ), -32600 );
	$failure( $send( $request, '' ), -32009 );
	$failure( $send( $request, '0.3' ), -32009 );
	$expect( array( 413, null ) === ArchiveAgent::handle( str_repeat( ' ', 8193 ), '1.0' ), 'Oversized body accepted.' );
	$notification = $request;
	unset( $notification['id'] );
	$expect( array( 204, null ) === $send( $notification ), 'Notifications must not produce response bodies.' );
	foreach ( array(
		'Unknown'                          => -32601,
		'GetTask'                          => -32602,
		'SendStreamingMessage'             => -32004,
		'GetExtendedAgentCard'             => -32007,
		'CreateTaskPushNotificationConfig' => -32003,
	) as $method => $code ) {
		$failure( $send( array( 'method' => $method ) + $request ), $code );
	}
	$task           = $request;
	$task['method'] = 'GetTask';
	$task['params'] = array( 'id' => 'no-such-task' );
	$failure( $send( $task ), -32001 );
	$task['method'] = 'ListTasks';
	$task['params'] = array( 'pageSize' => 12 );
	$page_result    = $send( $task )[1]['result'];
	$expect( 12 === $page_result['pageSize'] && array() === $page_result['tasks'] && '' === $page_result['nextPageToken'], 'Search must not create persistent tasks.' );
	$task['params'] = array( 'pageSize' => 101 );
	$failure( $send( $task ), -32602 );
	foreach ( array( '', "line\nbreak", str_repeat( 'ë', 161 ) ) as $invalid ) {
		$bad                               = $request;
		$bad['params']['message']['parts'] = array( array( 'text' => $invalid ) );
		$failure( $send( $bad ), -32602 );
	}
	foreach ( array( 'data', 'raw', 'url' ) as $key ) {
		$bad = $request;
		$bad['params']['message']['parts'][0][ $key ] = 'unexpected';
		$failure( $send( $bad ), -32005 );
	}
	$bad                      = $request;
	$bad['params']['message'] = 'invalid';
	$failure( $send( $bad ), -32602 );
	$bad                            = $request;
	$bad['params']['configuration'] = array( 'acceptedOutputModes' => array( 'application/json' ) );
	$failure( $send( $bad ), -32005 );
	$bad['params']['configuration'] = array( 'taskPushNotificationConfig' => array() );
	$failure( $send( $bad ), -32003 );

	$flags['a2a']    = false;
	$flags['skills'] = false;
	$expect( null === $docs->get( $card ) && null === $docs->get( $index ) && null === $docs->get( $skill ), 'Disabled routes must disappear.' );
	$linkset = $decode( $api, 'application/linkset+json' )['linkset'];
	$expect( 1 === count( $linkset ) && ! isset( $linkset[0]['service-doc'] ), 'Disabled services leaked into the API catalog.' );
	$expect( 1 === count( $decode( $ai, 'application/ai-catalog+json' )['entries'] ), 'Disabled service leaked into the AI catalog.' );
	if ( $root ) {
		$expect( ! str_contains( $read( '/auth.md', 'text/markdown' ), $card ), 'Disabled agent card linked in the guide.' );
	}
	$flags['access'] = false;
	$flags['poppy']  = false;
	$expect( null === $docs->get( $poppy ) && null === $docs->get( '/auth.md' ), 'Disabled optional manifests must disappear.' );
} finally {
	remove_filter( 'wp_agent_readiness_settings', $policy );
}

WP_CLI::success( 'Public discovery documents, feature switches, skill integrity and A2A protocol checks passed.' );
