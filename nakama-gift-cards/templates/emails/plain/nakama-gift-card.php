<?php
/**
 * Correo en texto plano: Tarjeta de regalo Nakama.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$nk_name = '' !== $recipient['name'] ? $recipient['name'] : '';

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n";
echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( $is_copy ) {
	echo esc_html( 'Este es el correo que recibió ' . ( $nk_name ? $nk_name : $recipient['email'] ) . ' (' . $recipient['email'] . ').' ) . "\n\n";
} elseif ( $is_resend ) {
	echo esc_html( ( $nk_name ? 'Hola, ' . $nk_name . '.' : 'Hola.' ) . ' Te reenviamos tu tarjeta de regalo Nakama.' ) . "\n\n";
} else {
	echo esc_html( ( $nk_name ? 'Hola, ' . $nk_name . '.' : 'Hola.' ) . ' ' . $sender . ' te regaló una tarjeta para elegir tu propio bordado en Nakama.' ) . "\n\n";
}

if ( '' !== trim( (string) $recipient['message'] ) ) {
	echo esc_html( 'Mensaje de ' . $sender . ':' ) . "\n" . esc_html( $recipient['message'] ) . "\n\n";
}

foreach ( $cards as $nk_card ) {
	echo 'Código: ' . esc_html( $nk_card['code'] ) . "\n";
	echo 'Monto: ' . esc_html( Nakama_GC_Product::amount_label( $nk_card['amount'] ) ) . " MXN\n";
	echo "Sin vencimiento\n\n";
}

echo "Cómo usarla:\n";
echo '1. Elige tus prendas en ' . esc_url( home_url( '/' ) ) . "\n";
echo "2. En la página de pago abre «¿Tienes una tarjeta de regalo?».\n";
echo "3. Escribe el código y toca «Aplicar tarjeta».\n\n";
echo "El saldo no vence. Lo que sobre queda para la próxima compra. Puedes usar hasta 3 tarjetas por pedido.\n";
echo "Trata este código como efectivo: quien lo tenga puede usar el saldo.\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
