<?php
/**
 * Webhook registration on a new store and refusals shown to the admin, run inside a WordPress with
 * the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-donation/tests/webhook-refusal-test.php
 *
 * Coinsnap answers the webhook list of a store without webhooks with 400 "No webhooks found." and
 * refuses webhook URLs that are not HTTPS, not reachable, or over the store's webhook limit.
 * - A new store gets its webhook when an admin opens wp-admin.
 * - A refusal is shown in wp-admin with the server's reason (plain text, at most 200 characters)
 *   and logged; it disappears once the webhook is registered.
 * Settings come from a pre_option filter and the API is faked with pre_http_request, so nothing
 * leaves the site. It rewrites this plugin's webhook option: never run it on a real site.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['t_fail']   = 0;
$GLOBALS['t_calls']  = array();
$GLOBALS['t_hooks']  = array();
$GLOBALS['t_create'] = null; // null = accept; array( code, body ) = refuse
function t_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['t_fail'] += $cond ? 0 : 1;
}
function t_resp( $code, $body ) {
	return array(
		'response' => array( 'code' => $code, 'message' => '' ),
		'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
		'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
		'cookies'  => array(),
	);
}

$core = coinsnap_bitcoin_donation_get_core();
add_filter( 'pre_option_' . $core->option_key(), function () {
	return array( 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'SECRETKEY123', 'coinsnap_store_id' => 'test-store', 'coinsnap_api_base' => 'https://coinsnap.test' );
} );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( 0 !== strpos( $url, 'https://coinsnap.test/' ) ) {
		return new WP_Error( 'test', 'Blocked by test: ' . $url );
	}
	$method               = strtoupper( $args['method'] ?? 'GET' );
	$GLOBALS['t_calls'][] = $method . ' ' . $url;
	if ( preg_match( '#/webhooks$#', $url ) && 'GET' === $method ) {
		return $GLOBALS['t_hooks'] ? t_resp( 200, $GLOBALS['t_hooks'] ) : t_resp( 400, array( 'message' => 'No webhooks found.' ) );
	}
	if ( preg_match( '#/webhooks$#', $url ) && 'POST' === $method ) {
		if ( null !== $GLOBALS['t_create'] ) {
			return t_resp( $GLOBALS['t_create'][0], $GLOBALS['t_create'][1] );
		}
		$body                 = json_decode( $args['body'], true );
		$GLOBALS['t_hooks'][] = array( 'id' => '7', 'url' => $body['url'], 'events' => array( 'New' ) );
		return t_resp( 200, array( 'id' => '7', 'secret' => 'NEWSECRET', 'url' => $body['url'], 'events' => array( 'New' ) ) );
	}
	return t_resp( 200, array( 'storeId' => 'test-store', 'name' => 'Store' ) );
}, 99, 3 );

$plugin = new coinsnap_bitcoin_donation();
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins[0]->ID );
$before_hook  = get_option( $core->webhook_key() );
$before_error = get_option( 'coinsnap_donation_webhook_error' );
update_option( 'coinsnap_donation_webhook_rotated', '2026-11' );
$transient = 'coinsnap_donation_wh_' . md5( 'coinsnap' . 'test-store' );

function t_admin_page( $plugin, $transient ) {
	delete_transient( $transient );
	$GLOBALS['t_calls'] = array();
	ob_start();
	$plugin->maybe_register_webhooks();
	return (string) ob_get_clean();
}
function t_created() {
	return count( array_filter( $GLOBALS['t_calls'], function ( $c ) {
		return 0 === strpos( $c, 'POST ' ) && '/webhooks' === substr( $c, -9 );
	} ) );
}

// 1. A new store (no stored webhook, the list would answer 400): the webhook is registered.
delete_option( $core->webhook_key() );
delete_option( 'coinsnap_donation_webhook_error' );
$out    = t_admin_page( $plugin, $transient );
$stored = get_option( $core->webhook_key() );
t_ok( 'new store: one webhook is created', 1 === t_created() );
t_ok( 'new store: id and secret are stored', '7' === ( $stored['coinsnap']['id'] ?? '' ) && 'NEWSECRET' === ( $stored['coinsnap']['secret'] ?? '' ) );
t_ok( 'new store: no error notice', '' === $out );

// 2. The stored webhook is gone from the store (list answers 400 "No webhooks found."): registered again.
$GLOBALS['t_hooks'] = array();
$out                = t_admin_page( $plugin, $transient );
t_ok( 'stored webhook missing on an empty store: a new one is created', 1 === t_created() );

// 3. Refusals: nothing stored, the admin sees why, the log gets it.
$cases = array(
	'not HTTPS'     => array( array( 400, array( 'message' => 'Webhook URL must be a valid HTTPS URL.', 'field' => 'url' ) ), 'HTTP 400: Webhook URL must be a valid HTTPS URL.' ),
	'webhook limit' => array( array( 403, array( 'message' => 'This store has reached its webhook limit. Please contact support to raise it.' ) ), 'HTTP 403: This store has reached its webhook limit. Please contact support to raise it.' ),
	'no message'    => array( array( 500, '<html>SECRETKEY123</html>' ), 'HTTP 500' ),
);
foreach ( $cases as $name => $case ) {
	delete_option( $core->webhook_key() );
	$GLOBALS['t_hooks']  = array();
	$GLOBALS['t_create'] = $case[0];
	$out                 = t_admin_page( $plugin, $transient );
	t_ok( "$name: nothing is stored", empty( get_option( $core->webhook_key() )['coinsnap']['secret'] ) );
	t_ok( "$name: the notice gives the reason", false !== strpos( $out, esc_html( $case[1] ) ) && false !== strpos( $out, 'notice-error' ) );
	t_ok( "$name: the notice has no API key", false === strpos( $out, 'SECRETKEY123' ) );
}
$GLOBALS['t_create'] = array( 400, array( 'message' => '<script>alert(1)</script><b>Bad</b> ' . str_repeat( 'x', 400 ) ) );
$out                 = t_admin_page( $plugin, $transient );
t_ok( 'HTML in the reason is removed', false === strpos( $out, '<script' ) && false === strpos( $out, '<b>' ) );
t_ok( 'the reason is capped at 200 characters', strlen( (string) get_option( 'coinsnap_donation_webhook_error' ) ) <= 210 );
t_ok( 'an unreachable server gives a fixed text', '' !== coinsnap_bitcoin_donation_webhook_refusal( array( 'error' => true, 'message' => 'Webhook creation error' ) ) && false === strpos( coinsnap_bitcoin_donation_webhook_refusal( array( 'error' => true ) ), 'HTTP' ) );

// 4. Once the webhook is registered the notice is gone.
$GLOBALS['t_create'] = null;
$out                 = t_admin_page( $plugin, $transient );
t_ok( 'after a successful registration the notice is gone', '' === $out && false === get_option( 'coinsnap_donation_webhook_error' ) );

delete_transient( $transient );
if ( false === $before_hook ) {
	delete_option( $core->webhook_key() );
} else {
	update_option( $core->webhook_key(), $before_hook );
}
if ( false === $before_error ) {
	delete_option( 'coinsnap_donation_webhook_error' );
} else {
	update_option( 'coinsnap_donation_webhook_error', $before_error, false );
}
echo $GLOBALS['t_fail'] ? "\n" . $GLOBALS['t_fail'] . " failed\n" : "\nall passed\n";
exit( $GLOBALS['t_fail'] ? 1 : 0 );
