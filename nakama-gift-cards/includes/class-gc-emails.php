<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Registro y envío del correo "Tarjeta de regalo Nakama".
 * La subclase de WC_Email vive en class-gc-email.php y se carga cuando
 * WooCommerce arma su lista de correos (WC_Email ya existe en ese momento).
 */
class Nakama_GC_Emails {
	const EMAIL_KEY = 'Nakama_GC_Email';

	public static function init() {
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'register' ) );
		add_action( 'nakama_gc_cards_issued', array( __CLASS__, 'send_issued' ), 10, 3 );
	}

	public static function register( $emails ) {
		if ( class_exists( 'WC_Email' ) && ! class_exists( self::EMAIL_KEY ) ) {
			require_once NAKAMA_GC_PATH . 'includes/class-gc-email.php';
		}
		if ( class_exists( self::EMAIL_KEY ) ) {
			$emails[ self::EMAIL_KEY ] = new Nakama_GC_Email();
		}
		return $emails;
	}

	private static function email() {
		if ( ! function_exists( 'WC' ) || ! WC() ) {
			return null;
		}
		$emails = WC()->mailer()->get_emails();
		return isset( $emails[ self::EMAIL_KEY ] ) ? $emails[ self::EMAIL_KEY ] : null;
	}

	public static function send_issued( $order, array $cards, array $recipient ) {
		$email = self::email();
		return $email ? (bool) $email->trigger( $order, $cards, $recipient, false ) : false;
	}

	/** Reenvía una tarjeta digital desde el admin (descifra el código guardado). */
	public static function resend( $card_id ) {
		$card = Nakama_GC_Repository::find( $card_id );
		if ( ! $card || '' === $card['recipient_email'] ) {
			return false;
		}
		$code = Nakama_GC_Codes::decrypt( $card['code_enc'] );
		if ( '' === $code ) {
			return false;
		}
		$order = $card['order_id'] ? wc_get_order( (int) $card['order_id'] ) : null;
		if ( ! $order ) {
			return false;
		}
		$email = self::email();
		if ( ! $email ) {
			return false;
		}
		return (bool) $email->trigger(
			$order,
			array( array(
				'id'      => (int) $card['id'],
				'code'    => Nakama_GC_Codes::format( $code ),
				'last4'   => $card['last4'],
				'amount'  => Nakama_GC_Repository::money( $card['initial_amount'] ),
				'balance' => Nakama_GC_Repository::money( $card['balance'] ),
			) ),
			array(
				'name'    => $card['recipient_name'],
				'email'   => $card['recipient_email'],
				'message' => (string) $card['message'],
			),
			true
		);
	}

	/** Imagen de la cara de la tarjeta para el monto (o la más cercana). */
	public static function image_url( $amount ) {
		$best = 500;
		$diff = PHP_INT_MAX;
		foreach ( Nakama_GC_Product::AMOUNTS as $candidate ) {
			$d = abs( $candidate - (float) $amount );
			if ( $d < $diff ) {
				$diff = $d;
				$best = $candidate;
			}
		}
		return NAKAMA_GC_URL . 'assets/images/email-' . $best . '.png';
	}
}
