<?php
/**
 * Plugin Name: WP Agent Readiness
 * Description: Publish searchable public titles, Markdown and discovery documents without exposing private WordPress services.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Update URI: false
 * Author: Remkus de Vries
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: wp-agent-readiness
 * Domain Path: /languages
 *
 * @package WPAgentReadiness
 */

namespace WPAgentReadiness;

defined( 'ABSPATH' ) || exit;

// MU plugins run before ordinary plugins and have no activation-time compatibility check.
if ( PHP_VERSION_ID < 80100 || version_compare( $GLOBALS['wp_version'], '6.5', '<' )
	|| defined( 'WP_AGENT_READINESS_VERSION' ) ) {
	return;
}

define( 'WP_AGENT_READINESS_VERSION', '1.0.0' );
define( 'WP_AGENT_READINESS_FILE', __FILE__ );

require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/Site.php';
require_once __DIR__ . '/src/Search.php';
require_once __DIR__ . '/src/ArchiveAgent.php';
require_once __DIR__ . '/src/Documents.php';
require_once __DIR__ . '/src/Homepage.php';
require_once __DIR__ . '/src/Router.php';
require_once __DIR__ . '/src/Setup.php';
require_once __DIR__ . '/src/Plugin.php';

Plugin::register();
