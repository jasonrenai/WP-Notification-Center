<?php
/**
 * Remove plugin options and per-user inbox data.
 *
 * WordPress update transients are left alone.
 *
 * @package WPNotificationsCenter
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wnc_settings' );
delete_option( 'wnc_vapid_keys' );

delete_metadata( 'user', 0, 'wnc_notices', '', true );
delete_metadata( 'user', 0, 'wnc_push_enabled', '', true );
delete_metadata( 'user', 0, 'wnc_push_subscriptions', '', true );
delete_metadata( 'user', 0, 'wnc_push_last_error', '', true );
