<?php
/**
 * Bell on the right side of the admin bar, beside Howdy.
 *
 * In wp-admin the account item is registered at priority 9991 and recovery
 * mode at 9992. Priority 9992 runs first (this plugin loads earlier), so the
 * bell is the next floated item to the right of the profile. The front end
 * admin bar is left alone.
 *
 * @package WPNotificationsCenter
 */

defined( 'ABSPATH' ) || exit;

/**
 * @param WP_Admin_Bar $wp_admin_bar Admin bar instance.
 */
function wnc_admin_bar_bell( $wp_admin_bar ) {
	if ( ! is_admin() || ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return;
	}

	$count = wnc_unread_count();
	$title = '<span class="ab-icon" aria-hidden="true"></span>';
	if ( $count > 0 ) {
		$shown  = $count > 99 ? '99+' : number_format_i18n( $count );
		$title .= '<span class="ab-label">' . esc_html( $shown ) . '</span>';
		$sr     = sprintf(
			/* translators: %s: unread count. */
			_n( '%s unread notification', '%s unread notifications', $count, 'wp-notifications-center' ),
			number_format_i18n( $count )
		);
	} else {
		$sr = __( 'Notifications', 'wp-notifications-center' );
	}
	$title .= '<span class="screen-reader-text">' . esc_html( $sr ) . '</span>';

	$wp_admin_bar->add_node(
		array(
			'id'     => 'wnc-bell',
			'parent' => 'top-secondary',
			'title'  => $title,
			'href'   => self_admin_url( 'admin.php?page=wp-notifications-center' ),
			'meta'   => array(
				'title' => __( 'Notifications', 'wp-notifications-center' ),
			),
		)
	);
}
add_action( 'admin_bar_menu', 'wnc_admin_bar_bell', 9992 );
