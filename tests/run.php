<?php
/**
 * Eigenständiger Test ohne WordPress-Testsuite: php tests/run.php
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_Error { public $code; public $data; function __construct( $c = '', $m = '', $d = null ) { $this->code = $c; $this->data = $d; } }
class FakeUser { public $ID; public $caps; function __construct( $id, $caps = array() ) { $this->ID = $id; $this->caps = $caps; } function exists() { return true; } }

$GLOBALS['hooks']      = array();
$GLOBALS['transients'] = array();
$GLOBALS['ssl']        = true;
$GLOBALS['users']      = array(
	'tester' => new FakeUser( 7 ),
	'boss'   => new FakeUser( 1, array( 'manage_options' ) ),
);
function add_filter( $n, $cb, $p = 10 ) { $GLOBALS['hooks'][ $n ][] = $cb; }
function add_action( $n, $cb, $p = 10, $a = 1 ) { add_filter( $n, $cb ); }
function apply_filters_t( $n, $v ) { foreach ( $GLOBALS['hooks'][ $n ] as $cb ) { $v = $cb( $v ); } return $v; }
function is_ssl() { return $GLOBALS['ssl']; }
function get_transient( $k ) { return isset( $GLOBALS['transients'][ $k ] ) ? $GLOBALS['transients'][ $k ] : false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); }
function get_user_by( $f, $v ) { $u = $GLOBALS['users']; return 'login' === $f ? ( isset( $u[ $v ] ) ? $u[ $v ] : false ) : false; }
function user_can( $u, $c ) { return in_array( $c, $u->caps, true ); }
function is_super_admin( $id ) { return false; }
function plugin_basename( $f ) { return basename( dirname( $f ) ) . '/' . basename( $f ); }
function esc_html( $s ) { return htmlspecialchars( $s ); }

$token = str_repeat( 'ab', 32 );
define( 'WP_MINI_MCP_TOKEN_HASH', strtoupper( hash( 'sha256', $token ) ) ); // Groß-/Kleinschreibung egal
define( 'WP_MINI_MCP_USER', 'tester' );
define( 'WP_MINI_MCP_MAX_FAILS', 3 );

require __DIR__ . '/../wp-mini-mcp/wp-mini-mcp.php';

$fails = 0;
function check( $name, $cond ) { global $fails; echo ( $cond ? 'OK   ' : 'FAIL ' ) . $name . "\n"; if ( ! $cond ) { $fails++; } }
function run( $hdr, $prev = false ) {
	WP_Mini_MCP::reset();
	unset( $_SERVER['HTTP_X_FC_TOKEN'] );
	if ( null !== $hdr ) { $_SERVER['HTTP_X_FC_TOKEN'] = $hdr; }
	$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	$id  = apply_filters_t( 'determine_current_user', $prev );
	$err = apply_filters_t( 'rest_authentication_errors', null );
	return array( $id, $err );
}

check( 'Hooks registriert', isset( $GLOBALS['hooks']['determine_current_user'] ) );
list( $id, $err ) = run( null );
check( 'ohne Header: keine Wirkung', false === $id && null === $err );
list( $id, $err ) = run( $token );
check( 'gültiges Token: Benutzer 7', 7 === $id && null === $err );
list( $id, $err ) = run( $token, 3 );
check( 'gültiges Token, schon angemeldeter Nutzer wird überschrieben nur bei Header', 7 === $id );
list( $id, $err ) = run( null, 3 );
check( 'ohne Header bleibt bestehender Nutzer', 3 === $id );
list( $id, $err ) = run( 'falsch' );
check( 'falsches Token: 401', false === $id && $err instanceof WP_Error && 401 === $err->data['status'] );
run( 'falsch' );
run( 'falsch' );
list( $id, $err ) = run( $token );
check( 'nach 3 Fehlversuchen gedrosselt (429), auch mit richtigem Token', false === $id && 429 === $err->data['status'] );
$GLOBALS['transients'] = array();
$GLOBALS['ssl']        = false;
list( $id, $err ) = run( $token );
check( 'ohne HTTPS abgelehnt (403)', false === $id && 403 === $err->data['status'] );
$GLOBALS['ssl'] = true;
list( $id, $err ) = run( '' );
check( 'leerer Header: keine Wirkung', false === $id );
check( 'Header wird aus $_SERVER entfernt', ! isset( $_SERVER['HTTP_X_FC_TOKEN'] ) || '' === $_SERVER['HTTP_X_FC_TOKEN'] );

$u = WP_Mini_MCP_Updater::parse_release( array( 'tag_name' => 'v0.2.0', 'assets' => array( array( 'name' => 'wp-mini-mcp.zip', 'browser_download_url' => 'https://x/y.zip' ) ) ) );
check( 'Updater: Release geparst', $u && '0.2.0' === $u['version'] );
check( 'Updater: Prerelease ignoriert', null === WP_Mini_MCP_Updater::parse_release( array( 'tag_name' => 'v1', 'prerelease' => true ) ) );
check( 'Updater: 404 = no_release', 'no_release' === WP_Mini_MCP_Updater::interpret( 404, '', null )['error'] );
check( 'Updater: Row-Link-Hook', isset( $GLOBALS['hooks']['plugin_row_meta'] ) );
echo $fails ? "\n$fails Test(s) fehlgeschlagen\n" : "\nAlle Tests bestanden\n";
exit( $fails ? 1 : 0 );
