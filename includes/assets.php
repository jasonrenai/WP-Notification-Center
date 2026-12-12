<?php
/**
 * Admin CSS, toast boot data, and the unread-count heartbeat.
 *
 * @package WPNotificationsCenter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Styles and script on every wp-admin screen. Not on the public front end.
 *
 * @param string $hook_suffix Current admin page.
 */
function wnc_enqueue_admin_assets( $hook_suffix ) {
	unset( $hook_suffix );
	if ( ! is_admin() || ! current_user_can( 'read' ) ) {
		return;
	}

	wp_enqueue_style(
		'wnc-admin',
		WNC_URL . 'assets/css/admin.css',
		array(),
		WNC_VERSION
	);
	wp_enqueue_script(
		'wnc-admin',
		WNC_URL . 'assets/js/admin.js',
		array( 'jquery', 'heartbeat', 'common' ),
		WNC_VERSION,
		true
	);
}
add_action( 'admin_enqueue_scripts', 'wnc_enqueue_admin_assets' );

/**
 * Data for toasts. Printed after notices have been captured.
 */
function wnc_queue_boot_script() {
	if ( ! is_admin() || ! current_user_can( 'read' ) || ! wp_script_is( 'wnc-admin', 'enqueued' ) ) {
		return;
	}
	wp_add_inline_script(
		'wnc-admin',
		'var wncBoot = ' . wp_json_encode( wnc_boot_data() ) . ';',
		'before'
	);
}
add_action( 'admin_footer', 'wnc_queue_boot_script', 1 );

/**
 * @return array<string, mixed>
 */
function wnc_boot_data() {
	$settings = wnc_get_settings();
	$data     = array(
		'newNotices'    => ( isset( $GLOBALS['wnc_new_notices'] ) && is_array( $GLOBALS['wnc_new_notices'] ) ) ? $GLOBALS['wnc_new_notices'] : array(),
		'unread'        => wnc_unread_count(),
		'toastsEnabled' => ! empty( $settings['toasts_enabled'] ),
		'toastMs'       => (int) $settings['toast_seconds'] * 1000,
		'pageUrl'       => self_admin_url( 'admin.php?page=wp-notifications-center' ),
		'cursor'        => time(),
		'sweepNotices'  => wnc_is_plugin_admin_page(),
		'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
		'strayNonce'    => wp_create_nonce( 'wnc_stray' ),
		'pageSlug'      => isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- current admin page, not a form.
	);

	if ( current_user_can( 'manage_options' ) ) {
		$keys      = wnc_ensure_vapid_keys();
		$endpoints = array();
		foreach ( wnc_get_push_subscriptions() as $subscription ) {
			if ( ! empty( $subscription['endpoint'] ) ) {
				$endpoints[] = (string) $subscription['endpoint'];
			}
		}
		$data['push'] = array(
			'enabled'   => wnc_push_enabled(),
			'publicKey' => ( is_array( $keys ) && ! empty( $keys['public'] ) ) ? (string) $keys['public'] : '',
			'swUrl'     => admin_url( 'admin-ajax.php?action=wnc_sw' ),
			'swScope'   => '/wp-admin/',
			'restRoot'  => rest_url( 'wnc/v1' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'endpoints' => $endpoints,
			'secure'    => is_ssl(),
		);
	}

	return $data;
}

/**
 * Keep the bell count and toasts in step across open admin tabs.
 *
 * @param array<string, mixed> $response Heartbeat response.
 * @param array<string, mixed> $data     Heartbeat request.
 * @return array<string, mixed>
 */
function wnc_heartbeat( $response, $data ) {
	if ( ! is_admin() || empty( $data['wnc'] ) || ! is_array( $data['wnc'] ) || ! current_user_can( 'read' ) ) {
		return $response;
	}

	$since = isset( $data['wnc']['since'] ) ? (int) $data['wnc']['since'] : 0;
	$fresh = array();
	foreach ( wnc_notices_for_blog( false ) as $notice ) {
		$updated = isset( $notice['updated'] ) ? (int) $notice['updated'] : 0;
		if ( $updated > $since && empty( $notice['read'] ) ) {
			$fresh[] = array(
				'id'      => isset( $notice['id'] ) ? (string) $notice['id'] : '',
				'text'    => isset( $notice['text'] ) ? (string) $notice['text'] : '',
				'type'    => isset( $notice['type'] ) ? (string) $notice['type'] : 'info',
				'updated' => $updated,
			);
		}
	}

	$cursor = time();
	foreach ( $fresh as $notice ) {
		if ( $notice['updated'] > $cursor ) {
			$cursor = $notice['updated'];
		}
	}

	$response['wnc'] = array(
		'unread' => wnc_unread_count(),
		'fresh'  => $fresh,
		'cursor' => $cursor,
	);
	return $response;
}
add_filter( 'heartbeat_received', 'wnc_heartbeat', 10, 2 );
