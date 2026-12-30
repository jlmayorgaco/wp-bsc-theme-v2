<?php
/** Local BSC REST and MCP tests. No plugin activation or persistent pairing. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$_SERVER['HTTPS'] = 'on';
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
if ( ! defined( 'BSC\MCP\VERSION' ) ) {
	require dirname( __DIR__ ) . '/plugins/bsc-mcp/bsc-mcp.php';
}
$key = 'bsc_' . bin2hex( random_bytes( 32 ) );
$fingerprint = '';
add_filter( 'pre_option_bsc_mcp_report_fingerprint', static function () use ( &$fingerprint ) {
	return $fingerprint;
} );
$request = static function ( string $path, array $args = array(), ?string $token = null, array $headers = array(), ?string $method = null ) use ( $key ) {
	$rpc = 'mcp' === $path;
	$r = new WP_REST_Request( $method ?? ( $rpc ? 'POST' : 'GET' ), '/bsc-mcp/v1/' . $path );
	if ( '' !== $token ) {
		$r->set_header( 'authorization', 'Bearer ' . ( $token ?? $key ) );
	}
	foreach ( $headers as $header => $value ) {
		$r->set_header( $header, $value );
	}
	if ( $rpc ) {
		$r->set_header( 'content-type', 'application/json' );
		$r->set_body( wp_json_encode( $args ) );
	} else {
		$r->set_query_params( $args );
	}
	return rest_do_request( $r );
};
$passed = 0;
$check = static function ( $ok, $test ) use ( &$passed ) {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL $test\n" );
		exit( 1 );
	}
	++$passed;
};
$check( 401 === $request( 'status' )->get_status(), 'disabled by default' );
$fingerprint = hash( 'sha256', $key );
$check( 401 === $request( 'status', array(), '' )->get_status(), 'anonymous' );
$check( 401 === $request( 'status', array(), $fingerprint )->get_status(), 'public fingerprint cannot authenticate' );
$check( 401 === $request( 'mcp', array(), '' )->get_status(), 'anonymous MCP' );
$check( 403 === $request( 'status', array(), null, array( 'Origin' => 'https://example.org' ) )->get_status(), 'browser origin' );
$_SERVER['HTTPS'] = 'off';
$check( 403 === $request( 'status' )->get_status(), 'HTTP denied' );
$_SERVER['HTTPS'] = 'on';
foreach ( array( 'PATCH', 'POST', 'DELETE', 'PUT' ) as $verb ) {
	$check( 404 === $request( 'sales', array(), null, array(), $verb )->get_status(), "No $verb reports" );
}
$check( 400 === $request( 'sales', array( 'from' => '2024-02-30', 'to' => '2024-03-01' ) )->get_status(), 'invalid date' );
$check( 400 === $request( 'orders', array( 'from' => '2025-01-01', 'to' => '2025-06-01' ) )->get_status(), 'period cap' );
$check( 400 === $request( 'orders', array( 'from' => '2025-01-02', 'to' => '2025-01-01' ) )->get_status(), 'reversed' );
$check( 400 === $request( 'inventory', array( 'page' => '0' ) )->get_status(), 'invalid page' );
$check( 400 === $request( 'status', array( '_jsonp' => 'test' ) )->get_status(), 'unsupported controls' );
$check( 400 === $request( 'carts', array( 'email' => 'no' ) )->get_status(), 'unknown filters' );
$rpc = array( 'jsonrpc' => '2.0', 'id' => 0 );
$list = $request( 'mcp', $rpc + array( 'method' => 'tools/list' ) )->get_data()['result']->tools;
$check( 8 === count( $list ), 'tool count' );
$check( 400 === $request( 'reconciliation', array( 'from' => '2026-01-01', 'to' => '2026-01-01', 'page' => '751' ) )->get_status(), 'provider page bound' );
$check( 400 === $request( 'reconciliation', array( 'from' => '2026-01-01', 'to' => '2026-01-01', 'id' => 'sample' ) )->get_status(), 'no arbitrary provider lookup' );
$check( 400 === $request( 'funnel', array( 'from' => '2026-01-01', 'to' => '2026-01-31', 'query' => 'private' ) )->get_status(), 'no raw query filter' );
$check( 202 === $request( 'mcp', array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) )->get_status(), 'notification' );
$check( -32601 === $request( 'mcp', $rpc + array( 'method' => 'orders/update' ) )->get_data()['error']['code'], 'reject unknown method' );
$call = $rpc + array( 'method' => 'tools/call' );
$check( -32602 === $request( 'mcp', $call + array( 'params' => array( 'name' => 'bsc_delete' ) ) )->get_data()['error']['code'], 'unknown tool' );
$check( -32602 === $request( 'mcp', $call + array( 'params' => array( 'name' => 'bsc_status', 'arguments' => array( 1 ) ) ) )->get_data()['error']['code'], 'positional arguments' );
$meta = array(
	'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
	'io.modelcontextprotocol/clientInfo' => (object) array( 'name' => 'test', 'version' => '1' ),
	'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
);
$discover = $rpc + array( 'method' => 'server/discover', 'params' => array( '_meta' => $meta ) );
$headers = array( 'Mcp-Method' => 'server/discover', 'MCP-Protocol-Version' => '2026-07-28' );
$check( 200 === $request( 'mcp', $discover, null, $headers )->get_status(), 'discovery' );
$headers['Mcp-Method'] = 'other';
$check( -32020 === $request( 'mcp', $discover, null, $headers )->get_data()['error']['code'], 'header mismatch' );
$now = current_datetime();
$range = array( 'from' => $now->modify( '-30 days' )->format( 'Y-m-d' ), 'to' => $now->format( 'Y-m-d' ) );
foreach ( $list as $tool ) {
	$name = substr( $tool['name'], 4 );
	$check( $tool['annotations']['readOnlyHint'] && ! $tool['annotations']['destructiveHint'], "$name read only" );
	$args = $tool['inputSchema']['required'] ? $range : array();
	$response = $request( $name, $args );
	$check( 200 === $response->get_status(), "$name REST" );
	$data = $response->get_data();
	$params = array( 'name' => $tool['name'], 'arguments' => (object) $args );
	$result = $request( 'mcp', $call + array( 'params' => $params ) )->get_data()['result'];
	$check( ! $result->isError && isset( $result->structuredContent ), "$name MCP" );
	unset( $data['generated_at'], $result->structuredContent['generated_at'] );
	$check( $data === $result->structuredContent, "$name REST/MCP parity" );
	$privacy_sample = $data;
	if ( 'funnel' === $name && isset( $data['web']['shipping'] ) ) {
		// Only the exact numeric shipping breakdown is exempt. Never skip an address object.
		$shipping = $data['web']['shipping'];
		$check( is_array( $shipping ) && ! array_diff( array_keys( $shipping ), array( 'charged', 'zero' ) ), 'Only shipping fee groups' );
		foreach ( $shipping as $counts ) {
			$check( is_array( $counts ) && array_keys( $counts ) === array( 'created', 'paid', 'order_value', 'shipping_total' )
				&& 4 === count( array_filter( $counts, static fn( $value ) => is_int( $value ) || is_float( $value ) ) ), 'Only aggregate shipping counts and amounts' );
		}
		unset( $privacy_sample['web']['shipping'] );
	}
	$check( ! preg_match( '/"(email|billing|shipping|address|phone|customer_id|order_id|transaction_id|meta_data|token|notes)"\s*:/i', wp_json_encode( $privacy_sample ) ), "$name no customer fields" );
	if ( 'sales' === $name ) {
		$check( abs( $data['total']['gross'] - $data['total']['refunds'] - $data['total']['net'] ) < 0.01, 'sales net' );
		$check( isset( $data['ga4_delivery']['purchase']['no_client'] ) && array_sum( $data['ga4_delivery']['purchase'] ) === ( $data['channels']['web']['paid_orders'] ?? 0 ), 'GA4 coverage matches paid web orders' );
		$check( ! preg_match( '/client_id|session_id|consent_key|measurement_id/i', wp_json_encode( $data ) ), 'No Google identifiers exposed' );
		$check( array_sum( array_column( $data['channels'], 'paid_orders' ) ) === $data['total']['paid_orders'], 'channel totals' );
	} elseif ( 'funnel' === $name ) {
		$check( ! isset( $data['events']['purchase'] ) && ! isset( $data['search_days'] ), 'no raw searches or unverified purchases' );
		$check( array_sum( array_column( $data['daily'], 'view_item' ) ) === $data['events']['view_item'], 'consistent daily events' );
		$check( count( $data['items'] ) <= 50 && ! str_contains( wp_json_encode( $data ), '_wc_order_attribution' ), 'bounded and redacted' );
	} elseif ( 'inventory' === $name ) {
		$check( count( $data['items'] ) <= 50 && array_sum( $data['counts'] ) === $data['matched'], 'inventory cap' );
		$low = $request( 'inventory', array( 'state' => 'low', 'page' => '1' ) )->get_data();
		$check( $data['counts']['low'] === $low['matched'], 'filtered inventory' );
	} elseif ( 'orders' === $name ) {
		$check( array_sum( $data['statuses'] ) === $data['total'], 'order totals' );
	}
}
$budget = 'bsc_mcp_budget_' . substr( $fingerprint, 0, 12 ) . '_' . intdiv( time(), 60 );
set_transient( $budget, 60, 65 );
$check( 429 === $request( 'status' )->get_status(), 'budget' );
delete_transient( $budget );
$fingerprint = '';
$check( 401 === $request( 'inventory' )->get_status(), 'revoked even for a cached result' );
echo "$passed checks passed\n";
