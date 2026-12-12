<?php
/**
 * Plugin Name: WP Notifications Center
 * Plugin URI: https://chartclock.com
 * Description: Collects wp-admin notices into one inbox with a bell, toasts, and optional browser push. Does not delete WordPress update data.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Jason Renai
 * Author URI: https://chartclock.com
 * License: GPLv2 or later
 * Text Domain: wp-notifications-center
 *
 * Admin only. The public front end is unchanged.
 *
 * @package WPNotificationsCenter
 */

defined( 'ABSPATH' ) || exit;

define( 'WNC_VERSION', '1.0.0' );
define( 'WNC_FILE', __FILE__ );
define( 'WNC_PATH', plugin_dir_path( __FILE__ ) );
define( 'WNC_URL', plugin_dir_url( __FILE__ ) );

require_once WNC_PATH . 'includes/store.php';
require_once WNC_PATH . 'includes/push.php';
require_once WNC_PATH . 'includes/capture.php';
require_once WNC_PATH . 'includes/admin-bar.php';
require_once WNC_PATH . 'includes/page.php';
require_once WNC_PATH . 'includes/settings.php';
require_once WNC_PATH . 'includes/assets.php';

/**
 * Generate VAPID keys and default options. Push stays off until an admin opts in.
 */
function wnc_activate() {
	wnc_ensure_vapid_keys();
	if ( false === get_option( 'wnc_settings', false ) ) {
		add_option(
			'wnc_settings',
			array(
				'toasts_enabled' => 1,
				'toast_seconds'  => 6,
			),
			'',
			false
		);
	}
}
register_activation_hook( __FILE__, 'wnc_activate' );

/**
 * Settings shortcut on the Plugins screen.
 *
 * @param string[] $links Existing action links.
 * @return string[]
 */
function wnc_plugin_action_links( $links ) {
	if ( current_user_can( 'manage_options' ) ) {
		$url     = self_admin_url( 'admin.php?page=wp-notifications-center-settings' );
		$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'wp-notifications-center' ) . '</a>';
	}
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'wnc_plugin_action_links' );
