<?php
/**
 * Settings: toasts and optional browser push.
 *
 * @package WPNotificationsCenter
 */

defined( 'ABSPATH' ) || exit;

/**
 * @return array{toasts_enabled: int, toast_seconds: int}
 */
function wnc_get_settings() {
	$defaults = array(
		'toasts_enabled' => 1,
		'toast_seconds'  => 6,
	);
	$stored = get_option( 'wnc_settings', array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	$settings                     = wp_parse_args( $stored, $defaults );
	$settings['toasts_enabled']   = empty( $settings['toasts_enabled'] ) ? 0 : 1;
	$settings['toast_seconds']    = min( 30, max( 3, absint( $settings['toast_seconds'] ) ) );
	return $settings;
}

/**
 * Push and other plugin options. The inbox stays on the parent menu item.
 */
function wnc_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to change notification settings.', 'wp-notifications-center' ) );
	}

	$settings = wnc_get_settings();
	$keys     = wnc_ensure_vapid_keys();
	$enabled  = wnc_push_enabled();
	$error    = (string) get_user_meta( get_current_user_id(), 'wnc_push_last_error', true );
	$updated  = isset( $_GET['updated'] ) && '1' === $_GET['updated'];
	$has_keys = is_array( $keys ) && ! empty( $keys['public'] );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Notification Settings', 'wp-notifications-center' ); ?></h1>
		<?php if ( $updated ) : ?>
			<div class="notice notice-success inline wnc-own-notice"><p><?php esc_html_e( 'Settings saved.', 'wp-notifications-center' ); ?></p></div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wnc_save_settings' ); ?>
			<input type="hidden" name="action" value="wnc_save_settings" />
			<h2><?php esc_html_e( 'Toasts', 'wp-notifications-center' ); ?></h2>
			<p class="description"><?php esc_html_e( 'New notices hover at the top right of wp-admin and fade out. The inbox and the bell still update when toasts are off.', 'wp-notifications-center' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Show toasts', 'wp-notifications-center' ); ?></th>
					<td>
						<label for="wnc-toasts-enabled">
							<input type="checkbox" name="toasts_enabled" id="wnc-toasts-enabled" value="1" <?php checked( $settings['toasts_enabled'], 1 ); ?> />
							<?php esc_html_e( 'Show a toast when a new admin notice arrives', 'wp-notifications-center' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wnc-toast-seconds"><?php esc_html_e( 'Toast duration', 'wp-notifications-center' ); ?></label></th>
					<td>
						<input type="number" min="3" max="30" step="1" class="small-text" id="wnc-toast-seconds" name="toast_seconds" value="<?php echo esc_attr( (string) $settings['toast_seconds'] ); ?>" />
						<?php esc_html_e( 'seconds', 'wp-notifications-center' ); ?>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'wp-notifications-center' ) ); ?>
		</form>

		<hr />

		<h2><?php esc_html_e( 'Browser push', 'wp-notifications-center' ); ?></h2>
		<p>
			<?php esc_html_e( 'Optional. Off until you enable it on this browser. The plugin generates a VAPID key pair and stores it on this site, then delivers Web Push itself. No third-party push vendor is used.', 'wp-notifications-center' ); ?>
		</p>
		<?php if ( ! is_ssl() ) : ?>
			<div class="notice notice-warning inline wnc-own-notice"><p><?php esc_html_e( 'Browser push requires HTTPS.', 'wp-notifications-center' ); ?></p></div>
		<?php endif; ?>
		<?php if ( ! $has_keys ) : ?>
			<div class="notice notice-error inline wnc-own-notice"><p><?php esc_html_e( 'VAPID keys could not be generated. This server needs OpenSSL with the P-256 curve.', 'wp-notifications-center' ); ?></p></div>
		<?php else : ?>
			<p>
				<?php esc_html_e( 'Status:', 'wp-notifications-center' ); ?>
				<strong id="wnc-push-state"><?php echo $enabled ? esc_html__( 'On', 'wp-notifications-center' ) : esc_html__( 'Off', 'wp-notifications-center' ); ?></strong>
			</p>
			<p>
				<button type="button" class="button button-primary" id="wnc-push-enable" <?php disabled( ! is_ssl() ); ?>>
					<?php echo $enabled ? esc_html__( 'Subscribe this browser', 'wp-notifications-center' ) : esc_html__( 'Enable browser push', 'wp-notifications-center' ); ?>
				</button>
				<button type="button" class="button" id="wnc-push-disable" <?php echo $enabled ? '' : 'hidden'; ?>>
					<?php esc_html_e( 'Turn off browser push', 'wp-notifications-center' ); ?>
				</button>
			</p>
			<p id="wnc-push-message" class="description"></p>
			<?php if ( '' !== $error ) : ?>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: error message. */ __( 'Last delivery note: %s', 'wp-notifications-center' ), $error ) ); ?></p>
			<?php endif; ?>
			<p class="description">
				<?php esc_html_e( 'Public key', 'wp-notifications-center' ); ?>
				<br />
				<code class="wnc-key"><?php echo esc_html( (string) $keys['public'] ); ?></code>
			</p>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Save toast options. Push subscriptions are stored separately from the browser.
 */
function wnc_handle_save_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to change notification settings.', 'wp-notifications-center' ) );
	}
	check_admin_referer( 'wnc_save_settings' );

	$seconds  = isset( $_POST['toast_seconds'] ) ? absint( $_POST['toast_seconds'] ) : 6;
	$settings = array(
		'toasts_enabled' => empty( $_POST['toasts_enabled'] ) ? 0 : 1,
		'toast_seconds'  => min( 30, max( 3, $seconds ) ),
	);
	if ( false === get_option( 'wnc_settings', false ) ) {
		add_option( 'wnc_settings', $settings, '', false );
	} else {
		update_option( 'wnc_settings', $settings, false );
	}

	wp_safe_redirect( add_query_arg( 'updated', '1', self_admin_url( 'admin.php?page=wp-notifications-center-settings' ) ) );
	exit;
}
add_action( 'admin_post_wnc_save_settings', 'wnc_handle_save_settings' );
