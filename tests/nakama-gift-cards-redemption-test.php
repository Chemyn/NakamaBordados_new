<?php
declare(strict_types=1);

require __DIR__ . '/nakama-gift-cards-test-stubs.php';
gc_load_plugin();

/** Pedido con una fee de tarjeta por cada card_id => monto. */
function gc_order_with_fees( $order_id, array $fees, $status = 'pending' ) {
	$order = new GC_Fake_Order( $order_id, $status );
	$n = 100;
	foreach ( $fees as $card_id => $amount ) {
		$fee = new GC_Fake_Item( $order_id * 1000 + $n++ );
		$fee->total = - $amount;
		Nakama_GC_Checkout::tag_fee_item( $fee, Nakama_GC_Checkout::fee_id( $card_id ), (object) array( 'id' => Nakama_GC_Checkout::fee_id( $card_id ) ), $order );
		$order->items['fee'][] = $fee;
	}
	return $order;
}

/* -------------------------------------------------------------------------
 * Hooks
 * ----------------------------------------------------------------------- */
Nakama_GC_Checkout::init();
$fee_hooks = $gc_actions['woocommerce_cart_calculate_fees'] ?? array();
gc_assert_same( 99, $fee_hooks[0]['priority'] ?? null, 'Gift cards apply at priority 99, after Nakama discounts (20).' );
gc_assert_true( isset( $gc_actions['wp_ajax_nopriv_nakama_gc_apply'], $gc_actions['wp_ajax_nopriv_nakama_gc_remove'] ), 'Guests can apply and remove cards via AJAX.' );
$form_hooks = $gc_actions['woocommerce_before_checkout_form'] ?? array();
gc_assert_same( 12, $form_hooks[0]['priority'] ?? null, 'The redeem section renders after the discount-code form, as its own section.' );

/* -------------------------------------------------------------------------
 * Tope del monto aplicado
 * ----------------------------------------------------------------------- */
gc_assert_same( array( 7 => 450.0 ), Nakama_GC_Checkout::allocate( array( 7 => 500.0 ), 450.0 ), 'A card never covers more than what is left to pay.' );
gc_assert_same( array( 7 => 300.0 ), Nakama_GC_Checkout::allocate( array( 7 => 300.0 ), 450.0 ), 'A card applies its full balance when the order costs more.' );
gc_assert_same( array( 1 => 300.0, 2 => 150.0 ), Nakama_GC_Checkout::allocate( array( 1 => 300.0, 2 => 500.0, 3 => 1000.0 ), 450.0 ), 'Several cards fill the total in the order they were applied; extra cards add nothing.' );
gc_assert_same( array(), Nakama_GC_Checkout::allocate( array( 1 => 300.0 ), 0.0 ), 'Nothing applies to a zero total.' );
gc_assert_same( array( 1 => 0.1, 2 => 0.2 ), Nakama_GC_Checkout::allocate( array( 1 => 0.1, 2 => 0.25 ), 0.3 ), 'Allocation is rounded to cents.' );

// Total restante = productos con descuentos + envío + fees previos (descuentos negativos).
$cart = WC()->cart;
$cart->contents_total = 900.0;
$cart->shipping_total = 140.0;
$cart->add_fee( 'Descuento de fidelidad', -90.0 );
gc_assert_same( 950.0, Nakama_GC_Checkout::remaining_total( $cart ), 'The remaining total includes shipping and earlier discount fees.' );

// apply_fees: fee negativo no gravable por min(saldo, restante).
gc_reset();
list( $big_id, $big_code ) = gc_make_card( 2000 );
list( $small_id, $small_code ) = gc_make_card( 300 );
WC()->cart->items = array( array( 'product_id' => 10, 'data' => new GC_Fake_Product( 10 ) ) );
WC()->cart->contents_total = 500.0;
WC()->cart->shipping_total = 120.0;
gc_assert_same( true, Nakama_GC_Checkout::apply_code( $small_code )['success'], 'An active card can be applied.' );
gc_assert_same( true, Nakama_GC_Checkout::apply_code( strtolower( $big_code ) )['success'], 'A second card can be applied, typed in lowercase.' );
Nakama_GC_Checkout::apply_fees( WC()->cart );
$fees = WC()->cart->get_fees();
gc_assert_same( -300.0, $fees[ 'nakama-gc-' . $small_id ]->amount, 'The first card applies its whole $300 balance.' );
gc_assert_same( -320.0, $fees[ 'nakama-gc-' . $big_id ]->amount, 'The second card covers only the remaining $320 (shipping included).' );
gc_assert_same( false, $fees[ 'nakama-gc-' . $big_id ]->taxable, 'Gift card fees are not taxable.' );
gc_assert_same( 'Tarjeta de regalo ••••' . substr( $big_code, -4 ), $fees[ 'nakama-gc-' . $big_id ]->name, 'The fee label shows only the last four characters.' );
gc_assert_same( 0.0, WC()->cart->get_total(), 'The order total reaches exactly $0.' );
gc_assert_same( false, Nakama_GC_Checkout::cart_needs_payment( true, WC()->cart ), 'A $0 order covered by gift cards asks for no payment.' );
$session_dump = json_encode( WC()->session->values );
gc_assert_same( false, strpos( $session_dump, substr( str_replace( '-', '', $big_code ), 2 ) ), 'The WooCommerce session stores no plain code.' );

/* -------------------------------------------------------------------------
 * Reglas de aplicación
 * ----------------------------------------------------------------------- */
gc_reset();
WC()->cart->items = array( array( 'product_id' => 10, 'data' => new GC_Fake_Product( 10 ) ) );
$codes = array();
for ( $i = 0; $i < 4; $i++ ) {
	$codes[] = gc_make_card( 300 );
}
foreach ( array_slice( $codes, 0, 3 ) as $pair ) {
	Nakama_GC_Checkout::apply_code( $pair[1] );
}
gc_assert_same( 'duplicate', Nakama_GC_Checkout::apply_code( $codes[0][1] )['kind'], 'The same card cannot be applied twice.' );
$gc_transients = array();
gc_assert_same( 'max', Nakama_GC_Checkout::apply_code( $codes[3][1] )['kind'], 'At most 3 cards per order.' );
gc_assert_same( 3, count( Nakama_GC_Checkout::applied() ), 'The session keeps exactly three cards.' );
gc_assert_same( true, Nakama_GC_Checkout::remove_card( $codes[1][0] ), 'A card can be removed.' );
gc_assert_same( 2, count( Nakama_GC_Checkout::applied() ), 'Removing frees a slot.' );

// Prohibido si el carrito contiene tarjetas de regalo.
gc_reset();
list( $gift_id, $gift_code ) = gc_make_card( 500 );
WC()->cart->items = array( array( 'product_id' => 50, 'data' => new GC_Fake_Product( 51, array( '_nakama_gift_card' => 'yes' ), 50 ) ) );
gc_assert_same( 'gift_card_cart', Nakama_GC_Checkout::apply_code( $gift_code )['kind'], 'Gift cards cannot pay for other gift cards.' );
WC()->session->set( Nakama_GC_Checkout::SESSION_KEY, array( array( 'id' => $gift_id, 'hash' => Nakama_GC_Codes::hash( $gift_code ), 'last4' => 'XXXX' ) ) );
WC()->cart->contents_total = 500.0;
Nakama_GC_Checkout::apply_fees( WC()->cart );
gc_assert_same( array(), WC()->cart->get_fees(), 'A card already in the session stops applying once a gift card enters the cart.' );
gc_assert_same( array(), Nakama_GC_Checkout::applied(), 'The session is cleared.' );

// Estados que no se pueden canjear.
gc_reset();
WC()->cart->items = array();
list( , $inactive ) = gc_make_card( 0, 'inactive', 'physical' );
list( $disabled_id, $disabled ) = gc_make_card( 300 );
Nakama_GC_Repository::disable( $disabled_id );
list( $empty_id, $empty ) = gc_make_card( 300 );
Nakama_GC_Repository::debit( $empty_id, 300 );
gc_assert_same( 'inactive', Nakama_GC_Checkout::apply_code( $inactive )['kind'], 'Unsold physical cards cannot be redeemed.' );
gc_assert_same( 'disabled', Nakama_GC_Checkout::apply_code( $disabled )['kind'], 'Disabled cards cannot be redeemed.' );
gc_assert_same( 'depleted', $wpdb->card( $empty_id )['status'], 'A card spent to zero is marked depleted.' );
gc_assert_same( 'empty', Nakama_GC_Checkout::apply_code( $empty )['kind'], 'Depleted cards cannot be redeemed.' );
gc_assert_same( 'not_found', Nakama_GC_Checkout::apply_code( 'NK-ZZZZ-ZZZZ-ZZZZ' )['kind'], 'Unknown codes are rejected.' );

/* -------------------------------------------------------------------------
 * Límite de intentos: 5 cada 10 minutos por sesión e IP
 * ----------------------------------------------------------------------- */
gc_reset();
for ( $i = 0; $i < 5; $i++ ) {
	gc_assert_same( 'not_found', Nakama_GC_Checkout::apply_code( 'NK-AAAA-AAAA-AAA' . chr( 65 + $i ) )['kind'], 'Attempts 1-5 are evaluated.' );
}
gc_assert_same( 'rate_limited', Nakama_GC_Checkout::apply_code( 'NK-AAAA-AAAA-AAAF' )['kind'], 'The sixth attempt within 10 minutes is blocked.' );
WC()->session->customer_id = 'otra-sesion';
gc_assert_same( 'rate_limited', Nakama_GC_Checkout::apply_code( 'NK-AAAA-AAAA-AAAG' )['kind'], 'A new session from the same IP is still blocked.' );
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
gc_assert_same( 'not_found', Nakama_GC_Checkout::apply_code( 'NK-AAAA-AAAA-AAAH' )['kind'], 'A different session and IP get their own budget.' );
foreach ( $gc_transients as $key => $bucket ) {
	$gc_transients[ $key ]['start'] = time() - 601;
}
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
WC()->session->customer_id = 'session-1';
gc_assert_same( 'not_found', Nakama_GC_Checkout::apply_code( 'NK-AAAA-AAAA-AAAJ' )['kind'], 'The block lifts after the 10-minute window.' );

/* -------------------------------------------------------------------------
 * Descuento atómico y saldo insuficiente
 * ----------------------------------------------------------------------- */
gc_reset();
list( $card_id ) = gc_make_card( 500 );
$first  = gc_order_with_fees( 501, array( $card_id => 400.0 ) );
$second = gc_order_with_fees( 502, array( $card_id => 400.0 ) );
$done = Nakama_GC_Checkout::redeem_for_order( $first );
gc_assert_same( 400.0, $done[0]['amount'] ?? null, 'The first order debits $400.' );
gc_assert_same( '100.00', $wpdb->card( $card_id )['balance'], 'The balance drops to $100.' );
$message = '';
try {
	Nakama_GC_Checkout::redeem_for_order( $second );
} catch ( Exception $error ) {
	$message = $error->getMessage();
}
gc_assert_true( false !== strpos( $message, 'ya no tiene saldo suficiente' ), 'A second order spending the same balance stops the checkout with a message.' );
gc_assert_same( '100.00', $wpdb->card( $card_id )['balance'], 'The failed order debits nothing.' );
$debits = array_values( array_filter( $wpdb->queries, function ( $sql ) { return false !== strpos( $sql, 'balance = balance -' ); } ) );
gc_assert_true( false !== strpos( $debits[0], "AND status = 'active' AND balance >= 400.000000" ), 'The debit is one conditional UPDATE guarded by balance >= amount.' );
gc_assert_same( 1, count( $wpdb->tx( 'redeem' ) ), 'Only the successful debit is logged as redeem.' );
gc_assert_same( '400.00', $wpdb->tx( 'redeem' )[0]['amount'], 'The redeem log keeps the amount.' );
gc_assert_same( '100.00', $wpdb->tx( 'redeem' )[0]['balance_after'], 'The redeem log keeps the balance after.' );

// Dos tarjetas: si la segunda falla, la primera se revierte.
gc_reset();
list( $ok_id ) = gc_make_card( 300 );
list( $short_id ) = gc_make_card( 100 );
$order = gc_order_with_fees( 601, array( $ok_id => 300.0, $short_id => 150.0 ) );
WC()->session->set( Nakama_GC_Checkout::SESSION_KEY, array(
	array( 'id' => $ok_id, 'hash' => $wpdb->card( $ok_id )['code_hash'], 'last4' => $wpdb->card( $ok_id )['last4'] ),
	array( 'id' => $short_id, 'hash' => $wpdb->card( $short_id )['code_hash'], 'last4' => $wpdb->card( $short_id )['last4'] ),
) );
$threw = false;
try {
	Nakama_GC_Checkout::redeem_for_order( $order );
} catch ( Exception $error ) {
	$threw = true;
}
gc_assert_true( $threw, 'An insufficient second card stops the checkout.' );
gc_assert_same( '300.00', $wpdb->card( $ok_id )['balance'], 'The first card is credited back.' );
gc_assert_same( 'active', $wpdb->card( $ok_id )['status'], 'The first card is active again after the rollback.' );
gc_assert_same( '', $order->get_meta( Nakama_GC_Checkout::ORDER_REDEMPTIONS ), 'The order keeps no redemption record.' );
gc_assert_same( array( $ok_id ), array_column( Nakama_GC_Checkout::applied(), 'id' ), 'The failing card is removed from the session so the customer sees the new total.' );

/* -------------------------------------------------------------------------
 * Liberación idempotente
 * ----------------------------------------------------------------------- */
gc_reset();
list( $card_id ) = gc_make_card( 500 );
$order = gc_order_with_fees( 701, array( $card_id => 500.0 ) );
Nakama_GC_Checkout::redeem_for_order( $order );
gc_assert_same( 'depleted', $wpdb->card( $card_id )['status'], 'Spending the full balance depletes the card.' );
$order->status = 'cancelled';
gc_assert_same( 1, Nakama_GC_Checkout::release_for_order( $order ), 'Cancelling releases the balance.' );
gc_assert_same( '500.00', $wpdb->card( $card_id )['balance'], 'The balance returns.' );
gc_assert_same( 'active', $wpdb->card( $card_id )['status'], 'A released card becomes active again.' );
gc_assert_same( 0, Nakama_GC_Checkout::release_for_order( $order ), 'A second cancellation hook releases nothing.' );
$order->status = 'refunded';
gc_assert_same( 0, Nakama_GC_Checkout::release_for_order( 701 ), 'A later refund of the same order releases nothing.' );
gc_assert_same( '500.00', $wpdb->card( $card_id )['balance'], 'The balance is credited exactly once.' );
gc_assert_same( 1, count( $wpdb->tx( 'release' ) ), 'Exactly one release is logged.' );

// Un pedido cancelado que se paga después vuelve a descontar.
$order->status = 'processing';
gc_assert_same( 1, Nakama_GC_Checkout::maybe_reapply( 701, 'cancelled', 'processing', $order ), 'Paying a cancelled order charges the card again.' );
gc_assert_same( '0.00', $wpdb->card( $card_id )['balance'], 'The balance is debited again.' );
gc_assert_same( 0, Nakama_GC_Checkout::maybe_reapply( 701, 'cancelled', 'processing', $order ), 'The re-charge happens only once.' );

// Reintento de pago sobre el mismo pedido: no descuenta doble.
gc_reset();
list( $card_id, $code ) = gc_make_card( 500 );
$order = gc_order_with_fees( 801, array( $card_id => 400.0 ) );
Nakama_GC_Checkout::redeem_for_order( $order );
WC()->session->set( 'order_awaiting_payment', 801 );
gc_assert_same( array( $card_id => 400.0 ), Nakama_GC_Checkout::held_amounts(), 'The pending order holds $400.' );
$held_card = Nakama_GC_Repository::find( $card_id );
gc_assert_same( 500.0, Nakama_GC_Checkout::effective_balance( $held_card, Nakama_GC_Checkout::held_amounts() ), 'The customer still sees the full $500 while retrying their own order.' );
Nakama_GC_Checkout::redeem_for_order( $order ); // WooCommerce reutiliza el pedido pendiente.
gc_assert_same( '100.00', $wpdb->card( $card_id )['balance'], 'Retrying the same order does not debit twice.' );
gc_assert_same( 2, count( $wpdb->tx( 'redeem' ) ), 'Each attempt is logged.' );
gc_assert_same( 1, count( $wpdb->tx( 'release' ) ), 'The previous hold is released before the new debit.' );

// Pedido fallido: libera; si el cliente reintenta, vuelve a descontar.
$order->status = 'failed';
Nakama_GC_Checkout::release_for_order( $order );
gc_assert_same( '500.00', $wpdb->card( $card_id )['balance'], 'A failed payment returns the balance.' );
Nakama_GC_Checkout::redeem_for_order( $order );
gc_assert_same( '100.00', $wpdb->card( $card_id )['balance'], 'The retry after a failure debits again.' );
gc_assert_same( '', $order->get_meta( Nakama_GC_Checkout::ORDER_RELEASED ), 'A new redemption resets the released flag.' );

// Pedido normal sin tarjetas: get_meta devuelve '' y la pantalla del pedido
// en el admin no debe romperse (antes: TypeError que cortaba los artículos).
gc_reset();
$plain = new GC_Fake_Order( 9301, 'processing' );
gc_assert_same( array(), Nakama_GC_Checkout::redemptions( $plain ), 'An order without gift cards has no redemptions.' );
ob_start();
Nakama_GC_Checkout::render_admin_order( $plain );
gc_assert_same( '', ob_get_clean(), 'The admin order screen renders nothing (and does not crash) for orders without gift cards.' );
$plain->status = 'cancelled';
gc_assert_same( 0, Nakama_GC_Checkout::release_for_order( $plain ), 'Cancelling an order without gift cards releases nothing.' );
gc_assert_same( '', $plain->get_meta( Nakama_GC_Checkout::ORDER_RELEASED ), 'Cancelling an order without gift cards does not mark it as released.' );

echo "PHP Nakama Gift Cards redemption tests passed.\n";
