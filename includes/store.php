<?php
/**
 * Per-user inbox. Captured notices live here; WordPress update data is never deleted.
 *
 * @package WPNotificationsCenter
 */

defined( 'ABSPATH' ) || exit;

/**
 * @param int $user_id User id, or 0 for the current user.
 * @return array<int, array<string, mixed>>
 */
function wnc_get_notices( $user_id = 0 ) {
	$user_id = $user_id ? (int) $user_id : get_current_user_id();
	if ( ! $user_id ) {
		return array();
	}
	if ( ! isset( $GLOBALS['wnc_notice_cache'] ) || ! is_array( $GLOBALS['wnc_notice_cache'] ) ) {
		$GLOBALS['wnc_notice_cache'] = array();
	}
	if ( ! isset( $GLOBALS['wnc_notice_cache'][ $user_id ] ) ) {
		$raw = get_user_meta( $user_id, 'wnc_notices', true );
		$GLOBALS['wnc_notice_cache'][ $user_id ] = is_array( $raw ) ? $raw : array();
	}
	return $GLOBALS['wnc_notice_cache'][ $user_id ];
}

/**
 * @param array<int, array<string, mixed>> $notices Notice records.
 * @param int                               $user_id User id, or 0 for the current user.
 */
function wnc_save_notices( $notices, $user_id = 0 ) {
	$user_id = $user_id ? (int) $user_id : get_current_user_id();
	if ( ! $user_id ) {
		return;
	}
	$notices = wnc_cap_notices( array_values( $notices ) );
	if ( ! isset( $GLOBALS['wnc_notice_cache'] ) || ! is_array( $GLOBALS['wnc_notice_cache'] ) ) {
		$GLOBALS['wnc_notice_cache'] = array();
	}
	$GLOBALS['wnc_notice_cache'][ $user_id ] = $notices;
	update_user_meta( $user_id, 'wnc_notices', $notices );
}

/**
 * Drop the oldest dismissed rows once the inbox is large.
 *
 * @param array<int, array<string, mixed>> $notices Notice records.
 * @return array<int, array<string, mixed>>
 */
function wnc_cap_notices( $notices ) {
	if ( count( $notices ) <= 80 ) {
		return $notices;
	}
	usort(
		$notices,
		function ( $a, $b ) {
			$score = function ( $notice ) {
				$rank = empty( $notice['dismissed'] ) ? 2 : 0;
				if ( empty( $notice['read'] ) ) {
					$rank++;
				}
				return $rank;
			};
			$left  = $score( $a );
			$right = $score( $b );
			if ( $left !== $right ) {
				return $left <=> $right;
			}
			$a_time = isset( $a['updated'] ) ? (int) $a['updated'] : 0;
			$b_time = isset( $b['updated'] ) ? (int) $b['updated'] : 0;
			return $a_time <=> $b_time;
		}
	);
	return array_slice( $notices, -80 );
}

/**
 * @param string $text Plain text.
 * @param int    $max  Maximum characters.
 * @return string
 */
function wnc_trim_text( $text, $max = 2000 ) {
	$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) );
	$length = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	if ( $length > $max ) {
		$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max - 1 ) : substr( $text, 0, $max - 1 );
		$text .= '…';
	}
	return $text;
}

/**
 * Keep links and formatting from captured notices, drop scripts.
 *
 * @param string $html Raw notice HTML.
 * @return string
 */
function wnc_sanitize_notice_html( $html ) {
	$allowed = wp_kses_allowed_html( 'post' );
	$allowed['div']  = array(
		'class' => true,
		'id'    => true,
		'role'  => true,
	);
	$allowed['span'] = array(
		'class' => true,
		'id'    => true,
	);
	$allowed['p']    = array(
		'class' => true,
	);
	if ( isset( $allowed['a'] ) && is_array( $allowed['a'] ) ) {
		$allowed['a']['class']  = true;
		$allowed['a']['target'] = true;
		$allowed['a']['rel']    = true;
	}
	$clean = wp_kses( (string) $html, $allowed );
	if ( strlen( $clean ) > 20000 ) {
		return '<p>' . esc_html( wnc_trim_text( $clean, 2000 ) ) . '</p>';
	}
	return $clean;
}

/**
 * Stable id for a notice on this site.
 *
 * @param string $source_key Stable key such as plugin-updates, or empty.
 * @param string $text       Plain text.
 * @param int    $blog_id    Blog id.
 * @return string
 */
function wnc_notice_id( $source_key, $text, $blog_id ) {
	if ( $source_key ) {
		return 'src_' . substr( md5( $blog_id . '|' . $source_key ), 0, 16 );
	}
	$norm = strtolower( preg_replace( '/\s+/', ' ', trim( $text ) ) );
	return 'n_' . substr( md5( $blog_id . '|' . $norm ), 0, 16 );
}

/**
 * Insert or refresh a notice. Same text does not toast again.
 *
 * @param array<string, mixed> $item    html, text, type, source, source_key.
 * @param int                  $user_id User id, or 0 for the current user.
 * @return bool Whether this was new or the text changed.
 */
function wnc_upsert_notice( $item, $user_id = 0 ) {
	$user_id = $user_id ? (int) $user_id : get_current_user_id();
	if ( ! $user_id ) {
		return false;
	}

	$text = isset( $item['text'] ) ? wnc_trim_text( $item['text'] ) : '';
	if ( '' === $text ) {
		return false;
	}

	$source_key = isset( $item['source_key'] ) ? sanitize_key( $item['source_key'] ) : '';
	$type       = isset( $item['type'] ) ? (string) $item['type'] : 'info';
	if ( ! in_array( $type, array( 'error', 'warning', 'success', 'info' ), true ) ) {
		$type = 'info';
	}

	$html = isset( $item['html'] ) ? wnc_sanitize_notice_html( $item['html'] ) : '';
	if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
		$html = '<p>' . esc_html( $text ) . '</p>';
	}

	$blog_id = (int) get_current_blog_id();
	$id      = wnc_notice_id( $source_key, $text, $blog_id );
	$source  = isset( $item['source'] ) ? sanitize_key( $item['source'] ) : '';
	$notices = wnc_get_notices( $user_id );
	$now     = time();
	$is_new  = false;
	$found   = false;

	foreach ( $notices as $index => $existing ) {
		if ( ! isset( $existing['id'] ) || $existing['id'] !== $id ) {
			continue;
		}
		$found    = true;
		$old_text = isset( $existing['text'] ) ? (string) $existing['text'] : '';
		$existing['html']       = $html;
		$existing['text']       = $text;
		$existing['type']       = $type;
		$existing['source']     = $source;
		$existing['source_key'] = $source_key;
		$existing['blog_id']    = $blog_id;
		if ( $old_text !== $text ) {
			$existing['read']      = false;
			$existing['dismissed'] = false;
			$existing['updated']   = $now;
			$is_new                = true;
		}
		$notices[ $index ] = $existing;
		break;
	}

	if ( ! $found ) {
		$notices[] = array(
			'id'         => $id,
			'html'       => $html,
			'text'       => $text,
			'type'       => $type,
			'source'     => $source,
			'source_key' => $source_key,
			'created'    => $now,
			'updated'    => $now,
			'read'       => false,
			'dismissed'  => false,
			'blog_id'    => $blog_id,
		);
		$is_new = true;
	}

	wnc_save_notices( $notices, $user_id );

	if ( $source_key ) {
		if ( ! isset( $GLOBALS['wnc_seen_sources'] ) || ! is_array( $GLOBALS['wnc_seen_sources'] ) ) {
			$GLOBALS['wnc_seen_sources'] = array();
		}
		$GLOBALS['wnc_seen_sources'][ $source_key ] = true;
	}

	if ( $is_new ) {
		if ( ! isset( $GLOBALS['wnc_new_notices'] ) || ! is_array( $GLOBALS['wnc_new_notices'] ) ) {
			$GLOBALS['wnc_new_notices'] = array();
		}
		$GLOBALS['wnc_new_notices'][] = array(
			'id'   => $id,
			'text' => $text,
			'type' => $type,
		);
	}

	return $is_new;
}

/**
 * @param bool $dismissed True for the dismissed list, false for the inbox.
 * @return array<int, array<string, mixed>>
 */
function wnc_notices_for_blog( $dismissed ) {
	$blog_id = (int) get_current_blog_id();
	$out     = array();
	foreach ( wnc_get_notices() as $notice ) {
		$notice_blog = isset( $notice['blog_id'] ) ? (int) $notice['blog_id'] : 0;
		if ( $notice_blog !== $blog_id ) {
			continue;
		}
		$is_dismissed = ! empty( $notice['dismissed'] );
		if ( (bool) $dismissed !== $is_dismissed ) {
			continue;
		}
		$out[] = $notice;
	}
	usort(
		$out,
		function ( $a, $b ) {
			$a_time = isset( $a['updated'] ) ? (int) $a['updated'] : 0;
			$b_time = isset( $b['updated'] ) ? (int) $b['updated'] : 0;
			return $b_time <=> $a_time;
		}
	);
	return $out;
}

/**
 * @return int
 */
function wnc_unread_count() {
	$count = 0;
	foreach ( wnc_notices_for_blog( false ) as $notice ) {
		if ( empty( $notice['read'] ) ) {
			$count++;
		}
	}
	return $count;
}

/**
 * @param string               $id    Notice id.
 * @param array<string, bool>  $flags read and/or dismissed.
 */
function wnc_set_notice_state( $id, $flags ) {
	if ( ! preg_match( '/^[a-z0-9_]+$/', $id ) ) {
		return;
	}
	$blog_id = (int) get_current_blog_id();
	$notices = wnc_get_notices();
	foreach ( $notices as $index => $notice ) {
		if ( ! isset( $notice['id'] ) || $notice['id'] !== $id ) {
			continue;
		}
		if ( (int) ( isset( $notice['blog_id'] ) ? $notice['blog_id'] : 0 ) !== $blog_id ) {
			continue;
		}
		if ( array_key_exists( 'read', $flags ) ) {
			$notices[ $index ]['read'] = (bool) $flags['read'];
		}
		if ( array_key_exists( 'dismissed', $flags ) ) {
			$notices[ $index ]['dismissed'] = (bool) $flags['dismissed'];
		}
		wnc_save_notices( $notices );
		return;
	}
}

/**
 * Mark every active notice on this site as read.
 */
function wnc_mark_all_read() {
	$blog_id = (int) get_current_blog_id();
	$notices = wnc_get_notices();
	foreach ( $notices as $index => $notice ) {
		if ( (int) ( isset( $notice['blog_id'] ) ? $notice['blog_id'] : 0 ) !== $blog_id ) {
			continue;
		}
		if ( ! empty( $notice['dismissed'] ) ) {
			continue;
		}
		$notices[ $index ]['read'] = true;
	}
	wnc_save_notices( $notices );
}

/**
 * Clear the inbox. Records stay dismissed so a repeated nag is not re-added
 * until its text changes. Update transients are not touched.
 */
function wnc_clear_active() {
	$blog_id = (int) get_current_blog_id();
	$notices = wnc_get_notices();
	foreach ( $notices as $index => $notice ) {
		if ( (int) ( isset( $notice['blog_id'] ) ? $notice['blog_id'] : 0 ) !== $blog_id ) {
			continue;
		}
		if ( ! empty( $notice['dismissed'] ) ) {
			continue;
		}
		$notices[ $index ]['dismissed'] = true;
		$notices[ $index ]['read']      = true;
	}
	wnc_save_notices( $notices );
}

/**
 * Drop our copy of a stable notice. Does not delete the WordPress transient.
 *
 * @param string $source_key Stable key.
 */
function wnc_remove_source( $source_key ) {
	$source_key = sanitize_key( $source_key );
	if ( '' === $source_key ) {
		return;
	}
	$blog_id = (int) get_current_blog_id();
	$notices = wnc_get_notices();
	$next    = array();
	foreach ( $notices as $notice ) {
		$same_blog = (int) ( isset( $notice['blog_id'] ) ? $notice['blog_id'] : 0 ) === $blog_id;
		$same_key  = isset( $notice['source_key'] ) && $notice['source_key'] === $source_key;
		if ( $same_blog && $same_key ) {
			continue;
		}
		$next[] = $notice;
	}
	if ( count( $next ) !== count( $notices ) ) {
		wnc_save_notices( $next );
	}
}
