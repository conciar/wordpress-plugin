<?php
/**
 * Steps of tests/smoke.sh. "connect" stores a pretended account, "check" uses the plugin the way a
 * shop does, "gone" looks at what is left after uninstalling.
 */

use Conciar\Admin;
use Conciar\Plugin;
use Conciar\Vault;
use Conciar\Woo\Catalogue;
use Conciar\Woo\Outbox;
use Conciar\Woo\Payments;
use Conciar\Woo\Stock;

function same( $expected, $actual, $what ) {
	if ( $expected !== $actual ) {
		WP_CLI::error( "$what: expected " . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) );
	}
	WP_CLI::log( "ok  $what" );
}

if ( 'connect' === $args[0] ) {
	update_option( 'woocommerce_currency', 'EUR' );
	update_option( 'conciar_connected_at', time() - 60 );
	update_option( 'conciar_settings', array( 'owner' => 'conciar', 'orders' => 'yes' ) );
	update_option(
		'conciar_account',
		array(
			'organization'   => array( 'guid' => 'test-guid', 'name' => 'Test <Shop>', 'currency' => 'EUR' ),
			'connected_by'   => 'merchant@example.test',
			'packages'       => array( 'store', 'hotel', 'professional' ),
			'features'       => array( 'catalogue' => true, 'orders' => true, 'payments' => true ),
			'lead_forms'     => array( array( 'id' => 7, 'name' => 'Ask us' ) ),
			'sales_channels' => array(),
		)
	);
	Vault::save( array( 'client_id' => 'c', 'access' => 'token', 'refresh' => 'secret-refresh', 'expires' => time() + DAY_IN_SECONDS ) );
	same( false, strpos( wp_json_encode( get_option( 'conciar_tokens' ) ), 'secret-refresh' ), 'tokens are not stored readable' );
	return;
}

if ( 'gone' === $args[0] ) {
	global $wpdb;
	same( array(), $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'conciar%'" ), 'no options left' );
	same( null, $wpdb->get_var( "SHOW TABLES LIKE '%conciar_outbox'" ), 'no table left' );
	return;
}

$sent    = array();
$conciar = array( 'available' => 8, 'down' => false );
add_filter(
	'pre_http_request',
	static function ( $response, $request, $url ) use ( &$sent, &$conciar ) {
		if ( 0 !== strpos( $url, CONCIAR_API_URL ) ) {
			return $response;
		}
		if ( $conciar['down'] ) {
			return new WP_Error( 'down', 'No connection' );
		}
		$path = strtok( substr( $url, strlen( CONCIAR_API_URL . '/wordpress/v1/' ) ), '?' );
		if ( 'POST' === $request['method'] ) {
			$sent[ $path ][] = json_decode( $request['body'], true );
		}
		$item   = array( 'id' => 1, 'sku' => 'VASE', 'barcode' => null, 'name' => 'Vase', 'description' => 'Blue', 'digital' => false, 'weight_grams' => null, 'categories' => array( 'Home' ), 'image' => null, 'price' => 19.95, 'currency' => 'EUR', 'available' => $conciar['available'], 'out_of_stock' => false, 'variants' => array() );
		$tee    = array_merge( $item, array( 'id' => 2, 'sku' => 'TEE', 'name' => 'Tee', 'available' => null ) );
		$tee['variants'] = array( array( 'id' => 5, 'sku' => 'TEE-S', 'barcode' => null, 'options' => array( array( 'name' => 'Size', 'value' => 'S' ) ), 'price' => 10, 'currency' => 'EUR', 'available' => 3, 'out_of_stock' => false ) );
		$answer = array(
			'products' => array( 'products' => array( $item, $tee ), 'next' => null ),
			'stock'    => array( 'stock' => array( array( 'type' => 'product', 'id' => 1, 'available' => $conciar['available'] ) ), 'next' => time() . '.0', 'more' => false ),
			'orders'   => array( 'reference' => 'ORD-1', 'status' => 'paid' ),
		)[ $path ] ?? ( 0 === strpos( $path, 'payments' ) ? $conciar['payment'] : array() );
		return array( 'headers' => array(), 'body' => wp_json_encode( $answer ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);
add_filter( 'pre_wp_mail', '__return_false' );
wp_set_current_user( 1 );

$vase = static function () {
	wp_cache_flush();
	return wc_get_product( wc_get_product_id_by_sku( 'VASE' ) );
};

// Products from Conciar.
Catalogue::start();
$run = get_option( Catalogue::RUN );
Catalogue::pull( 0, $run['id'] );
same( 8, $vase()->get_stock_quantity(), 'product and stock arrive' );
same( '19.95', $vase()->get_price(), 'price arrives' );
same( 3, wc_get_product( wc_get_product_id_by_sku( 'TEE-S' ) )->get_stock_quantity(), 'variation arrives' );

// An order while Conciar can't be reached.
$conciar['down'] = true;
$order           = wc_create_order();
$order->add_product( $vase(), 2 );
$order->calculate_totals();
$order->payment_complete();
same( false, Outbox::flush(), 'order waits while Conciar is down' );
same( 6, $vase()->get_stock_quantity(), 'the shop counted the sale' );

// Conciar is back; it takes the order, then a sale at the till follows.
$conciar = array( 'available' => 6, 'down' => false );
same( true, Outbox::flush(), 'order is sent' );
same( array( 1, 2, 39.9 ), array( $sent['orders'][0]['lines'][0]['conciar_id'], $sent['orders'][0]['lines'][0]['stock_taken'], $sent['orders'][0]['lines'][0]['total'] ), 'order has the right line' );
Outbox::order( $order->get_id() );
Outbox::flush();
same( 1, count( $sent['orders'] ), 'an unchanged order is not sent again' );
$conciar['available'] = 4;
Stock::pull();
same( 4, $vase()->get_stock_quantity(), 'a sale at the till lowers the shop' );

// Paying through Conciar.
update_option( 'woocommerce_conciar_settings', array( 'enabled' => 'yes' ) );
WC()->payment_gateways()->init();
$gateway = WC()->payment_gateways()->payment_gateways()['conciar'];
same( true, $gateway->is_available(), 'customers can pay through Conciar' );
$checkout = static function () use ( &$conciar, $gateway ) {
	$order = wc_create_order();
	$item  = new WC_Order_Item_Fee();
	$item->set_props( array( 'name' => 'Work', 'amount' => 10, 'total' => 10, 'tax_status' => 'none' ) );
	$order->add_item( $item );
	$order->set_payment_method( $gateway );
	$order->calculate_totals( false );
	$order->save();
	$conciar['payment'] = array( 'id' => 'pay-' . $order->get_id(), 'external_id' => $order->get_id(), 'order_key' => $order->get_order_key(), 'state' => 'open', 'pending' => false, 'amount' => 10.0, 'currency' => 'EUR', 'payment_url' => 'https://pay.example.test/i/1', 'reference' => 'tr_1', 'method' => 'iDEAL', 'refunded' => 0 );
	same( 'https://pay.example.test/i/1', $gateway->process_payment( $order->get_id() )['redirect'], 'the customer goes to the payment page' );
	return $order->get_id();
};
$first  = $checkout();
$second = $checkout();
same( array( true, true ), array( as_has_scheduled_action( Payments::CHECK, array( $first, 0 ), Payments::GROUP ), as_has_scheduled_action( Payments::CHECK, array( $second, 0 ), Payments::GROUP ) ), 'every unpaid order is looked at again' );
Payments::check( $second, 0 );
same( array( 'pending', true ), array( wc_get_order( $second )->get_status(), as_has_scheduled_action( Payments::CHECK, array( $second, 1 ), Payments::GROUP ) ), 'an open payment is looked at later' );
$conciar['payment']['state'] = 'paid';
Payments::sync( $first );
same( 'pending', wc_get_order( $first )->get_status(), 'the payment of one order does not pay another' );
Payments::check( $second, 1 );
Payments::sync( $second );
$paid = wc_get_order( $second );
same( array( true, 'tr_1' ), array( $paid->is_paid(), $paid->get_transaction_id() ), 'a paid order is paid' );
same( 1, count( array_filter( wc_get_order_notes( array( 'order_id' => $second ) ), static fn ( $note ) => false !== strpos( $note->content, 'iDEAL' ) ) ), 'and only once' );

$conciar['down'] = true;
same( true, is_wp_error( $gateway->process_refund( $second, 4 ) ), 'a refund without an answer fails' );
$conciar['down'] = false;
same( true, $gateway->process_refund( $second, 4 ), 'and can be tried again' );
same( true, $gateway->process_refund( $second, 6 ), 'the rest is refunded' );
same( array( 4, 10 ), array_column( $sent[ "payments/pay-$second/refund" ], 'total' ), 'refunds are sent as totals' );

$third = $checkout();
$conciar['payment'] = array_merge( $conciar['payment'], array( 'state' => 'paid', 'amount' => 5.0 ) );
Payments::sync( $third );
same( 'on-hold', wc_get_order( $third )->get_status(), 'another amount than the order waits for the merchant' );

// Someone corrects the stock by hand.
$product = $vase();
$product->set_stock_quantity( 9 );
$product->save();
$conciar['available'] = 9;
Outbox::flush();
same( 5, $sent['stock'][0]['adjustments'][0]['delta'], 'a manual change is sent as a difference' );

// The pages.
ob_start();
Admin::page();
$page = ob_get_clean();
same( true, false !== strpos( $page, 'Test &lt;Shop&gt;' ), 'admin page shows the business, escaped' );
$html = do_shortcode( '[conciar type="hotel"]' );
same( true, false !== strpos( $html, 'data-widget-type="hotel-booking"' ) && false !== strpos( $html, 'data-guid="test-guid"' ), 'shortcode shows the booking' );
same( true, false !== strpos( do_blocks( '<!-- wp:conciar/widget {"type":"form","form":"7"} /-->' ), 'data-lead-form-id="7"' ), 'block shows the lead form' );
wp_set_current_user( 0 );
same( '', do_shortcode( '[conciar type="studio"]' ), 'visitors see nothing without the package' );
