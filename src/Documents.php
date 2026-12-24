<?php
/**
 * Site-relative public search metadata and usage guides.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Builds discovery documents from the current site's public capabilities.
 *
 * The catalogs use an explicit allowlist. Enumerating WordPress REST routes
 * would also advertise administration endpoints and other plugins' services.
 * Resolve the site at request time so switching blogs changes all URLs.
 */
final class Documents {

	/** Relative path of the Markdown search endpoint. */
	private const SEARCH = '/.well-known/search';

	/** Relative path of the OpenAPI description. */
	private const SCHEMA = '/.well-known/agent-search-openapi.json';

	/** Discovery key shared by the skills index and its Markdown artifact. */
	private const SKILL = 'search-public-content';

	/** The artifact URL includes the skill's own directory name. */
	private const GUIDE = '/.well-known/agent-skills/' . self::SKILL . '/SKILL.md';

	/** OpenAPI media type used in both catalogs and on the document itself. */
	private const OPENAPI = 'application/vnd.oai.openapi+json';

	/**
	 * Render an exact route, without a query string or a blog path prefix.
	 *
	 * @param string $path Site-relative path, starting with a slash.
	 * @return array{0: string, 1: string}|null Media type and exact response bytes,
	 *                                         or null for a path we do not serve.
	 * @throws \RuntimeException If the response cannot be encoded.
	 */
	public function get( string $path ): ?array {
		switch ( $path ) {
			case self::SCHEMA:
				return array( self::OPENAPI, $this->json( $this->openapi() ) );
			case '/.well-known/api-catalog':
				return array( 'application/linkset+json', $this->json( $this->api_catalog() ) );
			case '/.well-known/ai-catalog.json':
			case '/.well-known/ard.json':
				$type = '/.well-known/ard.json' === $path ? 'application/json' : 'application/ai-catalog+json';
				return array( $type, $this->json( $this->ai_catalog() ) );
			case ArchiveAgent::CARD_PATH:
				if ( Site::enabled( 'a2a' ) ) {
					return array( 'application/json', $this->json( ArchiveAgent::card() ) );
				}
				break;
			case self::GUIDE:
				if ( Site::enabled( 'skills' ) ) {
					return array( 'text/markdown', $this->guide() );
				}
				break;
			case '/.well-known/agent-skills/index.json':
				if ( Site::enabled( 'skills' ) ) {
					return array( 'application/json', $this->json( $this->skills_index() ) );
				}
				break;
			case '/auth.md':
				if ( Site::enabled( 'access' ) ) {
					return array( 'text/markdown', $this->access() );
				}
				break;
			case '/.well-known/poppy.json':
				if ( Site::enabled( 'poppy' ) ) {
					return array( 'application/json', $this->json( $this->poppy() ) );
				}
				break;
		}

		return null;
	}

	/**
	 * Encode the document and fail closed if a malformed translation breaks it.
	 *
	 * @param array<string, mixed> $data JSON object to serialize.
	 * @return string UTF-8 JSON with a trailing line feed.
	 * @throws \RuntimeException If encoding fails.
	 */
	private function json( array $data ): string {
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			throw new \RuntimeException( 'Cannot encode the discovery document.' );
		}

		return $json . "\n";
	}

	/**
	 * Describe the same anonymous GET operation the router implements.
	 *
	 * @return array<string, mixed> OpenAPI 3.1 document.
	 */
	private function openapi(): array {
		$query = array(
			'name'     => 'q',
			'in'       => 'query',
			'required' => true,
			'schema'   => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 160,
			),
		);

		$operation = array(
			'operationId' => 'searchPublicContent',
			'summary'     => __( 'Search public titles and return links in Markdown.', 'wp-agent-readiness' ),
			'parameters'  => array( $query ),
			'responses'   => array(
				'200' => array(
					'description' => __( 'Public results or a message indicating no matches.', 'wp-agent-readiness' ),
					'content'     => array(
						'text/markdown' => array( 'schema' => array( 'type' => 'string' ) ),
					),
				),
				'400' => array( 'description' => __( 'The query is missing or invalid.', 'wp-agent-readiness' ) ),
				'503' => array( 'description' => __( 'Search is temporarily unavailable.', 'wp-agent-readiness' ) ),
			),
		);

		return array(
			'openapi' => '3.1.0',
			'info'    => array(
				'title'   => $this->search_name(),
				'version' => '1.0.0',
			),
			'servers' => array( array( 'url' => untrailingslashit( Site::url() ) ) ),
			'paths'   => array( self::SEARCH => array( 'get' => $operation ) ),
		);
	}

	/**
	 * Assemble a linkset with one anchor for each enabled service.
	 *
	 * @link https://www.rfc-editor.org/rfc/rfc9727
	 * @return array<string, mixed> API catalog in JSON linkset format.
	 */
	private function api_catalog(): array {
		$search = array(
			'anchor'       => Site::url( self::SEARCH ),
			'service-desc' => array(
				array(
					'href' => Site::url( self::SCHEMA ),
					'type' => self::OPENAPI,
				),
			),
		);

		if ( Site::enabled( 'skills' ) ) {
			$search['service-doc'] = array(
				array(
					'href' => Site::url( self::GUIDE ),
					'type' => 'text/markdown',
				),
			);
		}

		$entries = array( $search );
		if ( Site::enabled( 'a2a' ) ) {
			$entries[] = array(
				'anchor'       => Site::url( ArchiveAgent::ENDPOINT ),
				'service-desc' => array(
					array(
						'href' => Site::url( ArchiveAgent::CARD_PATH ),
						'type' => 'application/json',
					),
				),
			);
		}

		return array( 'linkset' => $entries );
	}

	/**
	 * Return the canonical hostname without a port, request headers or path.
	 *
	 * @return string Site host for catalog identifiers and organization metadata.
	 */
	private function host(): string {
		return strtolower( (string) wp_parse_url( Site::url(), PHP_URL_HOST ) );
	}

	/**
	 * Build one AI Catalog for the current site and its legacy ARD route.
	 *
	 * Use the blog path in the resource name to keep identifiers distinct
	 * for installations sharing an origin.
	 *
	 * @link https://github.com/Agent-Card/ai-catalog
	 * @return array<string, mixed> Machine-readable resource directory.
	 */
	private function ai_catalog(): array {
		$path   = trim( (string) wp_parse_url( Site::url(), PHP_URL_PATH ), '/' );
		$prefix = 'urn:air:' . $this->host() . ':';
		if ( '' !== $path ) {
			$prefix .= strtolower( rawurlencode( $path ) ) . '/';
		}

		$entries = array(
			array(
				'identifier'            => $prefix . 'search:api',
				'displayName'           => $this->search_name(),
				'type'                  => self::OPENAPI,
				'url'                   => Site::url( self::SCHEMA ),
				'representativeQueries' => array(
					__( 'Which public pages match my keywords?', 'wp-agent-readiness' ),
					__( 'Where can I find the original publication?', 'wp-agent-readiness' ),
				),
			),
		);

		if ( Site::enabled( 'a2a' ) ) {
			$entries[] = array(
				'identifier'            => $prefix . 'search:a2a',
				'displayName'           => ArchiveAgent::name(),
				'type'                  => 'application/a2a-agent-card+json',
				'url'                   => Site::url( ArchiveAgent::CARD_PATH ),
				'representativeQueries' => array(
					__( 'Find public titles matching a search term.', 'wp-agent-readiness' ),
					__( 'Return source links for this topic.', 'wp-agent-readiness' ),
				),
			);
		}

		return array(
			'specVersion' => '0.9',
			'host'        => array(
				'identifier'  => $this->host(),
				'displayName' => Site::name(),
			),
			'entries'     => $entries,
		);
	}

	/**
	 * Advertise website browsing only. This manifest makes no sign-in claims.
	 *
	 * @link https://personalagentprotocol.org/docs/1.0/spec#discovery
	 * @return array<string, mixed> Personal Agent Protocol website manifest.
	 */
	private function poppy(): array {
		return array(
			'protocol_version' => '1.0',
			'organization'     => array(
				'name'   => Site::name(),
				'domain' => $this->host(),
			),
			'web'              => new \stdClass(),
		);
	}

	/**
	 * Label for the public search operation.
	 *
	 * @return string Localized site-specific label.
	 */
	private function search_name(): string {
		/* translators: %s: Site name. */
		return sprintf( __( 'Search %s', 'wp-agent-readiness' ), Site::name() );
	}

	/**
	 * Use a single description for the artifact and its index entry.
	 *
	 * @return string Translated skill description.
	 */
	private function skill_description(): string {
		return __( 'Find published pages by keyword and cite the original source URLs.', 'wp-agent-readiness' );
	}

	/**
	 * Hash the exact Markdown returned by the skill route, including the final LF.
	 *
	 * @link https://github.com/cloudflare/agent-skills-discovery-rfc
	 * @return array<string, mixed> Agent Skills discovery index.
	 */
	private function skills_index(): array {
		return array(
			'$schema' => 'https://schemas.agentskills.io/discovery/0.2.0/schema.json',
			'skills'  => array(
				array(
					'name'        => self::SKILL,
					'type'        => 'skill-md',
					'description' => $this->skill_description(),
					'url'         => Site::url( self::GUIDE ),
					'digest'      => 'sha256:' . hash( 'sha256', $this->guide() ),
				),
			),
		);
	}

	/**
	 * Produce a self-contained Markdown guide with YAML-safe front matter.
	 *
	 * @return string UTF-8 Markdown artifact with deterministic newlines.
	 */
	private function guide(): string {
		$lines = array(
			'---',
			'name: ' . self::SKILL,
			'description: ' . wp_json_encode( $this->skill_description(), JSON_UNESCAPED_UNICODE ),
			'---',
			'',
			'# ' . __( 'Search public content', 'wp-agent-readiness' ),
			'',
			/* translators: %s: Public search endpoint in Markdown code spans. */
			sprintf( __( 'Send a GET request to %s with a single URL-encoded query parameter named `q`.', 'wp-agent-readiness' ), '`' . Site::url( self::SEARCH ) . '`' ),
			__( 'Use one line of 1 to 160 characters. Start with a title or a few distinctive words.', 'wp-agent-readiness' ),
			'',
			__( 'Results contain titles and links in Markdown. Open the source page before citing it and keep its original URL.', 'wp-agent-readiness' ),
			__( 'If there are no matches, try fewer words or a different spelling. Avoid sending personal or confidential details in a URL.', 'wp-agent-readiness' ),
			'',
		);

		return implode( "\n", $lines );
	}

	/**
	 * Document the public route without inventing account provisioning.
	 *
	 * @return string Anonymous access instructions for enabled interfaces.
	 */
	private function access(): string {
		$lines = array(
			'# auth.md',
			'',
			'## ' . __( 'Anonymous public search', 'wp-agent-readiness' ),
			'',
			__( 'These search interfaces are read-only. Requests require no account, cookies, access token or API key. Omit credentials.', 'wp-agent-readiness' ),
			'',
			/* translators: %s: Absolute URL of the OpenAPI document. */
			sprintf( __( 'See the [search API description](<%s>) for the GET endpoint and query format.', 'wp-agent-readiness' ), Site::url( self::SCHEMA ) ),
		);

		if ( Site::enabled( 'a2a' ) ) {
			$lines[] = '';
			/* translators: %s: Absolute URL of the public agent card. */
			$lines[] = sprintf( __( 'For a single search message, use the JSON-RPC endpoint in the [agent card](<%s>).', 'wp-agent-readiness' ), Site::url( ArchiveAgent::CARD_PATH ) );
		}

		return implode( "\n", $lines ) . "\n";
	}
}
