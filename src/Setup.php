<?php
/**
 * Site-specific handoff from WordPress to a DNS, CDN or hosting administrator.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Render read-only configuration examples without calling a remote service.
 *
 * Use only a validated home address and fixed paths in shell and rule syntax.
 * The current HTTP host, user-submitted descriptions and query strings never
 * enter a copyable field. Domain-wide snippets require a root site.
 */
final class Setup {

	/**
	 * Load the clipboard helper only on this plugin's settings screen.
	 *
	 * @param string $hook Current admin screen suffix.
	 * @return void
	 */
	public static function enqueue( string $hook ): void {
		if ( 'settings_page_wp-agent-readiness' !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_style( 'wpar-setup', plugins_url( 'assets/setup.css', WP_AGENT_READINESS_FILE ), array(), WP_AGENT_READINESS_VERSION );
		wp_enqueue_script( 'wpar-setup', plugins_url( 'assets/setup.js', WP_AGENT_READINESS_FILE ), array(), WP_AGENT_READINESS_VERSION, true );
	}

	/**
	 * Render an accessible, selectable value with a progressive clipboard enhancement.
	 *
	 * @param string $label Label explaining the destination field.
	 * @param string $value Literal code or configuration value.
	 * @return void
	 */
	private static function snippet( string $label, string $value ): void {
		$id   = wp_unique_id( 'wpar-copy-' );
		$rows = min( 10, max( 2, substr_count( $value, "\n" ) + 1, (int) ceil( strlen( $value ) / 75 ) ) );
		?>
		<div class="wpar-snippet">
			<label for="<?php echo esc_attr( $id ); ?>"><strong><?php echo esc_html( $label ); ?></strong></label>
			<span class="wpar-feedback" role="status" aria-live="polite"></span>
			<button type="button" class="button button-small" aria-controls="<?php echo esc_attr( $id ); ?>" hidden>
				<?php esc_html_e( 'Copy', 'wp-agent-readiness' ); ?>
				<span class="screen-reader-text"><?php echo esc_html( $label ); ?></span>
			</button>
			<textarea class="large-text code" id="<?php echo esc_attr( $id ); ?>" rows="<?php echo esc_attr( (string) $rows ); ?>" readonly spellcheck="false" dir="ltr"><?php echo esc_textarea( $value ); ?></textarea>
		</div>
		<?php
	}

	/**
	 * Explain who owns the policy and avoid replacing a site's existing directives.
	 *
	 * @param string $url Safe HTTPS root without a trailing slash.
	 * @return void
	 */
	private static function robots( string $url ): void {
		$sitemap = '/wp-sitemap.xml';
		if ( defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) ) {
			$sitemap = '/sitemap_index.xml';
		}
		?>
		<details open>
			<summary><?php esc_html_e( '1. Check robots.txt and the sitemap', 'wp-agent-readiness' ); ?></summary>
			<p><a href="<?php echo esc_url( $url . '/robots.txt' ); ?>"><?php esc_html_e( 'Open the public robots.txt', 'wp-agent-readiness' ); ?></a>
			&middot; <a href="<?php echo esc_url( $url . $sitemap ); ?>"><?php esc_html_e( 'Test the suggested sitemap', 'wp-agent-readiness' ); ?></a></p>
			<p><?php esc_html_e( 'Check the response visitors get. A physical file, an SEO plugin or Cloudflare managed robots.txt may control it. Preserve existing crawl restrictions and review any rules blocking the public search, catalog or Markdown paths.', 'wp-agent-readiness' ); ?></p>
			<p><?php esc_html_e( 'If you approve search and AI input but decline training, use Content Signals above for a WordPress-generated file. For a physical or managed file, put the following line under the existing User-agent: * group. Use one policy source. Resolve conflicting Content-Signal or Content-Usage lines first.', 'wp-agent-readiness' ); ?></p>
			<?php self::snippet( __( 'Optional policy line', 'wp-agent-readiness' ), Plugin::SIGNAL ); ?>
			<p><?php esc_html_e( 'Use the actual XML sitemap URL. Add a sitemap line only if missing. The suggestion below is based on the installed software and must return public sitemap XML before use.', 'wp-agent-readiness' ); ?></p>
			<?php self::snippet( __( 'Suggested sitemap line', 'wp-agent-readiness' ), 'Sitemap: ' . $url . $sitemap ); ?>
		</details>
		<?php
	}

	/**
	 * List only routes served by the configured public features.
	 *
	 * @return list<string> Exact paths to forward through an internal prefix.
	 */
	private static function paths(): array {
		$paths = array(
			'/.well-known/api-catalog',
			'/.well-known/ai-catalog.json',
			'/.well-known/ard.json',
			'/.well-known/agent-search-openapi.json',
			'/.well-known/search',
		);
		if ( Site::enabled( 'a2a' ) ) {
			$paths[] = ArchiveAgent::CARD_PATH;
		}
		if ( Site::enabled( 'skills' ) ) {
			$paths[] = '/.well-known/agent-skills/index.json';
			$paths[] = '/.well-known/agent-skills/search-public-content/SKILL.md';
		}
		if ( Site::enabled( 'poppy' ) ) {
			$paths[] = '/.well-known/poppy.json';
		}
		return $paths;
	}

	/**
	 * Show narrowly scoped Transform Rules and a cache exclusion for dynamic requests.
	 *
	 * @param string $host Validated DNS hostname.
	 * @return void
	 */
	private static function cloudflare( string $host ): void {
		$origin   = 'http.host eq "' . $host . '"';
		$read     = $origin . ' and http.request.method in {"GET" "HEAD"}';
		$home     = $read . ' and http.request.uri.path eq "/"';
		$paths    = implode( "\"\n  \"", self::paths() );
		$dynamic  = array( '/.well-known/search' );
		$headers  = '<https://' . $host . '/.well-known/api-catalog>; rel="api-catalog"; type="application/linkset+json"';
		$headers .= ', <https://' . $host . '/.well-known/ai-catalog.json>; rel="ai-catalog"; type="application/ai-catalog+json"';
		$markdown = Site::enabled( 'markdown' );
		if ( Site::enabled( 'prefix' ) ) {
			$dynamic[] = Router::PREFIX . '/.well-known/search';
		}
		if ( Site::enabled( 'a2a' ) ) {
			$dynamic[] = ArchiveAgent::ENDPOINT;
		}
		if ( $markdown ) {
			$dynamic[] = '/index.md';
			$headers  .= ', <https://' . $host . '/index.md>; rel="alternate"; type="text/markdown"';
		}
		$cache = 'http.request.uri.path in {"' . implode( '" "', $dynamic ) . '"}';
		if ( $markdown ) {
			$cache .= ' or (http.request.uri.path eq "/" and lower(http.request.headers["accept"][0]) contains "text/markdown")';
		}
		?>
		<details>
			<summary><?php esc_html_e( '2. Check Cloudflare routing, caching and headers', 'wp-agent-readiness' ); ?></summary>
			<p><?php esc_html_e( 'Use these examples only on a proxied hostname. Test first and add only the rules needed. Save WordPress settings before copying. Keep existing security controls and leave unrelated paths, including ACME challenges, alone.', 'wp-agent-readiness' ); ?></p>
			<h3><?php esc_html_e( 'If the host intercepts .well-known requests', 'wp-agent-readiness' ); ?></h3>
			<p><?php esc_html_e( 'Enable Hosting compatibility above and save. Test the prefixed API catalog first. In Cloudflare Rules, create a URL Rewrite Rule with a dynamic path and preserve the original query string. Keep the public URLs unchanged.', 'wp-agent-readiness' ); ?></p>
			<?php
			if ( Site::enabled( 'prefix' ) ) {
				printf( '<p><a href="%s">%s</a></p>', esc_url( Site::url( Router::PREFIX . '/.well-known/api-catalog' ) ), esc_html__( 'Test the prefixed API catalog', 'wp-agent-readiness' ) );
			} else {
				echo '<p><strong>' . esc_html__( 'Hosting compatibility is off. Leave this rewrite disabled until the prefixed path works.', 'wp-agent-readiness' ) . '</strong></p>';
			}
			self::snippet( __( 'Discovery rewrite · matching expression', 'wp-agent-readiness' ), "($read and http.request.uri.path in {\n  \"$paths\"\n})" );
			self::snippet( __( 'Discovery rewrite · dynamic path', 'wp-agent-readiness' ), 'concat("' . Router::PREFIX . '", http.request.uri.path)' );
			if ( $markdown ) :
				?>
				<h3><?php esc_html_e( 'If a warm cache serves HTML for a Markdown request', 'wp-agent-readiness' ); ?></h3>
				<p><?php esc_html_e( 'Use a separate URL Rewrite Rule for explicit Markdown requests. Choose a static path and preserve the query string. This rule leaves mixed quality preferences to WordPress.', 'wp-agent-readiness' ); ?></p>
				<?php
				$accept = 'lower(http.request.headers["accept"][0])';
				self::snippet( __( 'Markdown rewrite · matching expression', 'wp-agent-readiness' ), "($home and http.request.uri.query in {\"\" \"agent_format=markdown\"} and ($accept eq \"text/markdown\" or starts_with($accept, \"text/markdown,\")))" );
				self::snippet( __( 'Markdown rewrite · static path', 'wp-agent-readiness' ), '/index.md' );
			endif;
			?>
			<h3><?php esc_html_e( 'If a cache rule overrides origin cache headers', 'wp-agent-readiness' ); ?></h3>
			<p><?php esc_html_e( 'Create a Cache Rule with Bypass cache for these requests. Make sure a broader rule cannot override it. Check the hosting page cache separately.', 'wp-agent-readiness' ); ?></p>
			<?php self::snippet( __( 'Bypass cache · matching expression', 'wp-agent-readiness' ), "($origin and ($cache))" ); ?>
			<h3><?php esc_html_e( 'If the homepage loses its discovery headers', 'wp-agent-readiness' ); ?></h3>
			<p><?php esc_html_e( 'WordPress sends these headers already. Only add missing values through a Response Header Transform Rule. Use Add static to preserve unrelated links and Vary values. Avoid duplicates.', 'wp-agent-readiness' ); ?></p>
			<?php
			self::snippet( __( 'Response headers · matching expression', 'wp-agent-readiness' ), "($home and http.response.code eq 200)" );
			self::snippet( __( 'Link header value', 'wp-agent-readiness' ), $headers );
			if ( $markdown ) {
				self::snippet( __( 'Vary header value', 'wp-agent-readiness' ), 'Accept' );
			}
			?>
		</details>
		<?php
	}

	/**
	 * Provide zone-file syntax and separate Cloudflare form values for DNS-AID.
	 *
	 * @param string $host Validated canonical hostname without a trailing dot.
	 * @return void
	 */
	private static function dns( string $host ): void {
		$name   = '_index._agents.' . $host;
		$params = 'mandatory="alpn,port" alpn="h2" port="443"';
		$txt    = '"txtvers=1" "path=/.well-known/ai-catalog.json"';
		?>
		<details>
			<summary><?php esc_html_e( '3. Publish DNS-AID at the authoritative DNS provider', 'wp-agent-readiness' ); ?></summary>
			<p><?php esc_html_e( 'Optional. Verify the AI catalog and HTTPS with HTTP/2 on port 443 first. Check for an existing index before making changes. In Cloudflare DNS → Records, use DNS-only records with a 300-second TTL where supported.', 'wp-agent-readiness' ); ?></p>
			<p><?php esc_html_e( 'Use the same owner name for both records. If the editor appends the zone, enter only the relative name. For an apex site that is _index._agents. Keep any subdomain labels for a site such as www.', 'wp-agent-readiness' ); ?></p>
			<p><?php esc_html_e( 'Check DNSSEC separately. For a signed zone, compare the DS record at the registrar with the current DNS provider’s values. Never reuse a DS record from another zone.', 'wp-agent-readiness' ); ?></p>
			<?php
			self::snippet( __( 'Full record name for SVCB and TXT', 'wp-agent-readiness' ), $name );
			self::snippet( __( 'SVCB · priority', 'wp-agent-readiness' ), '1' );
			self::snippet( __( 'SVCB · target', 'wp-agent-readiness' ), $host . '.' );
			self::snippet( __( 'SVCB · parameters', 'wp-agent-readiness' ), $params );
			self::snippet( __( 'TXT · content as two strings in one record', 'wp-agent-readiness' ), $txt );
			self::snippet( __( 'Alternative zone-file format for both records', 'wp-agent-readiness' ), "$name. 300 IN SVCB 1 $host. $params\n$name. 300 IN TXT $txt" );
			?>
		</details>
		<?php
	}

	/**
	 * Show manual checks for both cache orderings without running network probes.
	 *
	 * @param string $host Validated canonical DNS hostname.
	 * @return void
	 */
	private static function verify( string $host ): void {
		$base   = 'https://' . $host;
		$shell  = "curl -fsS '$base/robots.txt'\ncurl -fsS '$base/.well-known/ai-catalog.json'\n";
		$shell .= "curl -fsS --get --data-urlencode 'q=test' '$base/.well-known/search'\n";
		$shell .= "curl -fsS -D - -o /dev/null -H 'Accept: text/html' '$base/'\n";
		if ( Site::enabled( 'markdown' ) ) {
			$shell .= "curl -fsS -D - -o /dev/null -H 'Accept: text/markdown' '$base/'\n";
			$shell .= "curl -fsS -D - -o /dev/null -H 'Accept: text/html' '$base/'\n";
		}
		$shell .= "dig +short _index._agents.$host SVCB\ndig +short _index._agents.$host TXT";
		?>
		<details>
			<summary><?php esc_html_e( '4. Verify the public responses', 'wp-agent-readiness' ); ?></summary>
			<p><?php esc_html_e( 'Purge changed paths, then run these commands twice in a terminal. Look for valid JSON, a Markdown search response, the expected homepage Content-Type on every request and the DNS values you published. Replace test with a public title and also check a restricted title.', 'wp-agent-readiness' ); ?></p>
			<?php self::snippet( __( 'Read-only terminal checks', 'wp-agent-readiness' ), $shell ); ?>
			<p><a href="<?php echo esc_url( 'https://isitagentready.com/' . $host ); ?>"><?php esc_html_e( 'Open the external readiness scan for this hostname', 'wp-agent-readiness' ); ?></a></p>
		</details>
		<?php
	}

	/**
	 * Separate publication settings, infrastructure work and unavailable capabilities.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$parts = wp_parse_url( Site::url() );
		$host  = strtolower( $parts['host'] ?? '' );
		?>
		<section id="wpar-setup" aria-labelledby="wpar-heading"
			data-copied="<?php esc_attr_e( 'Copied', 'wp-agent-readiness' ); ?>"
			data-manual="<?php esc_attr_e( 'Text selected. Use your keyboard to copy.', 'wp-agent-readiness' ); ?>">
			<h2 id="wpar-heading"><?php esc_html_e( 'Finish setup outside WordPress', 'wp-agent-readiness' ); ?></h2>
			<p><?php esc_html_e( 'WordPress handles public title search, catalogs and your enabled discovery features. These instructions use the saved configuration. This page does not inspect or change your DNS, physical files or Cloudflare account.', 'wp-agent-readiness' ); ?></p>
			<?php
			if ( '/' !== ( $parts['path'] ?? '/' ) ) {
				echo '<p><strong>' . esc_html__( 'This site shares a domain with other paths. Coordinate domain-wide robots.txt, DNS and Cloudflare rules with the network owner. Use this site’s subdirectory when testing its discovery URLs.', 'wp-agent-readiness' ) . '</strong></p>';
			} elseif ( ! Site::is_public() || 443 !== ( $parts['port'] ?? 443 ) || ! str_contains( $host, '.' )
				|| ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) || filter_var( $host, FILTER_VALIDATE_IP ) ) {
				echo '<p><strong>' . esc_html__( 'Examples become available on a public HTTPS domain using port 443 once discovery is active and any legacy provider has been removed.', 'wp-agent-readiness' ) . '</strong></p>';
			} else {
				self::robots( 'https://' . $host );
				self::cloudflare( $host );
				self::dns( $host );
				self::verify( $host );
			}
			?>
			<h3><?php esc_html_e( 'Checks that need a separate service', 'wp-agent-readiness' ); ?></h3>
			<p><?php esc_html_e( 'OAuth or OpenID Connect discovery requires a real authorization server. OAuth Protected Resource Metadata requires an actual protected API and its authorization server. This plugin exposes anonymous search only. It issues no credentials and publishes neither metadata document.', 'wp-agent-readiness' ); ?></p>
			<p><code>/.well-known/oauth-authorization-server</code> &middot; <code>/.well-known/openid-configuration</code> &middot; <code>/.well-known/oauth-protected-resource</code></p>
			<p><?php esc_html_e( 'The optional auth.md guide explains anonymous access. It cannot satisfy a check for agent registration. WebMCP runs in the browser. The plugin never advertises internal MCP servers, payment protocols or a bot signing service. External scans can still show missing or informational checks.', 'wp-agent-readiness' ); ?></p>
		</section>
		<?php
	}
}
