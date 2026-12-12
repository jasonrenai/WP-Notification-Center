<?php
/**
 * Optional Web Push. VAPID keys are generated and stored by this plugin.
 * Nothing is sent until an administrator subscribes a browser.
 *
 * @package WPNotificationsCenter
 */

defined( 'ABSPATH' ) || exit;

/**
 * @return array<string, mixed>
 */
function wnc_ensure_vapid_keys() {
	$existing = get_option( 'wnc_vapid_keys', array() );
	if ( is_array( $existing ) && ! empty( $existing['private_pem'] ) && ! empty( $existing['public'] ) ) {
		return $existing;
	}
	if ( ! function_exists( 'openssl_pkey_new' ) ) {
		return array();
	}

	$key = openssl_pkey_new(
		array(
			'private_key_type' => OPENSSL_KEYTYPE_EC,
			'curve_name'       => 'prime256v1',
		)
	);
	if ( ! $key ) {
		return array();
	}
	$pem = '';
	if ( ! openssl_pkey_export( $key, $pem ) ) {
		return array();
	}
	$details = openssl_pkey_get_details( $key );
	$public  = wnc_raw_public_from_details( $details );
	if ( '' === $public ) {
		return array();
	}

	$stored = array(
		'private_pem' => $pem,
		'public'      => wnc_base64url_encode( $public ),
		'created'     => time(),
	);
	if ( false === get_option( 'wnc_vapid_keys', false ) ) {
		add_option( 'wnc_vapid_keys', $stored, '', false );
	} else {
		update_option( 'wnc_vapid_keys', $stored, false );
	}
	return $stored;
}

/**
 * @param int $user_id User id, or 0 for the current user.
 * @return bool
 */
function wnc_push_enabled( $user_id = 0 ) {
	$user_id = $user_id ? (int) $user_id : get_current_user_id();
	return $user_id && '1' === (string) get_user_meta( $user_id, 'wnc_push_enabled', true );
}

/**
 * @param int $user_id User id, or 0 for the current user.
 * @return array<int, array<string, mixed>>
 */
function wnc_get_push_subscriptions( $user_id = 0 ) {
	$user_id = $user_id ? (int) $user_id : get_current_user_id();
	if ( ! $user_id ) {
		return array();
	}
	$raw = get_user_meta( $user_id, 'wnc_push_subscriptions', true );
	return is_array( $raw ) ? $raw : array();
}

/**
 * @param string $message Short error safe to show in settings.
 */
function wnc_set_push_error( $message ) {
	$user_id = get_current_user_id();
	if ( ! $user_id ) {
		return;
	}
	update_user_meta( $user_id, 'wnc_push_last_error', wnc_trim_text( $message, 180 ) );
}

/**
 * @param string $endpoint Push endpoint URL.
 */
function wnc_remove_push_subscription( $endpoint ) {
	$user_id = get_current_user_id();
	if ( ! $user_id || '' === $endpoint ) {
		return;
	}
	$next = array();
	foreach ( wnc_get_push_subscriptions( $user_id ) as $subscription ) {
		if ( isset( $subscription['endpoint'] ) && $subscription['endpoint'] === $endpoint ) {
			continue;
		}
		$next[] = $subscription;
	}
	update_user_meta( $user_id, 'wnc_push_subscriptions', $next );
}

/**
 * Send one push for notices captured during this request.
 */
function wnc_send_pending_push() {
	if ( empty( $GLOBALS['wnc_new_notices'] ) || ! is_array( $GLOBALS['wnc_new_notices'] ) ) {
		return;
	}
	if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) || ! wnc_push_enabled() ) {
		return;
	}
	$subscriptions = wnc_get_push_subscriptions();
	if ( ! $subscriptions ) {
		return;
	}

	$notices = $GLOBALS['wnc_new_notices'];
	$body    = isset( $notices[0]['text'] ) ? (string) $notices[0]['text'] : __( 'New admin notification', 'wp-notifications-center' );
	$extra   = count( $notices ) - 1;
	if ( $extra > 0 ) {
		$body .= ' ' . sprintf(
			/* translators: %d: number of additional notifications. */
			_n( '(+%d more)', '(+%d more)', $extra, 'wp-notifications-center' ),
			$extra
		);
	}

	$icon    = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( 192 ) : '';
	$payload = wp_json_encode(
		array(
			'title' => html_entity_decode( wp_strip_all_tags( get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' ),
			'body'  => wnc_trim_text( $body, 180 ),
			'url'   => self_admin_url( 'admin.php?page=wp-notifications-center' ),
			'icon'  => $icon,
		)
	);
	if ( ! is_string( $payload ) || '' === $payload ) {
		return;
	}

	foreach ( $subscriptions as $subscription ) {
		wnc_webpush_send( $subscription, $payload );
	}
}

/**
 * @param array<string, mixed> $subscription endpoint, p256dh, auth.
 * @param string               $payload      JSON payload.
 */
function wnc_webpush_send( $subscription, $payload ) {
	$endpoint = isset( $subscription['endpoint'] ) ? (string) $subscription['endpoint'] : '';
	$p256dh   = isset( $subscription['p256dh'] ) ? (string) $subscription['p256dh'] : '';
	$auth     = isset( $subscription['auth'] ) ? (string) $subscription['auth'] : '';
	if ( '' === $endpoint || '' === $p256dh || '' === $auth ) {
		return;
	}

	$keys = wnc_ensure_vapid_keys();
	if ( empty( $keys['private_pem'] ) || empty( $keys['public'] ) ) {
		wnc_set_push_error( __( 'VAPID keys are missing.', 'wp-notifications-center' ) );
		return;
	}

	$audience = wnc_push_audience( $endpoint );
	if ( '' === $audience ) {
		wnc_set_push_error( __( 'Push endpoint is not a valid URL.', 'wp-notifications-center' ) );
		return;
	}

	$email = sanitize_email( (string) get_option( 'admin_email' ) );
	if ( '' === $email ) {
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$email = 'admin@' . ( $host ? $host : 'localhost' );
	}
	$jwt = wnc_vapid_jwt( $audience, 'mailto:' . $email, (string) $keys['private_pem'] );
	if ( '' === $jwt ) {
		wnc_set_push_error( __( 'Could not sign the push token.', 'wp-notifications-center' ) );
		return;
	}

	$body = wnc_webpush_encrypt( $payload, $p256dh, $auth );
	if ( '' === $body ) {
		wnc_set_push_error( __( 'Could not encrypt the push payload.', 'wp-notifications-center' ) );
		return;
	}

	$response = wp_remote_post(
		$endpoint,
		array(
			'timeout'     => 2,
			'redirection' => 0,
			'headers'     => array(
				'Authorization'    => 'vapid t=' . $jwt . ', k=' . $keys['public'],
				'Content-Type'     => 'application/octet-stream',
				'Content-Encoding' => 'aes128gcm',
				'TTL'              => '86400',
				'Content-Length'   => (string) strlen( $body ),
			),
			'body'        => $body,
		)
	);

	if ( is_wp_error( $response ) ) {
		wnc_set_push_error( $response->get_error_message() );
		return;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 404 === $code || 410 === $code ) {
		wnc_remove_push_subscription( $endpoint );
		wnc_set_push_error( __( 'A browser subscription expired and was removed.', 'wp-notifications-center' ) );
		return;
	}
	if ( $code < 200 || $code >= 300 ) {
		wnc_set_push_error( sprintf( 'Push service returned HTTP %d.', $code ) );
		return;
	}
	delete_user_meta( get_current_user_id(), 'wnc_push_last_error' );
}

/**
 * @param string $endpoint Absolute push service URL.
 * @return string Origin, or empty.
 */
function wnc_push_audience( $endpoint ) {
	$parts = wp_parse_url( $endpoint );
	if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return '';
	}
	$audience = $parts['scheme'] . '://' . $parts['host'];
	if ( ! empty( $parts['port'] ) ) {
		$port    = (int) $parts['port'];
		$default = ( 'https' === $parts['scheme'] ) ? 443 : 80;
		if ( $port !== $default ) {
			$audience .= ':' . $port;
		}
	}
	return $audience;
}

/**
 * @param string $binary Raw bytes.
 * @return string
 */
function wnc_base64url_encode( $binary ) {
	return rtrim( strtr( base64_encode( $binary ), '+/', '-_' ), '=' );
}

/**
 * @param string $data Base64 or base64url.
 * @return string
 */
function wnc_base64url_decode( $data ) {
	$data = strtr( (string) $data, '-_', '+/' );
	$pad  = strlen( $data ) % 4;
	if ( 0 !== $pad ) {
		$data .= str_repeat( '=', 4 - $pad );
	}
	$out = base64_decode( $data, true );
	return false === $out ? '' : $out;
}

/**
 * @param string $value      Raw bytes or base64url.
 * @param int    $raw_length Expected raw length.
 * @return string
 */
function wnc_decode_key( $value, $raw_length ) {
	$value = (string) $value;
	if ( strlen( $value ) === $raw_length ) {
		return $value;
	}
	$decoded = wnc_base64url_decode( $value );
	if ( strlen( $decoded ) === $raw_length ) {
		return $decoded;
	}
	return '';
}

/**
 * @param array<string, mixed>|false $details openssl_pkey_get_details() result.
 * @return string Uncompressed P-256 point, or empty.
 */
function wnc_raw_public_from_details( $details ) {
	if ( ! is_array( $details ) || empty( $details['ec']['x'] ) || empty( $details['ec']['y'] ) ) {
		return '';
	}
	$x = str_pad( (string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT );
	$y = str_pad( (string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT );
	return "\x04" . $x . $y;
}

/**
 * @param string $raw 65-byte uncompressed point.
 * @return string PEM, or empty.
 */
function wnc_ec_public_pem_from_raw( $raw ) {
	if ( 65 !== strlen( $raw ) || "\x04" !== $raw[0] ) {
		return '';
	}
	$prefix = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' );
	$body   = chunk_split( base64_encode( $prefix . $raw ), 64, "\n" );
	return "-----BEGIN PUBLIC KEY-----\n" . $body . "-----END PUBLIC KEY-----\n";
}

/**
 * @param string $salt   HKDF salt.
 * @param string $ikm    Input keying material.
 * @param string $info   Info string.
 * @param int    $length Output length.
 * @return string
 */
function wnc_hkdf( $salt, $ikm, $info, $length ) {
	$prk = hash_hmac( 'sha256', $ikm, $salt, true );
	return substr( hash_hmac( 'sha256', $info . chr( 1 ), $prk, true ), 0, $length );
}

/**
 * aes128gcm body: salt, record size, key id, ciphertext.
 *
 * @param string $payload     UTF-8 payload.
 * @param string $user_public Subscriber public key, raw or base64url.
 * @param string $user_auth   Auth secret, raw or base64url.
 * @return string
 */
function wnc_webpush_encrypt( $payload, $user_public, $user_auth ) {
	$user_public = wnc_decode_key( $user_public, 65 );
	$user_auth   = wnc_decode_key( $user_auth, 16 );
	if ( '' === $user_public || "\x04" !== $user_public[0] || '' === $user_auth ) {
		return '';
	}
	if ( strlen( $payload ) > 3000 ) {
		$payload = substr( $payload, 0, 3000 );
	}

	$local = openssl_pkey_new(
		array(
			'private_key_type' => OPENSSL_KEYTYPE_EC,
			'curve_name'       => 'prime256v1',
		)
	);
	if ( ! $local ) {
		return '';
	}
	$local_pem = '';
	if ( ! openssl_pkey_export( $local, $local_pem ) ) {
		return '';
	}
	$local_public = wnc_raw_public_from_details( openssl_pkey_get_details( $local ) );
	$user_pem     = wnc_ec_public_pem_from_raw( $user_public );
	if ( '' === $local_public || '' === $user_pem ) {
		return '';
	}

	$shared = openssl_pkey_derive( $user_pem, $local_pem, 256 );
	if ( false === $shared || '' === $shared ) {
		return '';
	}
	if ( strlen( $shared ) > 32 ) {
		$shared = substr( $shared, -32 );
	}
	$shared = str_pad( $shared, 32, "\0", STR_PAD_LEFT );

	try {
		$salt = random_bytes( 16 );
	} catch ( Exception $exception ) {
		return '';
	}

	$ikm    = wnc_hkdf( $user_auth, $shared, "WebPush: info\0" . $user_public . $local_public, 32 );
	$cek    = wnc_hkdf( $salt, $ikm, "Content-Encoding: aes128gcm\0", 16 );
	$nonce  = wnc_hkdf( $salt, $ikm, "Content-Encoding: nonce\0", 12 );
	$padded = $payload . chr( 2 );
	$tag    = '';
	$cipher = openssl_encrypt( $padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16 );
	if ( false === $cipher || '' === $tag ) {
		return '';
	}

	return $salt . pack( 'N', 4096 ) . pack( 'C', strlen( $local_public ) ) . $local_public . $cipher . $tag;
}

/**
 * @param string $audience    Push service origin.
 * @param string $subject     mailto: contact.
 * @param string $private_pem VAPID private key PEM.
 * @return string Compact JWT, or empty.
 */
function wnc_vapid_jwt( $audience, $subject, $private_pem ) {
	$header = wnc_base64url_encode( json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ), JSON_UNESCAPED_SLASHES ) );
	$body   = wnc_base64url_encode(
		json_encode(
			array(
				'aud' => $audience,
				'exp' => time() + 43200,
				'sub' => $subject,
			),
			JSON_UNESCAPED_SLASHES
		)
	);
	if ( '' === $header || '' === $body ) {
		return '';
	}
	$signing = $header . '.' . $body;
	$der     = '';
	if ( ! openssl_sign( $signing, $der, $private_pem, OPENSSL_ALGO_SHA256 ) ) {
		return '';
	}
	$raw = wnc_ecdsa_der_to_raw( $der );
	if ( 64 !== strlen( $raw ) ) {
		return '';
	}
	return $signing . '.' . wnc_base64url_encode( $raw );
}

/**
 * DER ECDSA signature to the 64-byte JOSE form, with low-S.
 *
 * @param string $der DER signature.
 * @return string
 */
function wnc_ecdsa_der_to_raw( $der ) {
	$pos = 0;
	$len = strlen( $der );
	if ( $len < 8 || 0x30 !== ord( $der[ $pos++ ] ) ) {
		return '';
	}
	$seq_len = ord( $der[ $pos++ ] );
	if ( $seq_len & 0x80 ) {
		$nbytes = $seq_len & 0x7f;
		if ( $nbytes < 1 || $nbytes > 2 || $pos + $nbytes > $len ) {
			return '';
		}
		$pos += $nbytes;
	}
	if ( $pos >= $len || 0x02 !== ord( $der[ $pos++ ] ) ) {
		return '';
	}
	$rlen = ord( $der[ $pos++ ] );
	if ( $pos + $rlen > $len ) {
		return '';
	}
	$r    = substr( $der, $pos, $rlen );
	$pos += $rlen;
	if ( $pos >= $len || 0x02 !== ord( $der[ $pos++ ] ) ) {
		return '';
	}
	$slen = ord( $der[ $pos++ ] );
	if ( $pos + $slen > $len ) {
		return '';
	}
	$s = substr( $der, $pos, $slen );
	$r = wnc_ecdsa_part( $r );
	$s = wnc_ecdsa_part( $s );
	if ( '' === $r || '' === $s ) {
		return '';
	}
	return $r . wnc_ecdsa_low_s( $s );
}

/**
 * @param string $part Integer from a DER signature.
 * @return string 32-byte part, or empty.
 */
function wnc_ecdsa_part( $part ) {
	$part = ltrim( $part, "\x00" );
	if ( strlen( $part ) > 32 ) {
		return '';
	}
	return str_pad( $part, 32, "\x00", STR_PAD_LEFT );
}

/**
 * @param string $s 32-byte S value.
 * @return string
 */
function wnc_ecdsa_low_s( $s ) {
	$half = hex2bin( '7fffffff800000007fffffffffffffffde737d56d38bcf4279dce5617e3192a8' );
	if ( strcmp( $s, $half ) <= 0 ) {
		return $s;
	}
	$order  = hex2bin( 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551' );
	$out    = array();
	$borrow = 0;
	for ( $i = 31; $i >= 0; $i-- ) {
		$diff = ord( $order[ $i ] ) - ord( $s[ $i ] ) - $borrow;
		if ( $diff < 0 ) {
			$diff  += 256;
			$borrow = 1;
		} else {
			$borrow = 0;
		}
		$out[ $i ] = $diff;
	}
	$raw = '';
	for ( $i = 0; $i < 32; $i++ ) {
		$raw .= chr( $out[ $i ] );
	}
	return $raw;
}

/**
 * @return bool
 */
function wnc_rest_push_permission() {
	return current_user_can( 'manage_options' );
}

/**
 * @param WP_REST_Request $request JSON body with endpoint and keys.
 * @return array<string, mixed>|WP_Error
 */
function wnc_rest_push_subscribe( $request ) {
	$params   = $request->get_json_params();
	$endpoint = '';
	$p256dh   = '';
	$auth     = '';
	if ( is_array( $params ) ) {
		$endpoint = isset( $params['endpoint'] ) ? esc_url_raw( (string) $params['endpoint'] ) : '';
		if ( isset( $params['keys'] ) && is_array( $params['keys'] ) ) {
			$p256dh = isset( $params['keys']['p256dh'] ) ? (string) $params['keys']['p256dh'] : '';
			$auth   = isset( $params['keys']['auth'] ) ? (string) $params['keys']['auth'] : '';
		}
	}
	if ( 0 !== strpos( $endpoint, 'https://' ) ) {
		return new WP_Error( 'wnc_endpoint', __( 'Subscription endpoint must be https.', 'wp-notifications-center' ), array( 'status' => 400 ) );
	}

	$raw_public = wnc_decode_key( $p256dh, 65 );
	$raw_auth   = wnc_decode_key( $auth, 16 );
	if ( '' === $raw_public || "\x04" !== $raw_public[0] || '' === $raw_auth ) {
		return new WP_Error( 'wnc_keys', __( 'Subscription keys are invalid.', 'wp-notifications-center' ), array( 'status' => 400 ) );
	}
	$vapid = wnc_ensure_vapid_keys();
	if ( empty( $vapid['public'] ) || empty( $vapid['private_pem'] ) ) {
		return new WP_Error( 'wnc_vapid', __( 'VAPID keys are not available on this server.', 'wp-notifications-center' ), array( 'status' => 500 ) );
	}

	$user_id = get_current_user_id();
	$next    = array();
	foreach ( wnc_get_push_subscriptions( $user_id ) as $subscription ) {
		if ( isset( $subscription['endpoint'] ) && $subscription['endpoint'] === $endpoint ) {
			continue;
		}
		$next[] = $subscription;
	}
	$next[] = array(
		'endpoint' => $endpoint,
		'p256dh'   => wnc_base64url_encode( $raw_public ),
		'auth'     => wnc_base64url_encode( $raw_auth ),
		'created'  => time(),
	);
	if ( count( $next ) > 8 ) {
		$next = array_slice( $next, -8 );
	}
	update_user_meta( $user_id, 'wnc_push_subscriptions', $next );
	update_user_meta( $user_id, 'wnc_push_enabled', '1' );
	delete_user_meta( $user_id, 'wnc_push_last_error' );

	return array(
		'enabled'  => true,
		'endpoint' => $endpoint,
	);
}

/**
 * @param WP_REST_Request $request JSON body. all=true removes every subscription.
 * @return array<string, bool>
 */
function wnc_rest_push_unsubscribe( $request ) {
	$params   = $request->get_json_params();
	$all      = is_array( $params ) && ! empty( $params['all'] );
	$endpoint = ( is_array( $params ) && isset( $params['endpoint'] ) ) ? esc_url_raw( (string) $params['endpoint'] ) : '';
	$user_id  = get_current_user_id();

	if ( $all || '' === $endpoint ) {
		delete_user_meta( $user_id, 'wnc_push_subscriptions' );
		update_user_meta( $user_id, 'wnc_push_enabled', '0' );
		return array( 'enabled' => false );
	}

	wnc_remove_push_subscription( $endpoint );
	if ( ! wnc_get_push_subscriptions( $user_id ) ) {
		update_user_meta( $user_id, 'wnc_push_enabled', '0' );
	}
	return array( 'enabled' => wnc_push_enabled( $user_id ) );
}

/**
 * REST routes used by the settings screen.
 */
function wnc_register_push_routes() {
	register_rest_route(
		'wnc/v1',
		'/push/subscribe',
		array(
			'methods'             => 'POST',
			'callback'            => 'wnc_rest_push_subscribe',
			'permission_callback' => 'wnc_rest_push_permission',
		)
	);
	register_rest_route(
		'wnc/v1',
		'/push/unsubscribe',
		array(
			'methods'             => 'POST',
			'callback'            => 'wnc_rest_push_unsubscribe',
			'permission_callback' => 'wnc_rest_push_permission',
		)
	);
}
add_action( 'rest_api_init', 'wnc_register_push_routes' );

/**
 * Service worker script. Scope stays under /wp-admin/.
 */
function wnc_serve_service_worker() {
	$file = WNC_PATH . 'assets/js/sw.js';
	if ( ! is_readable( $file ) ) {
		status_header( 404 );
		exit;
	}
	status_header( 200 );
	header( 'Content-Type: application/javascript; charset=utf-8' );
	header( 'Service-Worker-Allowed: /wp-admin/' );
	header( 'Cache-Control: no-cache, must-revalidate' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Robots-Tag: noindex' );
	readfile( $file );
	exit;
}
add_action( 'wp_ajax_wnc_sw', 'wnc_serve_service_worker' );
add_action( 'wp_ajax_nopriv_wnc_sw', 'wnc_serve_service_worker' );
