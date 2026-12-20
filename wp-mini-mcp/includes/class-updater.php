<?php
/**
 * Update-Suche per GitHub-Release (Link "Nach Updates suchen" in der Plugin-Liste).
 * Angelehnt an den GitHubUpdater des FactChecker-Plugins.
 *
 * @package WP_Mini_MCP
 */

defined( 'ABSPATH' ) || exit;

final class WP_Mini_MCP_Updater {

	const REPO      = 'ploeffler/wp-mini-mcp';
	const ASSET     = 'wp-mini-mcp.zip';
	const SLUG      = 'wp-mini-mcp';
	const CACHE     = 'wpmm_latest_release';
	const DEBOUNCE  = 'wpmm_update_check_last';
	const ACTION    = 'wpmm_check_update';
	const RESULT    = 'wpmm_update_result_';

	public static function register() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	private static function basename() {
		return plugin_basename( WP_MINI_MCP_FILE );
	}

	/** @return array<string,string>|null */
	public static function latest_release() {
		$cached = get_site_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached ? $cached : null;
		}
		$result = self::fetch();
		set_site_transient( self::CACHE, $result['release'] ? $result['release'] : array(), ( $result['release'] || 'no_release' === $result['error'] ) ? 6 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $result['release'];
	}

	private static function fetch() {
		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WP-mini-MCP-Updater',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'release' => null, 'error' => 'unreachable' );
		}
		return self::interpret(
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ),
			json_decode( (string) wp_remote_retrieve_body( $response ), true )
		);
	}

	public static function interpret( $code, $remaining, $data ) {
		if ( 429 === $code || ( 403 === $code && '0' === $remaining ) ) {
			return array( 'release' => null, 'error' => 'rate_limit' );
		}
		if ( 404 === $code ) {
			return array( 'release' => null, 'error' => 'no_release' );
		}
		if ( 200 !== $code ) {
			return array( 'release' => null, 'error' => 'unreachable' );
		}
		$release = self::parse_release( $data );
		return array( 'release' => $release, 'error' => $release ? '' : 'no_release' );
	}

	public static function parse_release( $data ) {
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}
		foreach ( (array) ( isset( $data['assets'] ) ? $data['assets'] : array() ) as $asset ) {
			if ( is_array( $asset ) && isset( $asset['name'] ) && self::ASSET === $asset['name'] && ! empty( $asset['browser_download_url'] ) ) {
				return array(
					'version'   => ltrim( (string) $data['tag_name'], 'vV' ),
					'package'   => (string) $asset['browser_download_url'],
					'url'       => isset( $data['html_url'] ) ? (string) $data['html_url'] : 'https://github.com/' . self::REPO,
					'notes'     => isset( $data['body'] ) ? (string) $data['body'] : '',
					'published' => isset( $data['published_at'] ) ? (string) $data['published_at'] : '',
				);
			}
		}
		return null;
	}

	public static function check_now() {
		$last = (int) get_site_transient( self::DEBOUNCE );
		if ( $last && time() - $last < MINUTE_IN_SECONDS ) {
			return array( 'status' => 'wait' );
		}
		set_site_transient( self::DEBOUNCE, time(), MINUTE_IN_SECONDS );
		delete_site_transient( self::CACHE );
		delete_site_transient( 'update_plugins' );
		$result = self::fetch();
		set_site_transient( self::CACHE, $result['release'] ? $result['release'] : array(), ( $result['release'] || 'no_release' === $result['error'] ) ? 6 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		if ( $result['error'] ) {
			return array( 'status' => 'error', 'error' => $result['error'] );
		}
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
		$version = $result['release']['version'];
		return array(
			'status'  => version_compare( $version, WP_MINI_MCP_VERSION, '>' ) ? 'available' : 'current',
			'version' => $version,
		);
	}

	public static function row_meta( $links, $file ) {
		if ( self::basename() !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}
		$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION ) ) . '">Nach Updates suchen</a>';
		return $links;
	}

	public static function handle_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Keine Berechtigung zum Aktualisieren von Plugins.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		set_site_transient( self::RESULT . get_current_user_id(), self::check_now(), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) );
		exit;
	}

	public static function render_notice() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$key    = self::RESULT . get_current_user_id();
		$result = get_site_transient( $key );
		if ( ! is_array( $result ) || empty( $result['status'] ) ) {
			return;
		}
		delete_site_transient( $key );
		list( $class, $text ) = self::notice_text( $result );
		echo '<div class="notice notice-' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	public static function notice_text( array $result ) {
		$version = isset( $result['version'] ) ? (string) $result['version'] : '';
		switch ( $result['status'] ) {
			case 'available':
				return array( 'warning', sprintf( 'WP-mini-MCP: Version %s ist verfügbar. Du kannst sie in der Plugin-Liste aktualisieren.', $version ) );
			case 'current':
				return array( 'success', sprintf( 'WP-mini-MCP ist aktuell (Version %s).', $version ) );
			case 'wait':
				return array( 'info', 'Bitte einen Moment warten, bevor erneut geprüft wird.' );
		}
		$messages = array(
			'rate_limit' => 'GitHub-Limit erreicht, bitte später erneut versuchen.',
			'no_release' => 'Kein passendes Release gefunden.',
		);
		$error = isset( $result['error'] ) ? $result['error'] : '';
		return array( 'error', isset( $messages[ $error ] ) ? $messages[ $error ] : 'GitHub ist nicht erreichbar.' );
	}

	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}
		$release = self::latest_release();
		$item    = (object) array(
			'id'          => 'github.com/' . self::REPO,
			'slug'        => self::SLUG,
			'plugin'      => self::basename(),
			'new_version' => $release ? $release['version'] : WP_MINI_MCP_VERSION,
			'url'         => $release ? $release['url'] : 'https://github.com/' . self::REPO,
			'package'     => $release ? $release['package'] : '',
		);
		if ( $release && version_compare( $release['version'], WP_MINI_MCP_VERSION, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
		} else {
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$release = self::latest_release();
		return (object) array(
			'name'          => 'WP-mini-MCP',
			'slug'          => self::SLUG,
			'version'       => $release ? $release['version'] : WP_MINI_MCP_VERSION,
			'author'        => 'ploeffler',
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => $release ? $release['package'] : '',
			'last_updated'  => $release ? $release['published'] : '',
			'sections'      => array(
				'description' => 'Nur für Tests. Nie produktiv einsetzen.',
				'changelog'   => $release ? nl2br( esc_html( $release['notes'] ) ) : '',
			),
		);
	}

	public static function clear_cache() {
		delete_site_transient( self::CACHE );
	}
}
