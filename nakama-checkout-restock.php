<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Nakama_Checkout_Restock {
    private const META = '_nakama_restock_notice_accepted_at';

    // Las aceptaciones previas siguen visibles en los pedidos que las registraron.
    public static function show_order( $order ) {
        $time = (int) $order->get_meta( self::META );
        if ( $time ) {
            $formatted = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
            echo '<p><strong>Aviso de resurtido aceptado</strong><br>' . esc_html( $formatted ) . '</p>';
        }
    }
}

add_action( 'woocommerce_admin_order_data_after_order_details', array( 'Nakama_Checkout_Restock', 'show_order' ) );
