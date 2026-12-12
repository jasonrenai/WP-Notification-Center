<?php
/**
 * Notifications inbox and the left-hand admin menu.
 *
 * @package WPNotificationsCenter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Top-level Notifications menu. The parent opens the list; Settings is separate.
 */
function wnc_admin_menu() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;

	$count = wnc_unread_count();

	add_menu_page(
		__( 'Notifications', 'wp-notifications-center' ),
		__( 'Notifications', 'wp-notifications-center' ),
		'read',
		'wp-notifications-center',
		'wnc_render_list_page',
		'dashicons-bell',
		26
	);

	add_submenu_page(
		'wp-notifications-center',
		__( 'Notification Settings', 'wp-notifications-center' ),
		__( 'Settings', 'wp-notifications-center' ),
		'manage_options',
		'wp-notifications-center-settings',
		'wnc_render_settings_page'
	);

	global $menu, $submenu;
	if ( isset( $submenu['wp-notifications-center'][0][0] ) ) {
		$submenu['wp-notifications-center'][0][0] = __( 'All Notifications', 'wp-notifications-center' );
	}

	// Badge is applied on the rendered title only. The menu slug passed to
	// add_menu_page stays plain so the admin hook name does not change with the count.
	if ( $count > 0 && is_array( $menu ) ) {
		$shown = $count > 99 ? '99+' : number_format_i18n( $count );
		$badge = sprintf(
			' <span class="awaiting-mod count-%1$d"><span class="pending-count">%2$s</span></span>',
			min( $count, 99 ),
			esc_html( $shown )
		);
		foreach ( $menu as $index => $item ) {
			if ( isset( $item[2] ) && 'wp-notifications-center' === $item[2] ) {
				$menu[ $index ][0] .= $badge;
				break;
			}
		}
	}
}
add_action( 'admin_menu', 'wnc_admin_menu' );
add_action( 'network_admin_menu', 'wnc_admin_menu' );
add_action( 'user_admin_menu', 'wnc_admin_menu' );

/**
 * Inbox: list, mark read, dismiss, clear.
 */
function wnc_render_list_page() {
	if ( ! current_user_can( 'read' ) ) {
		wp_die( esc_html__( 'You do not have permission to view notifications.', 'wp-notifications-center' ) );
	}

	$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'active';
	if ( 'dismissed' !== $view ) {
		$view = 'active';
	}

	$notices         = wnc_notices_for_blog( 'dismissed' === $view );
	$base            = self_admin_url( 'admin.php?page=wp-notifications-center' );
	$dismissed_url   = add_query_arg( 'view', 'dismissed', $base );
	$active_count    = count( wnc_notices_for_blog( false ) );
	$dismissed_count = count( wnc_notices_for_blog( true ) );
	?>
	<div class="wrap wnc-wrap">
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Notifications', 'wp-notifications-center' ); ?></h1>
		<?php if ( current_user_can( 'manage_options' ) ) : ?>
			<a href="<?php echo esc_url( self_admin_url( 'admin.php?page=wp-notifications-center-settings' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Settings', 'wp-notifications-center' ); ?></a>
		<?php endif; ?>
		<hr class="wp-header-end" />
		<p class="description">
			<?php esc_html_e( 'Notices that would have appeared at the top of wp-admin are listed here. Marking them read, dismissing them, or clearing the inbox does not delete WordPress update data.', 'wp-notifications-center' ); ?>
		</p>

		<h2 class="nav-tab-wrapper">
			<a href="<?php echo esc_url( $base ); ?>" class="nav-tab <?php echo 'active' === $view ? 'nav-tab-active' : ''; ?>">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: inbox count. */
						__( 'Inbox (%d)', 'wp-notifications-center' ),
						$active_count
					)
				);
				?>
			</a>
			<a href="<?php echo esc_url( $dismissed_url ); ?>" class="nav-tab <?php echo 'dismissed' === $view ? 'nav-tab-active' : ''; ?>">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: dismissed count. */
						__( 'Dismissed (%d)', 'wp-notifications-center' ),
						$dismissed_count
					)
				);
				?>
			</a>
		</h2>

		<?php if ( 'active' === $view && $notices ) : ?>
			<div class="wnc-bulk">
				<?php wnc_manage_form_open( 'read_all', '', $view ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Mark all read', 'wp-notifications-center' ); ?></button>
				<?php wnc_manage_form_close(); ?>
				<?php wnc_manage_form_open( 'clear', '', $view ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Clear all', 'wp-notifications-center' ); ?></button>
				<?php wnc_manage_form_close(); ?>
			</div>
		<?php endif; ?>

		<?php if ( ! $notices ) : ?>
			<p><?php echo 'dismissed' === $view ? esc_html__( 'No dismissed notifications.', 'wp-notifications-center' ) : esc_html__( 'No notifications.', 'wp-notifications-center' ); ?></p>
		<?php else : ?>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col" class="column-primary"><?php esc_html_e( 'Notification', 'wp-notifications-center' ); ?></th>
						<th scope="col" class="wnc-col-type"><?php esc_html_e( 'Type', 'wp-notifications-center' ); ?></th>
						<th scope="col" class="wnc-col-when"><?php esc_html_e( 'When', 'wp-notifications-center' ); ?></th>
						<?php if ( 'active' === $view ) : ?>
							<th scope="col" class="wnc-col-actions"><?php esc_html_e( 'Actions', 'wp-notifications-center' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $notices as $notice ) : ?>
						<?php
						$id   = isset( $notice['id'] ) ? (string) $notice['id'] : '';
						$type = isset( $notice['type'] ) ? (string) $notice['type'] : 'info';
						$when = ! empty( $notice['updated'] ) ? (int) $notice['updated'] : (int) ( isset( $notice['created'] ) ? $notice['created'] : time() );
						$html = isset( $notice['html'] ) ? wnc_sanitize_notice_html( $notice['html'] ) : '';
						// Core admin JS moves div.notice to just under the page title.
						// Keep the inbox copy in the row.
						$html = wnc_mark_notices_inline( $html );
						?>
						<tr class="<?php echo empty( $notice['read'] ) ? 'wnc-unread' : ''; ?>">
							<td class="column-primary">
								<div class="wnc-body"><?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitized on write and again above. ?></div>
							</td>
							<td><?php echo esc_html( wnc_type_label( $type ) ); ?></td>
							<td>
								<time datetime="<?php echo esc_attr( gmdate( 'c', $when ) ); ?>" title="<?php echo esc_attr( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when ) ); ?>">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: human-readable interval. */
											__( '%s ago', 'wp-notifications-center' ),
											human_time_diff( $when, time() )
										)
									);
									?>
								</time>
							</td>
							<?php if ( 'active' === $view ) : ?>
								<td class="wnc-actions">
									<?php if ( empty( $notice['read'] ) ) : ?>
										<?php wnc_manage_form_open( 'mark_read', $id, $view ); ?>
										<button type="submit" class="button button-small"><?php esc_html_e( 'Mark read', 'wp-notifications-center' ); ?></button>
										<?php wnc_manage_form_close(); ?>
									<?php endif; ?>
									<?php wnc_manage_form_open( 'dismiss', $id, $view ); ?>
									<button type="submit" class="button button-small"><?php esc_html_e( 'Dismiss', 'wp-notifications-center' ); ?></button>
									<?php wnc_manage_form_close(); ?>
								</td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * @param string $type Notice type key.
 * @return string
 */
function wnc_type_label( $type ) {
	$labels = array(
		'error'   => __( 'Error', 'wp-notifications-center' ),
		'warning' => __( 'Warning', 'wp-notifications-center' ),
		'success' => __( 'Success', 'wp-notifications-center' ),
		'info'    => __( 'Info', 'wp-notifications-center' ),
	);
	return isset( $labels[ $type ] ) ? $labels[ $type ] : $labels['info'];
}

/**
 * @param string $action mark_read, dismiss, read_all, or clear.
 * @param string $id     Notice id, optional.
 * @param string $view   active or dismissed.
 */
function wnc_manage_form_open( $action, $id, $view ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'wnc_manage' );
	echo '<input type="hidden" name="action" value="wnc_manage" />';
	echo '<input type="hidden" name="wnc_do" value="' . esc_attr( $action ) . '" />';
	echo '<input type="hidden" name="view" value="' . esc_attr( $view ) . '" />';
	if ( '' !== $id ) {
		echo '<input type="hidden" name="notice_id" value="' . esc_attr( $id ) . '" />';
	}
}

/**
 * Close a manage form.
 */
function wnc_manage_form_close() {
	echo '</form>';
}

/**
 * Handle inbox actions for the current user only.
 */
function wnc_handle_manage() {
	if ( ! current_user_can( 'read' ) ) {
		wp_die( esc_html__( 'You do not have permission to manage notifications.', 'wp-notifications-center' ) );
	}
	check_admin_referer( 'wnc_manage' );

	$action = isset( $_POST['wnc_do'] ) ? sanitize_key( wp_unslash( $_POST['wnc_do'] ) ) : '';
	$id     = isset( $_POST['notice_id'] ) ? sanitize_text_field( wp_unslash( $_POST['notice_id'] ) ) : '';
	if ( ! preg_match( '/^[a-z0-9_]+$/', (string) $id ) ) {
		$id = '';
	}

	if ( 'mark_read' === $action && $id ) {
		wnc_set_notice_state( $id, array( 'read' => true ) );
	} elseif ( 'dismiss' === $action && $id ) {
		wnc_set_notice_state( $id, array( 'dismissed' => true, 'read' => true ) );
	} elseif ( 'read_all' === $action ) {
		wnc_mark_all_read();
	} elseif ( 'clear' === $action ) {
		wnc_clear_active();
	}

	$redirect = self_admin_url( 'admin.php?page=wp-notifications-center' );
	$view     = isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '';
	if ( 'dismissed' === $view && 'clear' !== $action && 'dismiss' !== $action ) {
		$redirect = add_query_arg( 'view', 'dismissed', $redirect );
	}
	wp_safe_redirect( $redirect );
	exit;
}
add_action( 'admin_post_wnc_manage', 'wnc_handle_manage' );
