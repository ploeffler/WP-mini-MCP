<?php
/**
 * Plugin Name:       WP-mini-MCP
 * Description:       NUR FÜR TESTS. Meldet per Header X-FC-Token einen festen Benutzer an (REST, MCP-Adapter), wenn der Server den Authorization-Header verschluckt. Nie produktiv einsetzen.
 * Version:           0.1.0
 * Plugin URI:        https://github.com/ploeffler/wp-mini-mcp
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       wp-mini-mcp
 *
 * Konstanten (wp-config.php):
 *   WP_MINI_MCP_TOKEN_HASH        SHA-256-Hex (64 Zeichen) des Tokens. Ohne diese Konstante tut das Plugin nichts.
 *   WP_MINI_MCP_USER              Benutzername (Login) oder numerische ID des anzumeldenden Benutzers.
 *   WP_MINI_MCP_DISABLE           true schaltet das Plugin ab.
 *   WP_MINI_MCP_ALLOW_ADMIN       true erlaubt Benutzer mit manage_options (Standard: verweigert).
 *   WP_MINI_MCP_TRUST_PROXY_HTTPS true: X-Forwarded-Proto: https des Reverse-Proxys als HTTPS werten.
 *   WP_MINI_MCP_MAX_FAILS         Fehlversuche je IP vor Sperre (Standard 5).
 *   WP_MINI_MCP_LOCK_SECONDS      Sperrdauer in Sekunden (Standard 900).
 */

defined( 'ABSPATH' ) || exit;

define( 'WP_MINI_MCP_VERSION', '0.1.0' );
define( 'WP_MINI_MCP_FILE', __FILE__ );

final class WP_Mini_MCP {

	const HEADER_KEY = 'HTTP_X_FC_TOKEN';

	/** @var WP_Error|null Fehler, der über rest_authentication_errors ausgegeben wird. */
	private static $error = null;

	/** @var bool Verhindert Endlosschleifen durch get_user_by() & Co. */
	private static $running = false;

	public static function init() {
		add_filter( 'determine_current_user', array( __CLASS__, 'determine_current_user' ), 30 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'rest_authentication_errors' ), 5 );
	}

	/** Ist das Plugin scharf geschaltet? */
	public static function is_active() {
		if ( defined( 'WP_MINI_MCP_DISABLE' ) && WP_MINI_MCP_DISABLE ) {
			return false;
		}
		return self::configured_hash() !== '';
	}

	/** Liefert den Hash in Kleinbuchstaben oder '' wenn nicht/ungültig gesetzt. */
	public static function configured_hash() {
		if ( ! defined( 'WP_MINI_MCP_TOKEN_HASH' ) || ! is_string( WP_MINI_MCP_TOKEN_HASH ) ) {
			return '';
		}
		$hash = strtolower( trim( WP_MINI_MCP_TOKEN_HASH ) );
		return preg_match( '/^[0-9a-f]{64}$/', $hash ) ? $hash : '';
	}

	public static function is_https() {
		if ( function_exists( 'is_ssl' ) && is_ssl() ) {
			return true;
		}
		if ( defined( 'WP_MINI_MCP_TRUST_PROXY_HTTPS' ) && WP_MINI_MCP_TRUST_PROXY_HTTPS
			&& isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] )
			&& 'https' === strtolower( trim( explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] )[0] ) ) ) {
			return true;
		}
		return false;
	}

	private static function client_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
		return 'wpmm_f_' . substr( hash( 'sha256', $ip ), 0, 32 );
	}

	private static function max_fails() {
		return defined( 'WP_MINI_MCP_MAX_FAILS' ) ? max( 1, (int) WP_MINI_MCP_MAX_FAILS ) : 5;
	}

	private static function lock_seconds() {
		return defined( 'WP_MINI_MCP_LOCK_SECONDS' ) ? max( 1, (int) WP_MINI_MCP_LOCK_SECONDS ) : 900;
	}

	private static function fail( $code, $message, $status ) {
		self::$error = new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * @param int|false $user_id Bisher ermittelter Benutzer.
	 * @return int|false
	 */
	public static function determine_current_user( $user_id ) {
		if ( self::$running || ! self::is_active() || empty( $_SERVER[ self::HEADER_KEY ] ) ) {
			return $user_id;
		}
		self::$running = true;
		try {
			$token = trim( (string) $_SERVER[ self::HEADER_KEY ] );
			unset( $_SERVER[ self::HEADER_KEY ] ); // Token nicht weiter im Request herumreichen.

			if ( ! self::is_https() ) {
				self::fail( 'wp_mini_mcp_https_required', 'HTTPS erforderlich.', 403 );
				return $user_id;
			}

			$key   = self::client_key();
			$fails = (int) get_transient( $key );
			if ( $fails >= self::max_fails() ) {
				self::fail( 'wp_mini_mcp_throttled', 'Zu viele Fehlversuche. Später erneut versuchen.', 429 );
				return $user_id;
			}

			if ( '' === $token || ! hash_equals( self::configured_hash(), hash( 'sha256', $token ) ) ) {
				set_transient( $key, $fails + 1, self::lock_seconds() );
				self::fail( 'wp_mini_mcp_invalid_token', 'Ungültiges Token.', 401 );
				return $user_id;
			}

			$user = self::resolve_user();
			if ( ! $user ) {
				self::fail( 'wp_mini_mcp_no_user', 'Konfigurierter Benutzer nicht verfügbar.', 403 );
				return $user_id;
			}

			delete_transient( $key );
			return (int) $user->ID;
		} finally {
			self::$running = false;
		}
	}

	/** @return WP_User|null */
	private static function resolve_user() {
		if ( ! defined( 'WP_MINI_MCP_USER' ) || '' === (string) WP_MINI_MCP_USER ) {
			return null;
		}
		$ref  = WP_MINI_MCP_USER;
		$user = ( is_int( $ref ) || ctype_digit( (string) $ref ) )
			? get_user_by( 'id', (int) $ref )
			: get_user_by( 'login', (string) $ref );
		if ( ! $user || ! $user->exists() ) {
			return null;
		}
		$allow_admin = defined( 'WP_MINI_MCP_ALLOW_ADMIN' ) && WP_MINI_MCP_ALLOW_ADMIN;
		if ( ! $allow_admin && ( user_can( $user, 'manage_options' ) || is_super_admin( $user->ID ) ) ) {
			return null;
		}
		return $user;
	}

	/**
	 * @param WP_Error|null|true $result
	 * @return WP_Error|null|true
	 */
	public static function rest_authentication_errors( $result ) {
		return self::$error ? self::$error : $result;
	}

	/** Nur für Tests. */
	public static function reset() {
		self::$error   = null;
		self::$running = false;
	}
}

WP_Mini_MCP::init();

require_once __DIR__ . '/includes/class-updater.php';
WP_Mini_MCP_Updater::register();
