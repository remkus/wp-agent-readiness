<?php
/**
 * Plugin Name: WP Agent Readiness (MU loader)
 * Description: Loads the WP Agent Readiness plugin from its directory in mu-plugins.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 *
 * @package WPAgentReadiness
 */

defined( 'ABSPATH' ) || exit;

// An interrupted manual update must not cause a fatal error in WordPress.
if ( is_readable( __DIR__ . '/wp-agent-readiness/wp-agent-readiness.php' ) ) {
	require_once __DIR__ . '/wp-agent-readiness/wp-agent-readiness.php';
}
