<?php
declare(strict_types=1);

require __DIR__ . '/nakama-gift-cards-test-stubs.php';
gc_load_plugin();

/** Pedido con una línea de tarjeta de regalo ($amount x $qty) y una prenda normal. */
function gc_gift_order( $order_id, $status, $amount = 500.0, $qty = 2, array $meta = array() ) {
	$order = new GC_Fake_Order( $order_id, $status );
	$order->meta = $meta;
	$gift = new GC_Fake_Item( $order_id * 10 + 1, $qty, array(
		'_nakama_gift_card' => 'yes',
		'_nakama_gc_amount' => $amount,
	) );
	$gift->subtotal = $amount * $qty;
	$shirt = new GC_Fake_Item( $order_id * 10 + 2, 1 );
	$shirt->product = new GC_Fake_Product( 10 );
	$shirt->subtotal = 450.0;
	$order->items['line_item'] = array( $gift, $shirt );
	return $order;
}

Nakama_GC_Issuance::init();
gc_assert_true( isset( $gc_actions['woocommerce_order_status_processing'], $gc_actions['woocommerce_order_status_completed'] ), 'Issuance listens to processing and completed.' );
gc_assert_same( false, isset( $gc_actions['woocommerce_order_status_on-hold'] ), 'On-hold orders (bank transfer) never issue cards.' );

/* -------------------------------------------------------------------------
 * Validación de datos del destinatario
 * ----------------------------------------------------------------------- */
gc_assert_same( array(), Nakama_GC_Purchase::validation_errors( array( 'delivery' => 'self', 'name' => '', 'email' => '', 'message' => '' ) ), '"Enviármela a mí" needs no extra data.' );
$errors = Nakama_GC_Purchase::validation_errors( array( 'delivery' => 'other', 'name' => '', 'email' => 'no-es-correo', 'message' => str_repeat( 'á', 201 ) ) );
gc_assert_same( array( 'nakama_gc_recipient_name', 'nakama_gc_recipient_email', 'nakama_gc_message' ), array_keys( $errors ), 'Sending to someone else requires a name, a valid email and a message of at most 200 characters.' );
gc_assert_same( array(), Nakama_GC_Purchase::validation_errors( array( 'delivery' => 'other', 'name' => 'Luis', 'email' => 'luis@example.test', 'message' => str_repeat( 'ñ', 200 ) ) ), 'Exactly 200 multibyte characters are accepted.' );

/* -------------------------------------------------------------------------
 * Pedido en espera: no emite
 * ----------------------------------------------------------------------- */
$order = gc_gift_order( 900, 'on-hold' );
gc_assert_same( array(), Nakama_GC_Issuance::issue_for_order( $order ), 'An on-hold order issues nothing even if the hook is called.' );
gc_assert_same( array(), $wpdb->tables['wp_nakama_gift_cards'] ?? array(), 'No card exists before payment.' );

/* -------------------------------------------------------------------------
 * Emisión idempotente
 * ----------------------------------------------------------------------- */
$order = gc_gift_order( 901, 'processing', 500.0, 2, array(
	'_nakama_gc_delivery'        => 'other',
	'_nakama_gc_recipient_name'  => 'Luis',
	'_nakama_gc_recipient_email' => 'luis@example.test',
	'_nakama_gc_message'         => '¡Feliz cumple, nakama!',
) );
$issued = Nakama_GC_Issuance::issue_for_order( $order );
gc_assert_same( 2, count( $issued ), 'One active card per unit.' );
gc_assert_true( 1 === preg_match( '/^NK-\w{4}-\w{4}-\w{4}$/', $issued[0]['code'] ), 'The email receives the formatted code.' );
$cards = Nakama_GC_Repository::by_order( 901 );
gc_assert_same( array( 'active', 'active' ), array_column( $cards, 'status' ), 'Issued cards are active.' );
gc_assert_same( array( '500.00', '500.00' ), array_column( $cards, 'balance' ), 'Each card has the face value as balance.' );
gc_assert_same( 'luis@example.test', $cards[0]['recipient_email'], 'The recipient is stored on the card.' );
gc_assert_same( '¡Feliz cumple, nakama!', $cards[0]['message'], 'The message is stored on the card.' );
gc_assert_same( 'compra@example.test', $cards[0]['purchaser_email'], 'The purchaser email is stored on the card.' );
gc_assert_same( '9011', $cards[0]['order_item_id'], 'The card points to its order line.' );
gc_assert_same( 2, count( $wpdb->tx( 'issue' ) ), 'Each issuance is logged.' );
gc_assert_same( array( 1, 2 ), Nakama_GC_Issuance::issued_ids( $order->items['line_item'][0] ), 'The line stores the issued card IDs in _nakama_gc_issued.' );
gc_assert_same( 1, count( $gc_fired['nakama_gc_cards_issued'] ?? array() ), 'The email action fires once.' );
gc_assert_same( 'luis@example.test', $gc_fired['nakama_gc_cards_issued'][0][2]['email'], 'The email goes to the chosen recipient.' );
gc_assert_same( '', get_option( 'nakama_gc_issue_lock_901', '' ), 'The issuance lock is released.' );

$order->status = 'completed';
gc_assert_same( array(), Nakama_GC_Issuance::issue_for_order( $order ), 'Moving to completed issues nothing new.' );
gc_assert_same( array(), Nakama_GC_Issuance::issue_for_order( 901 ), 'Calling the hook again by ID issues nothing new.' );
gc_assert_same( 2, count( Nakama_GC_Repository::by_order( 901 ) ), 'Still exactly two cards.' );
gc_assert_same( 1, count( $gc_fired['nakama_gc_cards_issued'] ), 'No duplicate email.' );

// Un aviso de pago simultáneo (candado tomado) no emite.
$order2 = gc_gift_order( 902, 'processing', 300.0, 1 );
add_option( 'nakama_gc_issue_lock_902', time() );
gc_assert_same( array(), Nakama_GC_Issuance::issue_for_order( $order2 ), 'A concurrent payment notification waits for the lock.' );
delete_option( 'nakama_gc_issue_lock_902' );
gc_assert_same( 1, count( Nakama_GC_Issuance::issue_for_order( $order2 ) ), 'Once free, the missing card is issued.' );
gc_assert_same( 'compra@example.test', Nakama_GC_Repository::by_order( 902 )[0]['recipient_email'], '"Enviármela a mí" falls back to the billing email.' );

// Si la línea ya tenía una tarjeta (emisión cortada a la mitad), solo emite la faltante.
$order3 = gc_gift_order( 903, 'processing', 1000.0, 3 );
$order3->items['line_item'][0]->meta['_nakama_gc_issued'] = array( 77 );
gc_assert_same( 2, count( Nakama_GC_Issuance::issue_for_order( $order3 ) ), 'Only the missing units are issued.' );

// Producto detectado sin meta en la línea (pedido creado a mano en el admin).
$order4 = new GC_Fake_Order( 904, 'processing' );
$manual = new GC_Fake_Item( 9041, 1 );
$manual->product = new GC_Fake_Product( 61, array( '_nakama_gc_amount' => 2000 ), 60 );
$gc_post_meta[60]['_nakama_gift_card'] = 'yes';
$order4->items['line_item'] = array( $manual );
$issued = Nakama_GC_Issuance::issue_for_order( $order4 );
gc_assert_same( 2000.0, $issued[0]['amount'] ?? null, 'A variation of the gift card product is detected through its parent meta.' );

/* -------------------------------------------------------------------------
 * Reembolso: deshabilita las tarjetas sin usar
 * ----------------------------------------------------------------------- */
$cards = Nakama_GC_Repository::by_order( 901 );
Nakama_GC_Repository::debit( $cards[0]['id'], 120 );
$order->status = 'refunded';
gc_assert_same( 1, Nakama_GC_Issuance::disable_for_order( $order ), 'A refund disables only the unused card.' );
gc_assert_same( 'active', $wpdb->card( $cards[0]['id'] )['status'], 'A partly used card stays active for the admin to review.' );
gc_assert_same( 'disabled', $wpdb->card( $cards[1]['id'] )['status'], 'The unused card is disabled.' );
gc_assert_true( false !== strpos( implode( ' ', $order->notes ), 'ya se usaron' ), 'The order note warns about the used card.' );
gc_assert_same( 0, Nakama_GC_Issuance::disable_for_order( $order ), 'Running the refund hook again changes nothing.' );

// Reembolso parcial: una unidad.
$refund = new GC_Fake_Order( 9031, 'completed' );
$refund_line = new GC_Fake_Item( 99, -1, array( '_refunded_item_id' => 9031 ) );
$refund->items['line_item'] = array( $refund_line );
gc_assert_same( 1, Nakama_GC_Issuance::disable_for_refund( 903, 9031 ), 'A partial refund of one unit disables one unused card.' );
$statuses = array_count_values( array_column( Nakama_GC_Repository::by_order( 903 ), 'status' ) );
gc_assert_same( array( 'disabled' => 1, 'active' => 1 ), $statuses, 'The other card of that line stays active.' );

echo "PHP Nakama Gift Cards issuance tests passed.\n";
