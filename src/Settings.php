<?php
/**
 * Per-site publishing preferences and their native WordPress settings screen.
 *
 * @package WPAgentReadiness
 */

declare( strict_types=1 );

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes saved options and site-specific policy on every read.
 *
 * Deliberately avoids a static options cache. WordPress may switch blogs or
 * register additional public content types within a single request.
 *
 * @phpstan-type Preferences array{
 *     enabled: bool,
 *     post_types: list<string>,
 *     intro: string,
 *     markdown: bool,
 *     webmcp: bool,
 *     a2a: bool,
 *     skills: bool,
 *     poppy: bool,
 *     access: bool,
 *     prefix: bool,
 *     signals: bool
 * }
 */
final class Settings {

	/** Name of both the blog option and its Settings API group. */
	public const OPTION = 'wp_agent_readiness';

	/** Slug under Settings in the individual site's administration menu. */
	private const PAGE = 'wp-agent-readiness';

	/** Maximum number of Unicode characters in the optional introduction. */
	private const INTRO_LIMIT = 320;

	/** Boolean fields and their initial values for a new installation. */
	private const FLAGS = array(
		'enabled'  => true,
		'markdown' => true,
		'webmcp'   => true,
		'a2a'      => true,
		'skills'   => true,
		'poppy'    => false,
		'access'   => false,
		'prefix'   => false,
		'signals'  => false,
	);

	/**
	 * Register site administration hooks without writing defaults to the database.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'register_option' ) );
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( Setup::class, 'enqueue' ) );
	}

	/**
	 * Register the option with the standard options.php permission and nonce checks.
	 *
	 * @return void
	 */
	public static function register_option(): void {
		register_setting(
			self::OPTION,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Place the screen under Settings for administrators of the current site.
	 *
	 * @return void
	 */
	public static function add_page(): void {
		add_options_page(
			__( 'Agent Readiness', 'wp-agent-readiness' ),
			__( 'Agent Readiness', 'wp-agent-readiness' ),
			'manage_options',
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	/**
	 * Get the effective settings for the current site, after applying site policy.
	 *
	 * @return array<string, bool|string|list<string>> Validated preferences.
	 * @phpstan-return Preferences
	 */
	public static function get(): array {
		$settings = self::saved();

		/**
		 * Override per-site settings at runtime without editing stored preferences.
		 *
		 * The return value is validated again. Keep this callback free of side
		 * effects and do not call Settings::get() or Site::enabled() inside it.
		 *
		 * @param array<string, bool|string|list<string>> $settings Stored preferences with defaults applied.
		 */
		$filtered = apply_filters( 'wp_agent_readiness_settings', $settings );

		return $filtered === $settings ? $settings : self::sanitize( $filtered );
	}

	/**
	 * Read preferences without persisting values supplied by policy filters.
	 *
	 * @return array<string, bool|string|list<string>> Saved preferences, or defaults on a new site.
	 * @phpstan-return Preferences
	 */
	private static function saved(): array {
		// Network activation and MU loading must not opt every blog into publication.
		$default = is_multisite() ? array( 'enabled' => false ) : array();
		return self::sanitize( get_option( self::OPTION, $default ) );
	}

	/**
	 * Limit selection to public, searchable post types with a front-end view.
	 *
	 * @return array<string, string> Post type labels indexed by registered slug.
	 */
	private static function available_types(): array {
		$types = get_post_types(
			array(
				'public'              => true,
				'exclude_from_search' => false,
			),
			'objects'
		);
		$names = array();
		foreach ( $types as $type ) {
			if ( Search::safe_type( $type->name ) && is_post_type_viewable( $type ) ) {
				$names[ $type->name ] = $type->labels->name;
			}
		}

		return $names;
	}

	/**
	 * Validate settings from options.php, previous versions or filters.
	 *
	 * Hidden form inputs make unchecked controls explicit. A missing key takes
	 * its default, while an empty or malformed type selection stays empty.
	 * Only true, 1 and the form value "1" enable a flag.
	 *
	 * @param mixed $value Unslashed Settings API value or filtered preferences.
	 * @return array<string, bool|string|list<string>> Whitelisted, normalized settings.
	 * @phpstan-return Preferences
	 */
	public static function sanitize( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			$value = array(
				'enabled'    => false,
				'post_types' => array(),
			);
		}

		$flags = self::FLAGS;
		foreach ( self::FLAGS as $key => $default ) {
			$flags[ $key ] = array_key_exists( $key, $value )
				? in_array( $value[ $key ], array( true, 1, '1' ), true )
				: $default;
		}

		$requested = array_key_exists( 'post_types', $value ) ? $value['post_types'] : array( 'post', 'page' );
		$available = self::available_types();
		$selected  = array();
		foreach ( is_array( $requested ) ? $requested : array() as $slug ) {
			if ( is_string( $slug ) && isset( $available[ $slug ] ) ) {
				$selected[ $slug ] = $slug;
			}
		}

		$intro = is_string( $value['intro'] ?? null ) ? sanitize_text_field( $value['intro'] ) : '';

		return $flags + array(
			'post_types' => array_values( $selected ),
			'intro'      => mb_substr( $intro, 0, self::INTRO_LIMIT, 'UTF-8' ),
		);
	}

	/**
	 * Render the current status and settings using standard WordPress controls.
	 *
	 * WordPress checks the capability again on save. settings_fields() supplies
	 * the option group, update action and nonce expected by options.php.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$saved     = self::saved();
		$effective = self::get();
		$root      = '' === trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Agent Readiness', 'wp-agent-readiness' ); ?></h1>
			<p><?php esc_html_e( 'Choose which published titles and links people and software can find through the public search tools on this site.', 'wp-agent-readiness' ); ?></p>
			<p><a href="#wpar-setup"><?php esc_html_e( 'Finish setup outside WordPress', 'wp-agent-readiness' ); ?></a></p>
			<?php self::status( $effective ); ?>
			<?php if ( $saved !== $effective ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'Site code overrides some preferences. The form shows saved values. The links above reflect the effective settings.', 'wp-agent-readiness' ); ?></p></div>
			<?php endif; ?>
			<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
				<?php settings_fields( self::OPTION ); ?>
				<h2><?php esc_html_e( 'Public content', 'wp-agent-readiness' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox(
						'enabled',
						$saved['enabled'],
						__( 'Public discovery', 'wp-agent-readiness' ),
						__( 'Publish search and discovery documents', 'wp-agent-readiness' ),
						__( 'Turn this off to pause all output from this plugin while keeping your settings.', 'wp-agent-readiness' )
					);
					?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Searchable content', 'wp-agent-readiness' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Searchable content', 'wp-agent-readiness' ); ?></legend>
								<input type="hidden" name="wp_agent_readiness[post_types][]" value="" />
								<?php foreach ( self::available_types() as $slug => $label ) : ?>
									<label>
										<input type="checkbox" name="wp_agent_readiness[post_types][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $saved['post_types'], true ) ); ?> />
										<?php echo esc_html( $label ); ?> <code><?php echo esc_html( $slug ); ?></code>
									</label><br />
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Leave all types unchecked for an empty search. Check any membership, editorial or privacy restrictions before adding a type.', 'wp-agent-readiness' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpar-intro"><?php esc_html_e( 'Introduction', 'wp-agent-readiness' ); ?></label></th>
						<td>
							<textarea name="wp_agent_readiness[intro]" id="wpar-intro" class="large-text" rows="3" maxlength="<?php echo esc_attr( (string) self::INTRO_LIMIT ); ?>" aria-describedby="wpar-intro-description"><?php echo esc_textarea( $saved['intro'] ); ?></textarea>
							<p id="wpar-intro-description" class="description"><?php esc_html_e( 'Optional plain text for the public site description. Leave empty to use the site description.', 'wp-agent-readiness' ); ?></p>
						</td>
					</tr>
				</table>
				<h2><?php esc_html_e( 'Search and discovery tools', 'wp-agent-readiness' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'markdown', $saved['markdown'], __( 'Markdown', 'wp-agent-readiness' ), __( 'Offer the homepage in Markdown', 'wp-agent-readiness' ), __( 'Check that your page cache and CDN serve the requested format on repeat visits.', 'wp-agent-readiness' ) );
					self::checkbox( 'webmcp', $saved['webmcp'], __( 'Browser search', 'wp-agent-readiness' ), __( 'Register a read-only search tool in browsers that support WebMCP', 'wp-agent-readiness' ) );
					self::checkbox( 'a2a', $saved['a2a'], __( 'Agent-to-agent search', 'wp-agent-readiness' ), __( 'Accept public A2A search messages and publish the agent card', 'wp-agent-readiness' ), __( 'This exposes the same public search through a separate POST endpoint.', 'wp-agent-readiness' ) );
					self::checkbox( 'skills', $saved['skills'], __( 'Agent Skills', 'wp-agent-readiness' ), __( 'Publish a guide and index for the public search tool', 'wp-agent-readiness' ) );
					?>
				</table>
				<h2><?php esc_html_e( 'Domain and hosting', 'wp-agent-readiness' ); ?></h2>
				<?php if ( ! $root ) : ?>
					<p><?php esc_html_e( 'This site uses a subdirectory. The access guide, Personal Agent Protocol and Content Signals are inactive until the site has its own domain root.', 'wp-agent-readiness' ); ?></p>
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox( 'access', $saved['access'], __( 'Access guide', 'wp-agent-readiness' ), __( 'Explain anonymous access at /auth.md', 'wp-agent-readiness' ), __( 'This guide does not register agents or issue credentials.', 'wp-agent-readiness' ) );
					self::checkbox( 'poppy', $saved['poppy'], __( 'Personal Agent Protocol', 'wp-agent-readiness' ), __( 'Describe public website access at /.well-known/poppy.json', 'wp-agent-readiness' ), __( 'Enable only if this domain has no conflicting sign-in or discovery configuration.', 'wp-agent-readiness' ) );
					self::checkbox( 'prefix', $saved['prefix'], __( 'Hosting compatibility', 'wp-agent-readiness' ), __( 'Accept prefixed discovery paths for an upstream rewrite', 'wp-agent-readiness' ), __( 'For hosts that reserve /.well-known/. Configure your edge rewrite separately.', 'wp-agent-readiness' ) );
					self::checkbox( 'signals', $saved['signals'], __( 'Content Signals', 'wp-agent-readiness' ), __( 'Declare search and AI input allowed and AI training disallowed', 'wp-agent-readiness' ), __( 'This changes the policy in virtual robots.txt. A physical file or CDN-managed policy needs separate configuration.', 'wp-agent-readiness' ) );
					?>
				</table>
				<p><?php esc_html_e( 'After saving, refresh affected caches and verify the public pages as a signed-out visitor.', 'wp-agent-readiness' ); ?></p>
				<?php submit_button(); ?>
			</form>
			<?php Setup::render(); ?>
		</div>
		<?php
	}

	/**
	 * Explain blockers or link to a small set of enabled public documents.
	 *
	 * @param array<string, bool|string|list<string>> $settings Effective preferences.
	 * @phpstan-param Preferences $settings
	 * @return void
	 */
	private static function status( array $settings ): void {
		if ( Site::conflict() ) {
			$message = __( 'A legacy discovery plugin is active. Review installed and must-use plugins before switching providers.', 'wp-agent-readiness' );
		} elseif ( ! $settings['enabled'] ) {
			$message = __( 'Public discovery is paused for this site.', 'wp-agent-readiness' );
		} elseif ( ! Site::is_public() ) {
			$message = __( 'Public output is paused. Check the HTTPS site address, the search engine visibility setting under Settings → Reading and any custom publishing restrictions.', 'wp-agent-readiness' );
		} else {
			$message = '';
		}

		if ( '' !== $message ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $message ) . '</p></div>';
			return;
		}

		$links = array(
			'/.well-known/ai-catalog.json' => __( 'Discovery catalog', 'wp-agent-readiness' ),
			'/.well-known/api-catalog'     => __( 'API catalog', 'wp-agent-readiness' ),
		);
		if ( Site::enabled( 'markdown' ) ) {
			$links['/index.md'] = __( 'Markdown homepage', 'wp-agent-readiness' );
		}
		if ( Site::enabled( 'a2a' ) ) {
			$links['/.well-known/agent-card.json'] = __( 'Agent card', 'wp-agent-readiness' );
		}

		?>
		<div class="notice notice-info inline">
			<p><strong><?php esc_html_e( 'Check public documents', 'wp-agent-readiness' ); ?></strong></p>
			<ul class="ul-disc">
				<?php foreach ( $links as $path => $label ) : ?>
					<li><a href="<?php echo esc_url( Site::url( $path ) ); ?>"><?php echo esc_html( $label ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Print an accessible checkbox row with an explicit false value when unchecked.
	 *
	 * @param string $key         Boolean option key.
	 * @param bool   $selected    Currently saved value.
	 * @param string $label       Row heading.
	 * @param string $text        Checkbox label.
	 * @param string $description Optional hint shown below the label.
	 * @return void
	 */
	private static function checkbox( string $key, bool $selected, string $label, string $text, string $description = '' ): void {
		$name = self::OPTION . '[' . $key . ']';
		$id   = 'wpar-' . $key;
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0" />
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $selected ); ?>
					<?php if ( '' !== $description ) : ?>
						aria-describedby="<?php echo esc_attr( $id ); ?>"
					<?php endif; ?>
					/>
					<?php echo esc_html( $text ); ?>
				</label>
				<?php if ( '' !== $description ) : ?>
					<p class="description" id="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}
}
