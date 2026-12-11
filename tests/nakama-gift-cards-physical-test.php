<?php
declare(strict_types=1);

require __DIR__ . '/nakama-gift-cards-test-stubs.php';
gc_load_plugin();

$gc_user_id = 3;

/* -------------------------------------------------------------------------
 * Lectura de códigos pegados o en CSV
 * ----------------------------------------------------------------------- */
gc_assert_same(
	array( 'NK-ABCD-EFGH-JKMN', 'nk-pqrs-tuvw-xyz2', 'NK-2345-6789-ABCD' ),
	Nakama_GC_Admin::parse_codes( "NK-ABCD-EFGH-JKMN\r\n\n nk-pqrs-tuvw-xyz2 ,NK-2345-6789-ABCD\n" ),
	'Pasted codes accept one per line, commas and blank lines.'
);
gc_assert_same(
	array( 'codigo', 'NK-ABCD-EFGH-JKMN', 'NK-PQRS-TUVW-XYZ2' ),
	Nakama_GC_Admin::parse_codes( "codigo,ultimos4\n\"NK-ABCD-EFGH-JKMN\",JKMN\nNK-PQRS-TUVW-XYZ2;XYZ2\n", true ),
	'CSV files use only the first column.'
);

/* -------------------------------------------------------------------------
 * Registro como lote inactivo
 * ----------------------------------------------------------------------- */
$result = Nakama_GC_Admin::register_physical(
	array( 'codigo', 'NK-ABCD-EFGH-JKMN', 'nk abcd efgh jkmn', 'NK-PQRS-TUVW-XYZ2', 'x' ),
	'FIS-PRUEBA'
);
gc_assert_same( array( 'created' => 2, 'duplicates' => 1, 'invalid' => 2, 'batch' => 'FIS-PRUEBA' ), $result, 'Valid codes are created once; headers and junk are reported as invalid.' );
$card = Nakama_GC_Repository::find_by_code( 'NK-ABCD-EFGH-JKMN' );
gc_assert_same( 'inactive', $card['status'], 'Registered physical cards start inactive.' );
gc_assert_same( 'physical', $card['type'], 'They are typed as physical.' );
gc_assert_same( '0.00', $card['balance'], 'An unsold card has no balance.' );
gc_assert_same( 'FIS-PRUEBA', $card['batch_id'], 'The batch is recorded.' );
$again = Nakama_GC_Admin::register_physical( array( 'NK-ABCD-EFGH-JKMN', 'NK-PQRS-TUVW-XYZ2' ), 'FIS-OTRO' );
gc_assert_same( array( 0, 2 ), array( $again['created'], $again['duplicates'] ), 'Re-registering the same codes reports them as duplicates.' );
gc_assert_same( 2, count( $wpdb->tables['wp_nakama_gift_cards'] ), 'Re-registering creates no duplicates.' );

// Una física inactiva no se puede canjear.
WC()->cart->items = array();
gc_assert_same( 'inactive', Nakama_GC_Checkout::apply_code( 'NK-ABCD-EFGH-JKMN' )['kind'], 'An inactive physical card cannot be redeemed.' );

/* -------------------------------------------------------------------------
 * Activación al venderla
 * ----------------------------------------------------------------------- */
gc_assert_same( false, Nakama_GC_Admin::activate_physical( 'NK-ABCD-EFGH-JKMN', 750 )['success'], 'Only the fixed amounts can be activated.' );
gc_assert_same( false, Nakama_GC_Admin::activate_physical( 'NK-ZZZZ-ZZZZ-ZZZZ', 500 )['success'], 'Unknown codes cannot be activated.' );
$activated = Nakama_GC_Admin::activate_physical( 'nk-abcd-efgh-jkmn', 1000, 'Venta en bazar' );
gc_assert_same( true, $activated['success'], 'A registered inactive card is activated with its amount.' );
$card = Nakama_GC_Repository::find( $activated['card_id'] );
gc_assert_same( 'active', $card['status'], 'The card becomes active.' );
gc_assert_same( '1000.00', $card['initial_amount'], 'The initial amount is set at sale time.' );
gc_assert_same( '1000.00', $card['balance'], 'The balance equals the amount.' );
gc_assert_true( ! empty( $card['activated_at'] ), 'The activation time is recorded.' );
$log = $wpdb->tx( 'activate' );
gc_assert_same( 1, count( $log ), 'Activation is logged.' );
gc_assert_same( 'Venta en bazar', $log[0]['note'], 'The admin note is kept.' );
gc_assert_same( '3', $log[0]['user_id'], 'The admin who activated it is recorded.' );

$again = Nakama_GC_Admin::activate_physical( 'NK-ABCD-EFGH-JKMN', 2000 );
gc_assert_same( false, $again['success'], 'A card cannot be activated twice.' );
gc_assert_same( '1000.00', Nakama_GC_Repository::find( $activated['card_id'] )['balance'], 'A second activation does not change the balance.' );
gc_assert_same( false, Nakama_GC_Repository::activate( $activated['card_id'], 2000 ), 'The activation UPDATE only matches inactive cards.' );

gc_reset();
WC()->cart->items = array();
Nakama_GC_Admin::register_physical( array( 'NK-ABCD-EFGH-JKMN' ), 'FIS-X' );
Nakama_GC_Admin::activate_physical( 'NK-ABCD-EFGH-JKMN', 500 );
gc_assert_same( true, Nakama_GC_Checkout::apply_code( 'NK-ABCD-EFGH-JKMN' )['success'], 'Once activated, the physical card can be redeemed.' );

/* -------------------------------------------------------------------------
 * Lote para imprenta
 * ----------------------------------------------------------------------- */
gc_reset();
$codes = Nakama_GC_Admin::generate_batch( 25, 'IMP-PRUEBA' );
gc_assert_same( 25, count( array_unique( $codes ) ), 'The batch returns N unique codes for the CSV.' );
gc_assert_same( 25, count( $wpdb->tables['wp_nakama_gift_cards'] ), 'N cards are stored.' );
gc_assert_same( array( 'inactive' ), array_values( array_unique( array_column( $wpdb->tables['wp_nakama_gift_cards'], 'status' ) ) ), 'Printed cards are all inactive.' );
gc_assert_same( 'IMP-PRUEBA', Nakama_GC_Repository::find_by_code( $codes[0] )['batch_id'], 'The code in the CSV matches a stored card of that batch.' );
gc_assert_same( 1000, count( Nakama_GC_Admin::generate_batch( 5000, 'IMP-TOPE' ) ), 'A batch is capped at 1,000 codes.' );
gc_assert_true( 1 === preg_match( '/^IMP-\d{8}-[0-9A-F]{4}$/', Nakama_GC_Admin::new_batch_id( 'IMP' ) ), 'Automatic batch IDs carry the date.' );

echo "PHP Nakama Gift Cards physical card tests passed.\n";
