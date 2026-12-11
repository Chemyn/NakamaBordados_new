<?php
declare(strict_types=1);

require __DIR__ . '/nakama-gift-cards-test-stubs.php';
gc_load_plugin();

// Consulta de saldo: solo estado, saldo y últimos 4 caracteres.
gc_assert_same( 'not_found', Nakama_GC_Rest::describe( null )['status'], 'Unknown codes report not_found.' );

list( $active_id, $active_code ) = gc_make_card( 500 );
$active = Nakama_GC_Rest::describe( Nakama_GC_Repository::find_by_code( strtolower( $active_code ) ) );
gc_assert_same( 'active', $active['status'], 'Active cards are found however the code is typed.' );
gc_assert_same( 500.0, $active['balance'], 'Active cards report their balance.' );
gc_assert_same( '••••' . substr( str_replace( '-', '', $active_code ), -4 ), $active['last4'], 'Only the last four characters are shown.' );
gc_assert_true( false === strpos( json_encode( $active, JSON_UNESCAPED_UNICODE ), str_replace( '-', '', substr( $active_code, 3, 8 ) ) ), 'The response never includes the rest of the code.' );
foreach ( array( 'purchaser_email', 'recipient_email', 'recipient_name', 'order_id' ) as $private ) {
	gc_assert_true( ! array_key_exists( $private, $active ), 'The response does not expose ' . $private . '.' );
}

list( , $inactive_code ) = gc_make_card( 0, 'inactive', 'physical' );
$inactive = Nakama_GC_Rest::describe( Nakama_GC_Repository::find_by_code( $inactive_code ) );
gc_assert_same( 'inactive', $inactive['status'], 'Physical cards not yet sold report inactive.' );
gc_assert_true( ! array_key_exists( 'balance', $inactive ), 'Inactive cards do not report a balance.' );

list( , $disabled_code ) = gc_make_card( 300, 'disabled' );
gc_assert_same( 'disabled', Nakama_GC_Rest::describe( Nakama_GC_Repository::find_by_code( $disabled_code ) )['status'], 'Disabled cards report disabled.' );

echo "nakama-gift-cards rest tests passed\n";
