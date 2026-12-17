<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );

$actions = array();
function add_action( $hook, $callback ) {
    $GLOBALS['actions'][ $hook ][] = $callback;
}
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function wp_date( $format, $timestamp ) { return gmdate( $format, $timestamp ); }
function get_option( $key ) { return 'date_format' === $key ? 'Y-m-d' : 'H:i'; }

final class RestockOrder {
    private $accepted_at;

    public function __construct( $accepted_at ) {
        $this->accepted_at = $accepted_at;
    }

    public function get_meta( $key ) {
        return '_nakama_restock_notice_accepted_at' === $key ? $this->accepted_at : '';
    }
}

function same( $expected, $actual, $message ) {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message );
    }
}

require dirname( __DIR__ ) . '/nakama-checkout-restock.php';

$admin_hook = 'woocommerce_admin_order_data_after_order_details';
same( array( $admin_hook ), array_keys( $actions ), 'Retiring the notice must remove all checkout hooks.' );
$show_order = $actions[ $admin_hook ][0];

ob_start();
$show_order( new RestockOrder( 1767225600 ) );
same(
    '<p><strong>Aviso de resurtido aceptado</strong><br>2026-01-01 00:00</p>',
    ob_get_clean(),
    'The existing acceptance and date remain visible in WooCommerce.'
);

ob_start();
$show_order( new RestockOrder( '' ) );
same( '', ob_get_clean(), 'Orders without an acceptance show no restock notice.' );

echo "Nakama checkout restock history tests passed.\n";
