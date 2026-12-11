<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Compra: si el carrito trae tarjetas, el checkout pide a quién enviarlas.
 * Con varias tarjetas en el pedido, todas usan el mismo destinatario.
 */
class Nakama_GC_Purchase {
	const FIELD_DELIVERY = 'nakama_gc_delivery';
	const FIELD_NAME     = 'nakama_gc_recipient_name';
	const FIELD_EMAIL    = 'nakama_gc_recipient_email';
	const FIELD_MESSAGE  = 'nakama_gc_message';
	const MESSAGE_MAX    = 200;
	const NAME_MAX       = 80;

	const META_DELIVERY = '_nakama_gc_delivery';
	const META_NAME     = '_nakama_gc_recipient_name';
	const META_EMAIL    = '_nakama_gc_recipient_email';
	const META_MESSAGE  = '_nakama_gc_message';

	public static function init() {
		add_action( 'woocommerce_checkout_after_customer_details', array( __CLASS__, 'render' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_order' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'tag_line_item' ), 10, 4 );
	}

	public static function text_length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text, 'UTF-8' ) : (int) preg_match_all( '/./us', (string) $text );
	}

	/** Lee el formulario enviado (o el post_data del refresco del checkout). */
	public static function posted() {
		$source = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $source[ self::FIELD_DELIVERY ] ) && isset( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			parse_str( wp_unslash( $_POST['post_data'] ), $source ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		} else {
			$source = wp_unslash( $source );
		}
		$delivery = isset( $source[ self::FIELD_DELIVERY ] ) && 'other' === $source[ self::FIELD_DELIVERY ] ? 'other' : 'self';
		return array(
			'delivery' => $delivery,
			'name'     => isset( $source[ self::FIELD_NAME ] ) ? sanitize_text_field( (string) $source[ self::FIELD_NAME ] ) : '',
			'email'    => isset( $source[ self::FIELD_EMAIL ] ) ? sanitize_email( (string) $source[ self::FIELD_EMAIL ] ) : '',
			'message'  => isset( $source[ self::FIELD_MESSAGE ] ) ? sanitize_textarea_field( (string) $source[ self::FIELD_MESSAGE ] ) : '',
		);
	}

	/** Reglas de validación puras (probadas sin WooCommerce). Devuelve lista de errores. */
	public static function validation_errors( array $data ) {
		$errors = array();
		if ( 'other' !== $data['delivery'] ) {
			return $errors;
		}
		if ( '' === trim( $data['name'] ) ) {
			$errors[ self::FIELD_NAME ] = 'Escribe el nombre de quien recibirá la tarjeta de regalo.';
		} elseif ( self::text_length( $data['name'] ) > self::NAME_MAX ) {
			$errors[ self::FIELD_NAME ] = 'El nombre de quien recibe la tarjeta admite hasta 80 caracteres.';
		}
		if ( '' === $data['email'] || ! is_email( $data['email'] ) ) {
			$errors[ self::FIELD_EMAIL ] = 'Escribe un correo válido para enviar la tarjeta de regalo.';
		}
		if ( self::text_length( $data['message'] ) > self::MESSAGE_MAX ) {
			$errors[ self::FIELD_MESSAGE ] = 'El mensaje de la tarjeta de regalo admite hasta 200 caracteres.';
		}
		return $errors;
	}

	public static function render() {
		if ( ! Nakama_GC_Product::cart_has_gift_cards() ) {
			return;
		}
		$data  = self::posted();
		$other = 'other' === $data['delivery'];
		?>
		<section class="nk-gc-delivery" aria-labelledby="nk-gc-delivery-title">
			<h3 id="nk-gc-delivery-title">Datos de tu tarjeta de regalo</h3>
			<p class="nk-gc-delivery-help">Enviaremos el código por correo en cuanto se confirme tu pago. Si llevas varias tarjetas, todas van a la misma persona.</p>
			<fieldset class="nk-gc-delivery-options">
				<legend class="screen-reader-text">¿A quién enviamos la tarjeta?</legend>
				<label class="nk-gc-radio">
					<input type="radio" name="<?php echo esc_attr( self::FIELD_DELIVERY ); ?>" value="self"<?php checked( ! $other ); ?>>
					<span>Enviármela a mí</span>
				</label>
				<label class="nk-gc-radio">
					<input type="radio" name="<?php echo esc_attr( self::FIELD_DELIVERY ); ?>" value="other"<?php checked( $other ); ?>>
					<span>Enviarla a otra persona</span>
				</label>
			</fieldset>
			<div class="nk-gc-recipient"<?php echo $other ? '' : ' hidden'; ?>>
				<p class="form-row form-row-first validate-required" id="<?php echo esc_attr( self::FIELD_NAME ); ?>_field">
					<label for="<?php echo esc_attr( self::FIELD_NAME ); ?>">Nombre de quien la recibe&nbsp;<abbr class="required" title="obligatorio">*</abbr></label>
					<input type="text" class="input-text" name="<?php echo esc_attr( self::FIELD_NAME ); ?>" id="<?php echo esc_attr( self::FIELD_NAME ); ?>" maxlength="<?php echo (int) self::NAME_MAX; ?>" autocomplete="off" value="<?php echo esc_attr( $data['name'] ); ?>">
				</p>
				<p class="form-row form-row-last validate-required validate-email" id="<?php echo esc_attr( self::FIELD_EMAIL ); ?>_field">
					<label for="<?php echo esc_attr( self::FIELD_EMAIL ); ?>">Correo de quien la recibe&nbsp;<abbr class="required" title="obligatorio">*</abbr></label>
					<input type="email" class="input-text" name="<?php echo esc_attr( self::FIELD_EMAIL ); ?>" id="<?php echo esc_attr( self::FIELD_EMAIL ); ?>" autocomplete="off" value="<?php echo esc_attr( $data['email'] ); ?>">
				</p>
				<p class="form-row form-row-wide" id="<?php echo esc_attr( self::FIELD_MESSAGE ); ?>_field">
					<label for="<?php echo esc_attr( self::FIELD_MESSAGE ); ?>">Mensaje (opcional)</label>
					<textarea class="input-text" name="<?php echo esc_attr( self::FIELD_MESSAGE ); ?>" id="<?php echo esc_attr( self::FIELD_MESSAGE ); ?>" rows="3" maxlength="<?php echo (int) self::MESSAGE_MAX; ?>" aria-describedby="nk-gc-message-count"><?php echo esc_textarea( $data['message'] ); ?></textarea>
					<small id="nk-gc-message-count" class="nk-gc-count" aria-live="polite"><?php echo (int) self::text_length( $data['message'] ); ?>/<?php echo (int) self::MESSAGE_MAX; ?></small>
				</p>
			</div>
		</section>
		<?php
	}

	public static function validate( $data, $errors ) {
		if ( ! Nakama_GC_Product::cart_has_gift_cards() ) {
			return;
		}
		foreach ( self::validation_errors( self::posted() ) as $field => $message ) {
			$errors->add( 'nakama_gc_' . $field, $message, array( 'id' => $field ) );
		}
	}

	public static function save_order( $order ) {
		if ( ! Nakama_GC_Product::cart_has_gift_cards() ) {
			return;
		}
		$data = self::posted();
		if ( 'other' === $data['delivery'] ) {
			$name  = $data['name'];
			$email = $data['email'];
		} else {
			$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
			$email = $order->get_billing_email();
		}
		$order->update_meta_data( self::META_DELIVERY, $data['delivery'] );
		$order->update_meta_data( self::META_NAME, $name );
		$order->update_meta_data( self::META_EMAIL, $email );
		$order->update_meta_data( self::META_MESSAGE, 'other' === $data['delivery'] ? $data['message'] : '' );
	}

	/** Marca la línea del pedido para que emisión y exclusiones no dependan del producto. */
	public static function tag_line_item( $item, $cart_item_key, $values, $order ) {
		$product = isset( $values['data'] ) ? $values['data'] : null;
		if ( ! $product || ! Nakama_GC_Product::is_gift_card_product( $product ) ) {
			return;
		}
		$item->add_meta_data( Nakama_GC_Product::META, 'yes', true );
		$item->add_meta_data( Nakama_GC_Product::AMOUNT_META, Nakama_GC_Product::amount_for( $product ), true );
	}

	/** Destinatario guardado en el pedido, con respaldo en los datos de facturación. */
	public static function recipient_for_order( $order ) {
		$email = (string) $order->get_meta( self::META_EMAIL );
		$name  = (string) $order->get_meta( self::META_NAME );
		if ( '' === $email ) {
			$email = (string) $order->get_billing_email();
		}
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		return array(
			'delivery' => 'other' === $order->get_meta( self::META_DELIVERY ) ? 'other' : 'self',
			'name'     => $name,
			'email'    => $email,
			'message'  => (string) $order->get_meta( self::META_MESSAGE ),
		);
	}
}
