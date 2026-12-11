<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Correo "Tarjeta de regalo Nakama": se envía a quien recibe la tarjeta y,
 * si es otra persona, una copia al comprador.
 */
class Nakama_GC_Email extends WC_Email {
	/** @var array Tarjetas a mostrar: id, code, last4, amount. */
	public $cards = array();
	/** @var array name, email, message. */
	public $recipient_data = array();
	public $is_copy   = false;
	public $is_resend = false;

	public function __construct() {
		$this->id             = 'nakama_gift_card';
		$this->customer_email = true;
		$this->title          = 'Tarjeta de regalo Nakama';
		$this->description    = 'Se envía a quien recibe la tarjeta de regalo cuando se confirma el pago, con copia al comprador. También se usa al reenviar una tarjeta desde el admin.';
		$this->template_html  = 'emails/nakama-gift-card.php';
		$this->template_plain = 'emails/plain/nakama-gift-card.php';
		$this->template_base  = NAKAMA_GC_PATH . 'templates/';
		$this->placeholders   = array(
			'{sender}'         => '',
			'{recipient_name}' => '',
			'{amount}'         => '',
			'{order_number}'   => '',
		);
		parent::__construct();
	}

	public function get_default_subject() {
		return '{sender} te regaló una tarjeta Nakama de {amount}';
	}

	public function get_default_heading() {
		return 'Tienes una tarjeta de regalo Nakama';
	}

	public function get_subject() {
		if ( $this->is_copy ) {
			return $this->format_string( 'Copia de la tarjeta de regalo que enviaste a {recipient_name}' );
		}
		return parent::get_subject();
	}

	public function get_heading() {
		if ( $this->is_copy ) {
			return $this->format_string( 'Así le llegó tu tarjeta de regalo' );
		}
		return parent::get_heading();
	}

	public function get_default_additional_content() {
		return '¿Dudas con tu tarjeta? Responde a este correo y te ayudamos.';
	}

	public function sender_name() {
		$order = $this->object;
		$name  = $order ? trim( (string) $order->get_billing_first_name() ) : '';
		return '' !== $name ? $name : 'Alguien de la familia Nakama';
	}

	public function trigger( $order, array $cards, array $recipient, $resend = false ) {
		if ( ! $order || ! $cards ) {
			return false;
		}
		$this->setup_locale();

		$this->object         = $order;
		$this->cards          = $cards;
		$this->recipient_data = $recipient;
		$this->is_resend      = (bool) $resend;

		$total = 0.0;
		foreach ( $cards as $card ) {
			$total += (float) $card['amount'];
		}
		$this->placeholders['{sender}']         = $this->sender_name();
		$this->placeholders['{recipient_name}'] = '' !== $recipient['name'] ? $recipient['name'] : $recipient['email'];
		$this->placeholders['{amount}']         = Nakama_GC_Product::amount_label( $total ) . ' MXN';
		$this->placeholders['{order_number}']   = $order->get_order_number();

		$sent = false;
		if ( $this->is_enabled() && is_email( $recipient['email'] ) ) {
			$this->is_copy   = false;
			$this->recipient = $recipient['email'];
			$sent = $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}

		$purchaser = (string) $order->get_billing_email();
		if (
			$this->is_enabled()
			&& ! $this->is_resend
			&& is_email( $purchaser )
			&& strtolower( $purchaser ) !== strtolower( (string) $recipient['email'] )
		) {
			$this->is_copy   = true;
			$this->recipient = $purchaser;
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			$this->is_copy = false;
		}

		$this->restore_locale();
		return $sent;
	}

	private function template_args( $plain ) {
		return array(
			'order'              => $this->object,
			'cards'              => $this->cards,
			'recipient'          => $this->recipient_data,
			'sender'             => $this->sender_name(),
			'is_copy'            => $this->is_copy,
			'is_resend'          => $this->is_resend,
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain,
			'email'              => $this,
		);
	}

	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}
}
