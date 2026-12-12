<?php
/**
 * Capture admin notices without deleting the data WordPress uses to print them.
 *
 * Callbacks on admin_notices, all_admin_notices, network_admin_notices, and
 * user_admin_notices still run. Their HTML is buffered, stored in the inbox,
 * and not echoed at the top of the page. Update transients are only read.
 *
 * @package WPNotificationsCenter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Arm capture before notice hooks fire. admin_head is early enough that
 * callbacks registered later are still inside the buffer.
 */
function wnc_arm_notice_capture() {
	if ( ! is_admin() || ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return;
	}
	if ( wp_doing_ajax() || wp_doing_cron() ) {
		return;
	}
	static $armed = false;
	if ( $armed ) {
		return;
	}
	$armed = true;

	$hooks = array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' );
	foreach ( $hooks as $hook ) {
		add_action( $hook, 'wnc_notice_buffer_start', PHP_INT_MIN );
		add_action( $hook, 'wnc_notice_buffer_end', PHP_INT_MAX );
	}

	wnc_ingest_extension_updates();
}
add_action( 'admin_head', 'wnc_arm_notice_capture', 0 );

/**
 * Open a buffer for one notice hook.
 */
function wnc_notice_buffer_start() {
	$hook = current_filter();
	if ( ! isset( $GLOBALS['wnc_buffers'] ) || ! is_array( $GLOBALS['wnc_buffers'] ) ) {
		$GLOBALS['wnc_buffers'] = array();
	}
	$GLOBALS['wnc_buffers'][ $hook ] = ob_get_level();
	ob_start();
}

/**
 * Store the buffered notices and discard the top-of-page output.
 */
function wnc_notice_buffer_end() {
	$hook = current_filter();
	if ( empty( $GLOBALS['wnc_buffers'] ) || ! isset( $GLOBALS['wnc_buffers'][ $hook ] ) ) {
		return;
	}
	$level = (int) $GLOBALS['wnc_buffers'][ $hook ];
	unset( $GLOBALS['wnc_buffers'][ $hook ] );

	$html = '';
	while ( ob_get_level() > $level ) {
		$html = ob_get_clean() . $html;
	}
	wnc_ingest_html( $html, $hook );
}

/**
 * Notifications list and Settings. Screen ids differ on network admin, so the
 * page query arg is the stable check.
 *
 * @return bool
 */
function wnc_is_plugin_admin_page() {
	if ( ! is_admin() ) {
		return false;
	}
	$page = '';
	if ( isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing, not a form.
		$page = sanitize_key( wp_unslash( $_GET['page'] ) );
	} elseif ( isset( $_POST['wnc_page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the ajax handler.
		$page = sanitize_key( wp_unslash( $_POST['wnc_page'] ) );
	}
	if ( in_array( $page, array( 'wp-notifications-center', 'wp-notifications-center-settings' ), true ) ) {
		return true;
	}
	if ( ! function_exists( 'get_current_screen' ) ) {
		return false;
	}
	$screen = get_current_screen();
	if ( ! $screen ) {
		return false;
	}
	return in_array(
		$screen->id,
		array(
			'toplevel_page_wp-notifications-center',
			'wp-notifications-center_page_wp-notifications-center-settings',
		),
		true
	);
}

/**
 * Mark plugin screens so CSS can hide banners that plugins print outside the inbox.
 *
 * @param string $classes Body classes.
 * @return string
 */
function wnc_admin_body_class( $classes ) {
	if ( wnc_is_plugin_admin_page() ) {
		$classes .= ' wnc-screen';
	}
	return $classes;
}
add_filter( 'admin_body_class', 'wnc_admin_body_class' );

/**
 * On our own screens, also catch banners that never went through admin_notices
 * (they are printed before the .wrap). The inbox copy stays inside .wrap.
 *
 * @param WP_Screen $screen Current screen.
 */
function wnc_buffer_plugin_screen( $screen ) {
	if ( ! $screen instanceof WP_Screen || ! wnc_is_plugin_admin_page() ) {
		return;
	}
	static $started = false;
	if ( $started ) {
		return;
	}
	$started = true;
	ob_start( 'wnc_filter_plugin_screen_html' );
}
add_action( 'current_screen', 'wnc_buffer_plugin_screen' );

/**
 * Output-buffer callback. Must return the page HTML.
 *
 * @param string $html Full admin page from current_screen onward.
 * @return string
 */
function wnc_filter_plugin_screen_html( $html ) {
	if ( ! is_string( $html ) || '' === $html ) {
		return $html;
	}
	try {
		$split = wnc_strip_notices_before_wrap( $html );
	} catch ( Throwable $e ) {
		unset( $e );
		return $html;
	}
	foreach ( $split['blocks'] as $block ) {
		wnc_ingest_html( $block, 'screen' );
	}
	return $split['html'];
}

/**
 * Store a banner that was still on the Notifications or Settings screen.
 */
function wnc_ajax_capture_stray() {
	check_ajax_referer( 'wnc_stray' );
	if ( ! current_user_can( 'read' ) ) {
		wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
	}
	$page = isset( $_POST['wnc_page'] ) ? sanitize_key( wp_unslash( $_POST['wnc_page'] ) ) : '';
	if ( ! in_array( $page, array( 'wp-notifications-center', 'wp-notifications-center-settings' ), true ) ) {
		wp_send_json_error( array( 'message' => 'Wrong screen' ), 400 );
	}

	$html = isset( $_POST['html'] ) ? wp_unslash( $_POST['html'] ) : '';
	if ( ! is_string( $html ) ) {
		wp_send_json_error( array( 'message' => 'Missing HTML' ), 400 );
	}
	if ( strlen( $html ) > 100000 ) {
		$html = substr( $html, 0, 100000 );
	}

	$GLOBALS['wnc_new_notices'] = array();
	wnc_ingest_html( $html, 'stray' );
	$fresh = ( isset( $GLOBALS['wnc_new_notices'] ) && is_array( $GLOBALS['wnc_new_notices'] ) ) ? $GLOBALS['wnc_new_notices'] : array();
	wp_send_json_success(
		array(
			'fresh'  => $fresh,
			'unread' => wnc_unread_count(),
		)
	);
}
add_action( 'wp_ajax_wnc_capture_stray', 'wnc_ajax_capture_stray' );

/**
 * Remove admin-notice elements that sit above the page .wrap and return them.
 *
 * Inbox rows live inside .wrap, so they are left in place.
 *
 * @param string $html Page HTML.
 * @return array{html: string, blocks: string[]}
 */
function wnc_strip_notices_before_wrap( $html ) {
	$html = (string) $html;
	if ( ! preg_match( '/class=(["\'])wrap(?:\s|\1)/', $html, $match, PREG_OFFSET_CAPTURE ) ) {
		return array(
			'html'   => $html,
			'blocks' => array(),
		);
	}
	$pos     = (int) $match[0][1];
	$cleaned = wnc_remove_notice_markup( substr( $html, 0, $pos ) );
	return array(
		'html'   => $cleaned['html'] . substr( $html, $pos ),
		'blocks' => $cleaned['blocks'],
	);
}

/**
 * Drop notice elements from a fragment. Skips script and style.
 *
 * @param string $html Fragment.
 * @return array{html: string, blocks: string[]}
 */
function wnc_remove_notice_markup( $html ) {
	$length = strlen( $html );
	$i      = 0;
	$out    = '';
	$blocks = array();

	while ( $i < $length ) {
		$lt = strpos( $html, '<', $i );
		if ( false === $lt ) {
			$out .= substr( $html, $i );
			break;
		}
		$out  .= substr( $html, $i, $lt - $i );
		$head  = strtolower( substr( $html, $lt, 7 ) );

		if ( 0 === strpos( $head, '<script' ) || 0 === strpos( $head, '<style' ) ) {
			$close_tag = ( 0 === strpos( $head, '<script' ) ) ? '</script>' : '</style>';
			$close     = stripos( $html, $close_tag, $lt );
			if ( false === $close ) {
				$out .= substr( $html, $lt );
				break;
			}
			$close += strlen( $close_tag );
			$out   .= substr( $html, $lt, $close - $lt );
			$i      = $close;
			continue;
		}

		if ( preg_match( '/^<div\b/i', substr( $html, $lt, 4 ) ) ) {
			$gt = strpos( $html, '>', $lt );
			if ( false === $gt ) {
				$out .= substr( $html, $lt );
				break;
			}
			$tag = substr( $html, $lt, $gt - $lt + 1 );
			if ( wnc_opening_tag_is_notice( $tag ) && false === stripos( $tag, 'wnc-own-notice' ) ) {
				$end = wnc_div_block_end( $html, $gt + 1 );
				if ( null !== $end ) {
					$blocks[] = substr( $html, $lt, $end - $lt );
					$i        = $end;
					continue;
				}
			}
			$out .= $tag;
			$i    = $gt + 1;
			continue;
		}

		$out .= '<';
		$i    = $lt + 1;
	}

	return array(
		'html'   => $out,
		'blocks' => $blocks,
	);
}

/**
 * @param string $tag Opening tag.
 * @return bool
 */
function wnc_opening_tag_is_notice( $tag ) {
	if ( ! preg_match( '/\bclass\s*=\s*([\'"])(.*?)\1/i', $tag, $class ) ) {
		return false;
	}
	$tokens  = preg_split( '/\s+/', trim( $class[2] ) );
	$needles = array(
		'notice',
		'updated',
		'error',
		'update-nag',
		'rank-math-notice',
		'astra-notice',
		'wp-helpers-notice',
		'uagb-notice',
		'spectra-notice',
		'bsf-notice',
	);
	return is_array( $tokens ) && (bool) array_intersect( $tokens, $needles );
}

/**
 * Byte offset just after the div that opened before $offset.
 *
 * @param string $html    HTML.
 * @param int    $offset  Start searching after the opening tag.
 * @return int|null
 */
function wnc_div_block_end( $html, $offset ) {
	$length = strlen( $html );
	$depth  = 1;
	$i      = $offset;
	while ( $i < $length && $depth > 0 ) {
		$lt = strpos( $html, '<', $i );
		if ( false === $lt ) {
			return null;
		}
		$head = strtolower( substr( $html, $lt, 7 ) );
		if ( 0 === strpos( $head, '<script' ) || 0 === strpos( $head, '<style' ) ) {
			$close_tag = ( 0 === strpos( $head, '<script' ) ) ? '</script>' : '</style>';
			$close     = stripos( $html, $close_tag, $lt );
			if ( false === $close ) {
				return null;
			}
			$i = $close + strlen( $close_tag );
			continue;
		}
		if ( 0 === strpos( $head, '</div' ) ) {
			$gt = strpos( $html, '>', $lt );
			if ( false === $gt ) {
				return null;
			}
			$depth--;
			$i = $gt + 1;
			if ( 0 === $depth ) {
				return $i;
			}
			continue;
		}
		if ( preg_match( '/^<div\b/i', substr( $html, $lt, 4 ) ) ) {
			$gt = strpos( $html, '>', $lt );
			if ( false === $gt ) {
				return null;
			}
			$tag = substr( $html, $lt, $gt - $lt + 1 );
			if ( ! preg_match( '/\/\s*>$/', $tag ) ) {
				$depth++;
			}
			$i = $gt + 1;
			continue;
		}
		$i = $lt + 1;
	}
	return null;
}

/**
 * Add the inline class so wp-admin/js/common.js does not move the node
 * under .wp-header-end.
 *
 * @param string $html Notice HTML stored for the inbox.
 * @return string
 */
function wnc_mark_notices_inline( $html ) {
	$updated = preg_replace_callback(
		'/<div\b[^>]*>/i',
		'wnc_inline_notice_tag',
		(string) $html
	);
	return is_string( $updated ) ? $updated : (string) $html;
}

/**
 * @param string[] $matches Regex matches. Only the full tag is used.
 * @return string
 */
function wnc_inline_notice_tag( $matches ) {
	$tag = $matches[0];
	if ( ! preg_match( '/\bclass\s*=\s*([\'"])(.*?)\1/i', $tag, $class ) ) {
		return $tag;
	}
	$tokens = preg_split( '/\s+/', trim( $class[2] ) );
	if ( ! is_array( $tokens ) ) {
		return $tag;
	}
	$needles = array( 'notice', 'updated', 'error', 'update-nag', 'rank-math-notice', 'astra-notice', 'wp-helpers-notice' );
	if ( ! array_intersect( $tokens, $needles ) || in_array( 'inline', $tokens, true ) ) {
		return $tag;
	}
	$new = 'inline ' . trim( $class[2] );
	$replaced = preg_replace(
		'/\bclass\s*=\s*([\'"])(.*?)\1/i',
		'class=' . $class[1] . $new . $class[1],
		$tag,
		1
	);
	return is_string( $replaced ) ? $replaced : $tag;
}

/**
 * @param string $html   Captured markup.
 * @param string $source Hook name.
 */
function wnc_ingest_html( $html, $source ) {
	$html = trim( (string) $html );
	if ( '' === $html ) {
		return;
	}
	foreach ( wnc_parse_notice_html( $html ) as $item ) {
		$item['source'] = $source;
		wnc_upsert_notice( $item );
	}
}

/**
 * Split a captured block into individual notices.
 *
 * @param string $html Captured markup.
 * @return array<int, array<string, string>>
 */
function wnc_parse_notice_html( $html ) {
	$previous = libxml_use_internal_errors( true );
	$doc      = new DOMDocument();
	$wrapped  = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="wnc-capture-root">' . $html . '</div></body></html>';
	$loaded   = $doc->loadHTML( $wrapped );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	if ( ! $loaded ) {
		return array();
	}

	$xpath = new DOMXPath( $doc );
	foreach ( $xpath->query( '//script|//style' ) as $node ) {
		if ( $node->parentNode ) {
			$node->parentNode->removeChild( $node );
		}
	}

	$root = $doc->getElementById( 'wnc-capture-root' );
	if ( ! $root ) {
		return array();
	}

	$nodes = array();
	foreach ( $doc->getElementsByTagName( '*' ) as $element ) {
		if ( ! $element instanceof DOMElement || 'wnc-capture-root' === $element->getAttribute( 'id' ) ) {
			continue;
		}
		if ( ! wnc_element_is_notice( $element ) ) {
			continue;
		}
		$nested = false;
		$parent = $element->parentNode;
		while ( $parent instanceof DOMElement ) {
			if ( wnc_element_is_notice( $parent ) ) {
				$nested = true;
				break;
			}
			$parent = $parent->parentNode;
		}
		if ( ! $nested ) {
			$nodes[] = $element;
		}
	}

	$items = array();
	foreach ( $nodes as $element ) {
		$item = wnc_notice_item_from_element( $element );
		if ( $item ) {
			$items[] = $item;
		}
	}

	if ( $items ) {
		return $items;
	}

	$text = trim( preg_replace( '/\s+/u', ' ', $root->textContent ) );
	if ( '' === $text ) {
		return array();
	}
	$fallback = '';
	foreach ( $root->childNodes as $child ) {
		$fallback .= $doc->saveHTML( $child );
	}
	return array(
		array(
			'html'       => $fallback,
			'text'       => $text,
			'type'       => 'info',
			'source_key' => '',
		),
	);
}

/**
 * @param DOMElement $element Element that might be a notice.
 * @return bool
 */
function wnc_element_is_notice( $element ) {
	$tokens = preg_split( '/\s+/', trim( $element->getAttribute( 'class' ) ) );
	if ( ! is_array( $tokens ) ) {
		return false;
	}
	$needles = array( 'notice', 'updated', 'error', 'update-nag', 'notice-error', 'notice-warning', 'notice-success', 'notice-info' );
	return (bool) array_intersect( $tokens, $needles );
}

/**
 * @param DOMElement $element Notice element.
 * @return array<string, string>|null
 */
function wnc_notice_item_from_element( $element ) {
	$text = trim( preg_replace( '/\s+/u', ' ', $element->textContent ) );
	if ( '' === $text ) {
		return null;
	}
	$class = $element->getAttribute( 'class' );
	$html  = $element->ownerDocument ? $element->ownerDocument->saveHTML( $element ) : '';
	return array(
		'html'       => $html,
		'text'       => $text,
		'type'       => wnc_notice_type_from_class( $class ),
		'source_key' => wnc_source_key_for_notice( $class, $text ),
	);
}

/**
 * @param string $class Class attribute.
 * @return string error|warning|success|info
 */
function wnc_notice_type_from_class( $class ) {
	if ( false !== strpos( $class, 'notice-error' ) || preg_match( '/(^|\s)error(\s|$)/', $class ) ) {
		return 'error';
	}
	if ( false !== strpos( $class, 'notice-warning' ) || false !== strpos( $class, 'update-nag' ) ) {
		return 'warning';
	}
	if ( false !== strpos( $class, 'notice-success' ) || preg_match( '/(^|\s)updated(\s|$)/', $class ) ) {
		return 'success';
	}
	return 'info';
}

/**
 * Core update and maintenance nags share a stable id so each page load
 * does not create a new row.
 *
 * @param string $class Class attribute.
 * @param string $text  Plain text.
 * @return string
 */
function wnc_source_key_for_notice( $class, $text ) {
	if ( false !== stripos( $text, 'automated WordPress update has failed' ) ) {
		return 'core-maintenance';
	}
	if ( false !== strpos( $class, 'update-nag' ) && false !== stripos( $text, 'available' ) ) {
		return 'core-update';
	}
	return '';
}

/**
 * Plugin and theme update rows are list-table UI, not top-of-page nags.
 * Read the update transients and keep one inbox row for each.
 */
function wnc_ingest_extension_updates() {
	if ( ! current_user_can( 'update_plugins' ) && ! current_user_can( 'update_themes' ) ) {
		return;
	}
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! function_exists( 'get_plugin_updates' ) ) {
		require_once ABSPATH . 'wp-admin/includes/update.php';
	}

	if ( current_user_can( 'update_plugins' ) ) {
		$plugins = get_plugin_updates();
		if ( $plugins ) {
			$names = array();
			foreach ( $plugins as $file => $plugin ) {
				$names[] = isset( $plugin->Name ) ? (string) $plugin->Name : (string) $file;
			}
			wnc_upsert_plain_notice(
				sprintf(
					/* translators: %s: comma-separated plugin names. */
					__( 'Plugin updates are available: %s.', 'wp-notifications-center' ),
					implode( ', ', $names )
				),
				'warning',
				'plugin-updates'
			);
		} else {
			wnc_remove_source( 'plugin-updates' );
		}
	}

	if ( current_user_can( 'update_themes' ) ) {
		$themes = get_theme_updates();
		if ( $themes ) {
			$names = array();
			foreach ( $themes as $stylesheet => $theme ) {
				$name    = ( $theme instanceof WP_Theme ) ? $theme->get( 'Name' ) : '';
				$names[] = $name ? $name : (string) $stylesheet;
			}
			wnc_upsert_plain_notice(
				sprintf(
					/* translators: %s: comma-separated theme names. */
					__( 'Theme updates are available: %s.', 'wp-notifications-center' ),
					implode( ', ', $names )
				),
				'warning',
				'theme-updates'
			);
		} else {
			wnc_remove_source( 'theme-updates' );
		}
	}
}

/**
 * After notice hooks have run, fill in a core update row if the nag did not
 * print (for example on update-core.php) and drop it when the update is gone.
 */
function wnc_finalize_update_notices() {
	if ( ! is_admin() || ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return;
	}
	if ( wp_doing_ajax() ) {
		return;
	}
	if ( ! function_exists( 'get_preferred_from_update_core' ) ) {
		require_once ABSPATH . 'wp-admin/includes/update.php';
	}

	$current   = get_preferred_from_update_core();
	$available = is_object( $current ) && isset( $current->response ) && 'upgrade' === $current->response;
	$seen      = ! empty( $GLOBALS['wnc_seen_sources']['core-update'] );
	if ( ! $available ) {
		wnc_remove_source( 'core-update' );
	} elseif ( ! $seen && current_user_can( 'update_core' ) ) {
		$version = isset( $current->current ) ? (string) $current->current : '';
		wnc_upsert_plain_notice(
			sprintf(
				/* translators: %s: WordPress version. */
				__( 'WordPress %s is available. Please update.', 'wp-notifications-center' ),
				$version
			),
			'warning',
			'core-update'
		);
	}

	$maintenance_seen = ! empty( $GLOBALS['wnc_seen_sources']['core-maintenance'] );
	if ( ! wnc_core_maintenance_active() ) {
		wnc_remove_source( 'core-maintenance' );
	} elseif ( ! $maintenance_seen && current_user_can( 'update_core' ) ) {
		wnc_upsert_plain_notice(
			__( 'An automated WordPress update has failed to complete. Please attempt the update again.', 'wp-notifications-center' ),
			'warning',
			'core-maintenance'
		);
	}

	if ( function_exists( 'wnc_send_pending_push' ) ) {
		wnc_send_pending_push();
	}
}
add_action( 'admin_footer', 'wnc_finalize_update_notices', 0 );

/**
 * Same persistent condition as core's maintenance nag, without printing it.
 *
 * @return bool
 */
function wnc_core_maintenance_active() {
	$failed = get_site_option( 'auto_core_update_failed' );
	if ( ! is_array( $failed ) || empty( $failed['attempted'] ) ) {
		return false;
	}
	$comparison = ! empty( $failed['critical'] ) ? '>=' : '>';
	$version    = get_bloginfo( 'version' );
	return version_compare( (string) $failed['attempted'], (string) $version, $comparison );
}

/**
 * Inbox row that links at the updates screen.
 *
 * @param string $text       Plain text.
 * @param string $type       Notice type.
 * @param string $source_key Stable key.
 */
function wnc_upsert_plain_notice( $text, $type, $source_key ) {
	$url  = self_admin_url( 'update-core.php' );
	$html = '<p>' . esc_html( $text ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Review updates', 'wp-notifications-center' ) . '</a></p>';
	wnc_upsert_notice(
		array(
			'html'       => $html,
			'text'       => $text,
			'type'       => $type,
			'source'     => 'updates',
			'source_key' => $source_key,
		)
	);
}
