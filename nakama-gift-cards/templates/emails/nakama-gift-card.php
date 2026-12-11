<?php
/**
 * Correo HTML: Tarjeta de regalo Nakama.
 *
 * Variables: $order, $cards, $recipient, $sender, $is_copy, $is_resend,
 * $email_heading, $additional_content, $email.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$nk_shop_url = home_url( '/' );
$nk_name     = '' !== $recipient['name'] ? $recipient['name'] : '';
$nk_count    = count( $cards );

do_action( 'woocommerce_email_header', $email_heading, $email );
?>

<?php if ( $is_copy ) : ?>
	<p style="margin:0 0 16px;">Este es el correo que recibió <?php echo esc_html( $nk_name ? $nk_name : $recipient['email'] ); ?> (<?php echo esc_html( $recipient['email'] ); ?>). Guárdalo por si necesita el código otra vez.</p>
<?php elseif ( $is_resend ) : ?>
	<p style="margin:0 0 16px;"><?php echo $nk_name ? esc_html( 'Hola, ' . $nk_name . '.' ) : 'Hola.'; ?> Te reenviamos tu tarjeta de regalo Nakama.</p>
<?php else : ?>
	<p style="margin:0 0 16px;"><?php echo $nk_name ? esc_html( 'Hola, ' . $nk_name . '.' ) : 'Hola.'; ?> <?php echo esc_html( $sender ); ?> te regaló <?php echo 1 === $nk_count ? 'una tarjeta' : esc_html( $nk_count . ' tarjetas' ); ?> para elegir tu propio bordado en Nakama.</p>
<?php endif; ?>

<?php if ( '' !== trim( (string) $recipient['message'] ) ) : ?>
	<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="margin:0 0 20px;">
		<tr>
			<td style="border:2px solid #000000;border-left:6px solid #E3000F;padding:14px 16px;background:#FFFFFF;">
				<p style="margin:0 0 6px;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#333333;">Mensaje de <?php echo esc_html( $sender ); ?></p>
				<p style="margin:0;font-size:16px;line-height:1.5;color:#0A0A0A;"><?php echo nl2br( esc_html( $recipient['message'] ) ); ?></p>
			</td>
		</tr>
	</table>
<?php endif; ?>

<?php foreach ( $cards as $nk_card ) : ?>
	<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="margin:0 0 24px;">
		<tr>
			<td align="center" style="padding:0 0 12px;">
				<img src="<?php echo esc_url( Nakama_GC_Emails::image_url( $nk_card['amount'] ) ); ?>" width="480" alt="<?php echo esc_attr( 'Tarjeta de regalo Nakama de ' . Nakama_GC_Product::amount_label( $nk_card['amount'] ) . ' MXN' ); ?>" style="display:block;width:100%;max-width:480px;height:auto;border:0;">
			</td>
		</tr>
		<tr>
			<td align="center" style="border:2px solid #000000;background:#FFFFFF;padding:16px;">
				<p style="margin:0 0 4px;font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#333333;">Tu código</p>
				<p style="margin:0 0 12px;font-family:'Courier New',Courier,monospace;font-size:24px;font-weight:bold;letter-spacing:2px;color:#0A0A0A;"><?php echo esc_html( $nk_card['code'] ); ?></p>
				<p style="margin:0;font-size:15px;color:#0A0A0A;">
					<strong>Monto:</strong> <?php echo esc_html( Nakama_GC_Product::amount_label( $nk_card['amount'] ) ); ?> MXN
					<?php if ( isset( $nk_card['balance'] ) && (float) $nk_card['balance'] !== (float) $nk_card['amount'] ) : ?>
						&nbsp;·&nbsp;<strong>Saldo actual:</strong> <?php echo esc_html( '$' . number_format( (float) $nk_card['balance'], 2 ) ); ?> MXN
					<?php endif; ?>
					&nbsp;·&nbsp;<strong>Sin vencimiento</strong>
				</p>
			</td>
		</tr>
	</table>
<?php endforeach; ?>

<h2 style="margin:0 0 8px;">Cómo usarla</h2>
<ol style="margin:0 0 16px;padding-left:20px;line-height:1.6;">
	<li>Elige tus prendas en <a href="<?php echo esc_url( $nk_shop_url ); ?>"><?php echo esc_html( preg_replace( '#^https?://#', '', untrailingslashit( $nk_shop_url ) ) ); ?></a>.</li>
	<li>En la página de pago abre «¿Tienes una tarjeta de regalo?».</li>
	<li>Escribe el código y toca «Aplicar tarjeta». El saldo se descuenta del total, envío incluido.</li>
</ol>
<p style="margin:0 0 16px;">El saldo no vence. Si tu pedido cuesta menos, lo que sobra queda en la tarjeta para la próxima compra; si cuesta más, pagas la diferencia con cualquier método. Puedes usar hasta 3 tarjetas por pedido.</p>
<p style="margin:0 0 16px;font-size:13px;color:#333333;">Trata este código como efectivo: quien lo tenga puede usar el saldo.</p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );
