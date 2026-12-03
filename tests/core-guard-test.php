<?php
/**
 * Core guard test, plain PHP with WordPress stubs (no WordPress):
 *   php tests/core-guard-test.php
 *
 * Several Coinsnap plugins may each bundle the shared core; the newest copy runs, unless another
 * plugin used an older one first. coinsnap_core_usable() is false when the running copy is older
 * than 1.1.0, whose paid check cannot be trusted. Then this plugin must start no payment.
 *
 * coinsnap_core_active() and coinsnap_core_usable() are stubbed here (defined before the plugin
 * includes the core's bootstrap, which then leaves them alone), so the test can make the running
 * core unusable; inside a real WordPress the choice is fixed before a test could change it.
 * Core classes are not loaded: a recording autoloader notes every CoinsnapCore\ class asked for.
 *
 * Checks:
 * - including the main file uses no CoinsnapCore\ class and calls no coinsnap_core_*() function
 *   (the copy is chosen on plugins_loaded or later, after every plugin registered its copy);
 * - the bundled copy registers itself from vendor/coinsnap/coinsnap-core;
 * - with an unusable core, the donation REST handler answers "not configured" (503) and sends
 *   no POST .../invoices; the webhook permission refuses; activation uses no core class.
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t_pass']      = 0;
$GLOBALS['t_fail']      = 0;
$GLOBALS['t_usable']    = false;
$GLOBALS['t_core_fn']   = 0;       // calls of coinsnap_core_active() / coinsnap_core_usable()
$GLOBALS['t_classes']   = array(); // CoinsnapCore\ classes asked for
$GLOBALS['http_log']    = array(); // "METHOD url"
$GLOBALS['t_options']   = array();
$GLOBALS['t_actions']   = array();

function t( string $name, bool $ok ): void {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS[ $ok ? 't_pass' : 't_fail' ]++;
}

spl_autoload_register( function ( $class ) {
	if ( 0 === strncasecmp( $class, 'CoinsnapCore\\', 13 ) ) {
		$GLOBALS['t_classes'][] = $class;
	}
} );

// The core's functions, controlled by the test.
function coinsnap_core_active(): array {
	$GLOBALS['t_core_fn']++;
	return array( 'version' => $GLOBALS['t_usable'] ? '1.2.0' : '1.0.0', 'dir' => '/old/', 'url' => 'https://example.test/old/', 'legacy' => ! $GLOBALS['t_usable'] );
}
function coinsnap_core_usable(): bool {
	$GLOBALS['t_core_fn']++;
	return (bool) $GLOBALS['t_usable'];
}

// WordPress stubs.
function add_action( $hook, $cb = null, $priority = 10, ...$a ) { $GLOBALS['t_actions'][ $hook ][] = $cb; return true; }
function add_filter( ...$a ) { return true; }
function add_shortcode( ...$a ) {}
function register_activation_hook( $file, $cb ) { $GLOBALS['t_activation'] = $cb; }
function register_deactivation_hook( ...$a ) {}
function plugin_dir_url( $f ) { return 'https://example.test/wp-content/plugins/' . basename( dirname( $f ) ) . '/'; }
function plugin_dir_path( $f ) { return rtrim( dirname( $f ), '/' ) . '/'; }
function plugin_basename( $f ) { return basename( dirname( $f ) ) . '/' . basename( $f ); }
function is_admin() { return false; }
function did_action( $h ) { return 0; }
function __( $s, $d = null ) { return $s; }
function esc_html__( $s, $d = null ) { return $s; }
function current_user_can( $c ) { return true; }
function get_option( $k, $d = false ) { return $GLOBALS['t_options'][ $k ] ?? $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function register_post_type( ...$a ) {}
function register_post_meta( ...$a ) {}
function post_type_exists( $t ) { return true; }
function get_posts( $a ) { return array( 1 ); }
function flush_rewrite_rules( ...$a ) {}
function wp_remote_request( $url, $args = array() ) { $GLOBALS['http_log'][] = strtoupper( $args['method'] ?? 'GET' ) . ' ' . $url; return array(); }
function wp_remote_post( $url, $args = array() ) { $GLOBALS['http_log'][] = 'POST ' . $url; return array(); }
function wp_remote_get( $url, $args = array() ) { $GLOBALS['http_log'][] = 'GET ' . $url; return array(); }

class WP_REST_Request {
	private $headers = array();
	private $body    = '';
	public function __construct( $method = 'GET', $route = '' ) {}
	public function set_header( $k, $v ) { $this->headers[ strtolower( $k ) ] = $v; }
	public function get_header( $k ) { return $this->headers[ strtolower( $k ) ] ?? null; }
	public function set_body( $b ) { $this->body = $b; }
	public function get_body() { return $this->body; }
	public function get_json_params() { return json_decode( $this->body, true ); }
	public function get_param( $k ) { return null; }
}
class WP_REST_Response {
	public $data;
	public $status;
	public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function get_status() { return $this->status; }
	public function get_data() { return $this->data; }
}

// 1. Including the main file.
require dirname( __DIR__ ) . '/coinsnap-bitcoin-donation.php';

t( 'including the main file asks for no CoinsnapCore\\ class' . ( $GLOBALS['t_classes'] ? ' (asked: ' . implode( ', ', array_unique( $GLOBALS['t_classes'] ) ) . ')' : '' ), array() === $GLOBALS['t_classes'] );
t( 'including the main file calls no coinsnap_core_*() function (got ' . $GLOBALS['t_core_fn'] . ')', 0 === $GLOBALS['t_core_fn'] );
$registered = $GLOBALS['coinsnap_core_copies']['1.2.0'] ?? '';
t( 'the bundled core 1.2.0 registered itself from vendor/coinsnap/coinsnap-core', '' !== $registered && realpath( $registered ) === realpath( dirname( __DIR__ ) . '/vendor/coinsnap/coinsnap-core' ) );
t( 'the activation hook is registered at the top level', isset( $GLOBALS['t_activation'] ) && is_callable( $GLOBALS['t_activation'] ) );

// 2. Donation with an unusable core.
$GLOBALS['t_usable']  = false;
$GLOBALS['t_classes'] = array();
$GLOBALS['t_options']['coinsnap_bitcoin_donation_options'] = array( 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'test-store' );
t( 'coinsnap_bitcoin_donation_core_ok() is false when coinsnap_core_usable() is false', false === coinsnap_bitcoin_donation_core_ok() );

$req = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-donation/v1/payment/create' );
$req->set_header( 'Content-Type', 'application/json' );
$req->set_body( json_encode( array( 'amount' => 1000, 'currency' => 'SATS', 'message' => 'test', 'metadata' => array( 'donorName' => 'Test' ) ) ) );
$res  = ( new coinsnap_bitcoin_donation_Webhooks() )->create_payment( $req );
$data = $res instanceof WP_REST_Response ? (array) $res->get_data() : array();
t( 'unusable core: create_payment answers 503 (got ' . ( $res instanceof WP_REST_Response ? $res->get_status() : 'no response' ) . ')', $res instanceof WP_REST_Response && 503 === $res->get_status() );
t( 'unusable core: with the existing "not configured" message', false === ( $data['success'] ?? null ) && 'Payment gateway is not configured. Please contact the site administrator.' === ( $data['message'] ?? '' ) );
$invoice_posts = array_filter( $GLOBALS['http_log'], function ( $l ) { return 0 === strpos( $l, 'POST ' ) && false !== strpos( $l, '/invoices' ); } );
t( 'unusable core: no POST .../invoices was sent', array() === $invoice_posts );
t( 'unusable core: no CoinsnapCore\\ class was asked for' . ( $GLOBALS['t_classes'] ? ' (asked: ' . implode( ', ', array_unique( $GLOBALS['t_classes'] ) ) . ')' : '' ), array() === $GLOBALS['t_classes'] );

// 3. Webhook with an unusable core: refused, nothing marked paid.
$wh = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-donation/v1/webhook/coinsnap' );
$wh->set_body( json_encode( array( 'invoiceId' => 'inv1', 'type' => 'Settled' ) ) );
t( 'unusable core: the webhook permission refuses', false === coinsnap_bitcoin_donation_Webhooks::webhook_permission( 'coinsnap', $wh ) );
t( 'unusable core: apply_paid_invoice() marks nothing paid', false === coinsnap_bitcoin_donation_Webhooks::apply_paid_invoice( 'inv1', 'coinsnap' ) );
t( 'unusable core: the webhook checks ask for no CoinsnapCore\\ class', array() === $GLOBALS['t_classes'] );

// 4. Activation on an unusable core: no core class, the payment table is created later.
$GLOBALS['t_classes'] = array();
call_user_func( $GLOBALS['t_activation'] );
t( 'unusable core: activation asks for no CoinsnapCore\\ class' . ( $GLOBALS['t_classes'] ? ' (asked: ' . implode( ', ', array_unique( $GLOBALS['t_classes'] ) ) . ')' : '' ), array() === $GLOBALS['t_classes'] );
t( 'unusable core: activation leaves the payment table for a later request', '1' === (string) get_option( 'coinsnap_donation_table_pending' ) );

echo $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed\n";
exit( $GLOBALS['t_fail'] > 0 ? 1 : 0 );
