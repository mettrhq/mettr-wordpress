<?php
/**
 * Plugin Name:       mettr
 * Plugin URI:        https://mettr.app/integrations/wordpress
 * Description:       Live analytics with no delay: who is on your site right now, what they do, where they came from and what broke. Crawlers and AI crawlers, 404s, WooCommerce revenue.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            mettr
 * Author URI:        https://mettr.app
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mettr
 *
 * @package Mettr
 */

defined( 'ABSPATH' ) || exit;

define( 'METTR_VERSION', '0.1.0' );
define( 'METTR_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-contract.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-place.php';
require_once __DIR__ . '/includes/class-visitor.php';
require_once __DIR__ . '/includes/class-client.php';
require_once __DIR__ . '/includes/class-proxy.php';
require_once __DIR__ . '/includes/class-mcp.php';
require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-woocommerce.php';

/**
 * The plugin, made once.
 *
 * @return \Mettr\WordPress\Plugin
 */
function mettr() {
	static $plugin = null;

	if ( null === $plugin ) {
		$settings = new \Mettr\WordPress\Settings();
		$plugin   = new \Mettr\WordPress\Plugin( new \Mettr\WordPress\Client( $settings ), $_SERVER );
		$plugin->register();
		( new \Mettr\WordPress\WooCommerce( $plugin ) )->register();

		if ( is_admin() ) {
			( new \Mettr\WordPress\Admin( $settings ) )->register();
		}
	}

	return $plugin;
}

/**
 * Sends one of the site's own events: mettr_event( 'signup', array( 'plan' => 'pro' ) ).
 *
 * @param string               $name  The event's name.
 * @param array<string, mixed> $props Flat props: up to 30, each a string, number, boolean or null.
 * @return void
 */
function mettr_event( $name, array $props = array() ) {
	mettr()->client()->event( $name, $props, mettr()->visitor() );
}

mettr();
