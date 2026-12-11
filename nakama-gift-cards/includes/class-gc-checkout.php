<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Canje en el checkout clásico de WooCommerce.
 *
 *  - El cliente aplica hasta 3 tarjetas (AJAX con nonce y límite de intentos).
 *  - La sesión guarda solo ID + hash de cada tarjeta, nunca el código.
 *  - Cada tarjeta se pinta como fee negativo no gravable con prioridad 99
 *    (los descuentos de Nakama usan 20), por min(saldo, total restante).
 *  - Al crearse el pedido, el saldo se descuenta con UPDATE atómico; si ya
 *    no alcanza, el checkout se detiene con un mensaje.
 *  - Si el pedido se cancela, falla o se reembolsa, el saldo vuelve una vez.
 */
class Nakama_GC_Checkout {
	const SESSION_KEY  = 'nakama_gc_applied';
	const MAX_CARDS    = 3;
	const RATE_LIMIT   = 5;
	const RATE_WINDOW  = 600; // 10 minutos
	const NONCE        = 'nakama_gc_checkout';
	const FEE_PREFIX   = 'nakama-gc-';
	const FEE_PRIORITY = 99;
	const FEE_ITEM_META     = '_nakama_gc_card_id';
	const ORDER_REDEMPTIONS = '_nakama_gc_redemptions';
	const ORDER_RELEASED    = '_nakama_gc_released';
	const RELEASE_LOCK      = 'nakama_gc_release_lock_';

	public static function init() {
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'render_form' ), 12 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );

		add_action( 'wp_ajax_nakama_gc_apply', array( __CLASS__, 'ajax_apply' ) );
		add_action( 'wp_ajax_nopriv_nakama_gc_apply', array( __CLASS__, 'ajax_apply' ) );
		add_action( 'wp_ajax_nakama_gc_remove', array( __CLASS__, 'ajax_remove' ) );
		add_action( 'wp_ajax_nopriv_nakama_gc_remove', array( __CLASS__, 'ajax_remove' ) );

		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'apply_fees' ), self::FEE_PRIORITY );
		add_filter( 'woocommerce_cart_needs_payment', array( __CLASS__, 'cart_needs_payment' ), 20, 2 );
		add_filter( 'woocommerce_order_needs_payment', array( __CLASS__, 'order_needs_payment' ), 20, 2 );
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'clear_session' ) );

		add_action( 'woocommerce_checkout_create_order_fee_item', array( __CLASS__, 'tag_fee_item' ), 10, 4 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'redeem_for_order' ), 20 );

		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'release_for_order' ), 20 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'release_for_order' ), 20 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'release_for_order' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_reapply' ), 20, 4 );

		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_admin_order' ) );
	}

	/* ---------------------------------------------------------------------
	 * Sesión
	 * ------------------------------------------------------------------- */

	private static function session() {
		return function_exists( 'WC' ) && WC() && WC()->session ? WC()->session : null;
	}

	/** Tarjetas guardadas en la sesión: lista de array( id, hash, last4 ). */
	public static function applied() {
		$session = self::session();
		$list    = $session ? $session->get( self::SESSION_KEY, array() ) : array();
		$clean   = array();
		foreach ( (array) $list as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['id'] ) && ! empty( $entry['hash'] ) ) {
				$clean[] = array(
					'id'    => (int) $entry['id'],
					'hash'  => (string) $entry['hash'],
					'last4' => isset( $entry['last4'] ) ? (string) $entry['last4'] : '',
				);
			}
		}
		return array_slice( $clean, 0, self::MAX_CARDS );
	}

	private static function save_applied( array $list ) {
		$session = self::session();
		if ( $session ) {
			$session->set( self::SESSION_KEY, array_values( $list ) );
		}
	}

	public static function clear_session() {
		self::save_applied( array() );
	}

	/**
	 * Canjes guardados en el pedido, solo filas válidas. Un pedido sin canjes
	 * devuelve '' en get_meta y (array) '' es array( '' ): no usar el cast.
	 */
	public static function redemptions( $order ) {
		$rows = $order ? $order->get_meta( self::ORDER_REDEMPTIONS ) : array();
		$clean = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && ! empty( $row['card_id'] ) ) {
				$clean[] = array(
					'card_id' => (int) $row['card_id'],
					'amount'  => isset( $row['amount'] ) ? (float) $row['amount'] : 0.0,
					'last4'   => isset( $row['last4'] ) ? (string) $row['last4'] : '',
				);
			}
		}
		return $clean;
	}

	public static function forget_card( $card_id ) {
		$list = array();
		foreach ( self::applied() as $entry ) {
			if ( (int) $entry['id'] !== (int) $card_id ) {
				$list[] = $entry;
			}
		}
		self::save_applied( $list );
	}

	/* ---------------------------------------------------------------------
	 * Límite de intentos: 5 cada 10 minutos por sesión y por IP
	 * ------------------------------------------------------------------- */

	private static function client_ip() {
		if ( class_exists( 'WC_Geolocation' ) && method_exists( 'WC_Geolocation', 'get_ip_address' ) ) {
			return (string) WC_Geolocation::get_ip_address();
		}
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	private static function rate_keys() {
		$session = self::session();
		$sid     = $session && method_exists( $session, 'get_customer_id' ) ? (string) $session->get_customer_id() : '';
		$keys    = array();
		if ( '' !== $sid ) {
			$keys[] = 'nakama_gc_rl_s_' . md5( $sid );
		}
		$ip = self::client_ip();
		if ( '' !== $ip ) {
			$keys[] = 'nakama_gc_rl_ip_' . md5( $ip );
		}
		return $keys;
	}

	public static function rate_limited() {
		foreach ( self::rate_keys() as $key ) {
			$bucket = get_transient( $key );
			if ( is_array( $bucket ) && ( time() - (int) $bucket['start'] ) < self::RATE_WINDOW && (int) $bucket['count'] >= self::RATE_LIMIT ) {
				return true;
			}
		}
		return false;
	}

	/** Cuenta un intento en ventana fija de 10 minutos. */
	public static function register_attempt() {
		foreach ( self::rate_keys() as $key ) {
			$bucket = get_transient( $key );
			if ( ! is_array( $bucket ) || ( time() - (int) $bucket['start'] ) >= self::RATE_WINDOW ) {
				$bucket = array( 'start' => time(), 'count' => 0 );
			}
			$bucket['count']++;
			$ttl = max( 1, self::RATE_WINDOW - ( time() - (int) $bucket['start'] ) );
			set_transient( $key, $bucket, $ttl );
		}
	}

	/* ---------------------------------------------------------------------
	 * Saldo efectivo y reparto
	 * ------------------------------------------------------------------- */

	/**
	 * Saldo apartado por el pedido pendiente de esta sesión (reintento de
	 * pago). Se suma al saldo para no castigar al cliente con su propio canje.
	 */
	public static function held_amounts() {
		$session  = self::session();
		$order_id = $session ? absint( $session->get( 'order_awaiting_payment' ) ) : 0;
		if ( ! $order_id || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->has_status( array( 'pending', 'failed' ) ) || 'yes' === $order->get_meta( self::ORDER_RELEASED ) ) {
			return array();
		}
		$held = array();
		foreach ( self::redemptions( $order ) as $row ) {
			$id = isset( $row['card_id'] ) ? (int) $row['card_id'] : 0;
			if ( $id ) {
				$held[ $id ] = ( isset( $held[ $id ] ) ? $held[ $id ] : 0 ) + (float) $row['amount'];
			}
		}
		return $held;
	}

	public static function effective_balance( array $card, array $held = array() ) {
		$balance = (float) $card['balance'];
		if ( isset( $held[ (int) $card['id'] ] ) ) {
			$balance += (float) $held[ (int) $card['id'] ];
		}
		return Nakama_GC_Repository::money( $balance );
	}

	/**
	 * Reparte el total restante entre las tarjetas en orden: cada una aporta
	 * min(saldo, lo que falta). Pura y probada sin WooCommerce.
	 *
	 * @param array $balances id => saldo, en el orden en que se aplicaron.
	 * @param float $remaining Total restante (productos con descuentos + envío + fees previos).
	 * @return array id => monto a aplicar (> 0).
	 */
	public static function allocate( array $balances, $remaining ) {
		$remaining = Nakama_GC_Repository::money( max( 0, (float) $remaining ) );
		$out       = array();
		foreach ( $balances as $id => $balance ) {
			if ( $remaining <= 0 ) {
				break;
			}
			$amount = Nakama_GC_Repository::money( min( max( 0, (float) $balance ), $remaining ) );
			if ( $amount > 0 ) {
				$out[ $id ] = $amount;
				$remaining  = Nakama_GC_Repository::money( $remaining - $amount );
			}
		}
		return $out;
	}

	/** Lo que falta por pagar cuando corre el hook de fees (prioridad 99). */
	public static function remaining_total( $cart ) {
		$total = (float) $cart->get_cart_contents_total()
			+ (float) $cart->get_cart_contents_tax()
			+ (float) $cart->get_shipping_total()
			+ (float) $cart->get_shipping_tax();
		foreach ( (array) $cart->get_fees() as $fee ) {
			$total += isset( $fee->amount ) ? (float) $fee->amount : 0.0;
		}
		return Nakama_GC_Repository::money( max( 0, $total ) );
	}

	/**
	 * Carga las tarjetas de la sesión y retira las que ya no sirven.
	 * @return array id => fila de la tarjeta (con 'effective' = saldo usable).
	 */
	private static function load_applied_cards( $notify = true ) {
		$held  = self::held_amounts();
		$cards = array();
		$keep  = array();
		foreach ( self::applied() as $entry ) {
			$card = Nakama_GC_Repository::find( $entry['id'] );
			$ok   = $card
				&& hash_equals( (string) $card['code_hash'], $entry['hash'] )
				&& 'active' === $card['status']
				&& self::effective_balance( $card, $held ) > 0;
			if ( ! $ok ) {
				if ( $notify && function_exists( 'wc_add_notice' ) ) {
					wc_add_notice( sprintf( 'Quitamos la tarjeta de regalo %s porque ya no tiene saldo disponible.', Nakama_GC_Codes::mask( $entry['last4'] ) ), 'notice' );
				}
				continue;
			}
			$card['effective'] = self::effective_balance( $card, $held );
			$cards[ (int) $card['id'] ] = $card;
			$keep[] = $entry;
		}
		if ( count( $keep ) !== count( self::applied() ) ) {
			self::save_applied( $keep );
		}
		return $cards;
	}

	/* ---------------------------------------------------------------------
	 * Aplicar / quitar
	 * ------------------------------------------------------------------- */

	public static function apply_code( $raw ) {
		if ( self::rate_limited() ) {
			return array( 'success' => false, 'kind' => 'rate_limited', 'message' => 'Hiciste demasiados intentos. Espera 10 minutos y vuelve a intentarlo.' );
		}
		self::register_attempt();

		if ( Nakama_GC_Product::cart_has_gift_cards() ) {
			return array( 'success' => false, 'kind' => 'gift_card_cart', 'message' => 'Las tarjetas de regalo no se pueden pagar con otra tarjeta de regalo.' );
		}
		$canonical = Nakama_GC_Codes::normalize( $raw );
		if ( '' === $canonical ) {
			return array( 'success' => false, 'kind' => 'format', 'message' => 'Revisa el código: tiene el formato NK-XXXX-XXXX-XXXX.' );
		}
		$card = Nakama_GC_Repository::find_by_code( $canonical );
		if ( ! $card ) {
			return array( 'success' => false, 'kind' => 'not_found', 'message' => 'No encontramos una tarjeta con ese código. Revisa que esté bien escrito.' );
		}

		$applied = self::applied();
		foreach ( $applied as $entry ) {
			if ( (int) $entry['id'] === (int) $card['id'] ) {
				return array( 'success' => false, 'kind' => 'duplicate', 'message' => 'Esa tarjeta ya está aplicada en este pedido.' );
			}
		}
		if ( count( $applied ) >= self::MAX_CARDS ) {
			return array( 'success' => false, 'kind' => 'max', 'message' => 'Puedes usar hasta 3 tarjetas de regalo por pedido.' );
		}
		if ( 'inactive' === $card['status'] ) {
			return array( 'success' => false, 'kind' => 'inactive', 'message' => 'Esta tarjeta todavía no está activada. Si la compraste en tienda, pide que la activen.' );
		}
		if ( 'disabled' === $card['status'] ) {
			return array( 'success' => false, 'kind' => 'disabled', 'message' => 'Esta tarjeta está deshabilitada. Escríbenos si crees que es un error.' );
		}
		$balance = self::effective_balance( $card, self::held_amounts() );
		if ( 'active' !== $card['status'] || $balance <= 0 ) {
			return array( 'success' => false, 'kind' => 'empty', 'message' => 'Esta tarjeta ya no tiene saldo.' );
		}

		$applied[] = array( 'id' => (int) $card['id'], 'hash' => (string) $card['code_hash'], 'last4' => (string) $card['last4'] );
		self::save_applied( $applied );

		return array(
			'success' => true,
			'kind'    => 'applied',
			'message' => sprintf( 'Tarjeta %s aplicada. Saldo disponible: %s.', Nakama_GC_Codes::mask( $card['last4'] ), self::money_text( $balance ) ),
		);
	}

	public static function remove_card( $card_id ) {
		$before = count( self::applied() );
		self::forget_card( $card_id );
		return count( self::applied() ) < $before;
	}

	private static function money_text( $amount ) {
		return '$' . number_format( (float) $amount, 2, '.', ',' );
	}

	private static function respond( array $result ) {
		$cart = function_exists( 'WC' ) && WC() ? WC()->cart : null;
		if ( $cart && method_exists( $cart, 'calculate_totals' ) ) {
			$cart->calculate_totals();
		}
		$result['html'] = self::applied_list_html();
		if ( empty( $result['success'] ) ) {
			$status = 'rate_limited' === ( isset( $result['kind'] ) ? $result['kind'] : '' ) ? 429 : 400;
			wp_send_json_error( $result, $status );
		}
		wp_send_json_success( $result );
	}

	public static function ajax_apply() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		self::respond( self::apply_code( $code ) );
	}

	public static function ajax_remove() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$card_id = isset( $_POST['card'] ) ? absint( $_POST['card'] ) : 0;
		$removed = self::remove_card( $card_id );
		self::respond( array(
			'success' => $removed,
			'kind'    => $removed ? 'removed' : 'missing',
			'message' => $removed ? 'Quitamos la tarjeta de regalo del pedido.' : 'Esa tarjeta ya no estaba aplicada.',
		) );
	}

	/* ---------------------------------------------------------------------
	 * Fees
	 * ------------------------------------------------------------------- */

	public static function fee_id( $card_id ) {
		return self::FEE_PREFIX . (int) $card_id;
	}

	public static function apply_fees( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		if ( ! self::applied() ) {
			return;
		}
		if ( Nakama_GC_Product::cart_has_gift_cards( $cart ) ) {
			self::clear_session();
			if ( function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( 'Quitamos tu tarjeta de regalo: no se puede usar para comprar otras tarjetas de regalo.', 'notice' );
			}
			return;
		}

		$cards    = self::load_applied_cards();
		$balances = array();
		foreach ( $cards as $id => $card ) {
			$balances[ $id ] = $card['effective'];
		}
		foreach ( self::allocate( $balances, self::remaining_total( $cart ) ) as $id => $amount ) {
			$cart->fees_api()->add_fee( array(
				'id'        => self::fee_id( $id ),
				'name'      => sprintf( 'Tarjeta de regalo %s', Nakama_GC_Codes::mask( $cards[ $id ]['last4'] ) ),
				'amount'    => - $amount,
				'taxable'   => false,
				'tax_class' => '',
			) );
		}
	}

	/** Un pedido cubierto por completo con tarjetas no pide método de pago. */
	public static function cart_needs_payment( $needs, $cart ) {
		if ( $needs && self::applied() && method_exists( $cart, 'get_total' ) && (float) $cart->get_total( 'edit' ) <= 0 ) {
			return false;
		}
		return $needs;
	}

	public static function order_needs_payment( $needs, $order ) {
		if ( $needs && $order && (float) $order->get_total() <= 0 && $order->get_meta( self::ORDER_REDEMPTIONS ) ) {
			return false;
		}
		return $needs;
	}

	public static function tag_fee_item( $item, $fee_key, $fee, $order ) {
		$id = isset( $fee->id ) ? (string) $fee->id : (string) $fee_key;
		if ( 0 === strpos( $id, self::FEE_PREFIX ) ) {
			$item->add_meta_data( self::FEE_ITEM_META, (int) substr( $id, strlen( self::FEE_PREFIX ) ), true );
		}
	}

	/* ---------------------------------------------------------------------
	 * Canje, liberación y re-cargo
	 * ------------------------------------------------------------------- */

	/** Fees del pedido que corresponden a tarjetas: card_id => monto positivo. */
	public static function order_fee_amounts( $order ) {
		$amounts = array();
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$card_id = (int) $fee->get_meta( self::FEE_ITEM_META );
			$amount  = Nakama_GC_Repository::money( abs( (float) $fee->get_total() ) );
			if ( $card_id && $amount > 0 ) {
				$amounts[ $card_id ] = Nakama_GC_Repository::money( ( isset( $amounts[ $card_id ] ) ? $amounts[ $card_id ] : 0 ) + $amount );
			}
		}
		return $amounts;
	}

	/**
	 * Descuenta el saldo al crear el pedido. Si una tarjeta ya no alcanza,
	 * revierte lo descontado y lanza una excepción: WooCommerce detiene el
	 * checkout y muestra el mensaje.
	 */
	public static function redeem_for_order( $order ) {
		if ( ! $order ) {
			return array();
		}
		// Reintento sobre el mismo pedido: primero devolver lo apartado antes.
		self::release_for_order( $order, 'Reintento de pago: se recalculó el canje.' );

		$amounts = self::order_fee_amounts( $order );
		if ( ! $amounts ) {
			$order->delete_meta_data( self::ORDER_REDEMPTIONS );
			$order->delete_meta_data( self::ORDER_RELEASED );
			$order->save();
			return array();
		}

		$user_id = (int) $order->get_customer_id();
		$done    = array();
		foreach ( $amounts as $card_id => $amount ) {
			$after = Nakama_GC_Repository::debit( $card_id, $amount );
			if ( false === $after ) {
				foreach ( $done as $row ) {
					$back = Nakama_GC_Repository::credit( $row['card_id'], $row['amount'] );
					Nakama_GC_Repository::log( $row['card_id'], 'release', $row['amount'], false === $back ? 0 : $back, $order->get_id(), 'Se revirtió: otra tarjeta del pedido ya no tenía saldo suficiente.', $user_id );
				}
				$card  = Nakama_GC_Repository::find( $card_id );
				$last4 = $card ? $card['last4'] : '';
				self::forget_card( $card_id );
				$order->delete_meta_data( self::ORDER_REDEMPTIONS );
				$order->delete_meta_data( self::ORDER_RELEASED );
				$order->save();
				throw new Exception( sprintf(
					'La tarjeta de regalo %s ya no tiene saldo suficiente para este pedido. La quitamos; revisa el nuevo total y vuelve a intentarlo.',
					Nakama_GC_Codes::mask( $last4 )
				) );
			}
			$card = Nakama_GC_Repository::find( $card_id );
			Nakama_GC_Repository::log( $card_id, 'redeem', $amount, $after, $order->get_id(), sprintf( 'Canje en el pedido #%s', $order->get_order_number() ), $user_id );
			$done[] = array(
				'card_id' => (int) $card_id,
				'amount'  => $amount,
				'last4'   => $card ? $card['last4'] : '',
			);
		}

		$order->update_meta_data( self::ORDER_REDEMPTIONS, $done );
		$order->delete_meta_data( self::ORDER_RELEASED );
		$labels = array();
		foreach ( $done as $row ) {
			$labels[] = Nakama_GC_Codes::mask( $row['last4'] ) . ' (' . self::money_text( $row['amount'] ) . ')';
		}
		$order->add_order_note( 'Tarjetas de regalo canjeadas: ' . implode( ', ', $labels ) . '.' );
		$order->save();
		return $done;
	}

	private static function order( $order ) {
		if ( is_object( $order ) ) {
			return $order;
		}
		return function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order ) : null;
	}

	/**
	 * Devuelve el saldo canjeado. Se ejecuta una sola vez por canje gracias a
	 * la meta _nakama_gc_released (y a un candado corto contra dobles avisos).
	 */
	public static function release_for_order( $order_ref, $note = '' ) {
		$order = self::order( $order_ref );
		if ( ! $order ) {
			return 0;
		}
		$rows = self::redemptions( $order );
		if ( ! $rows || 'yes' === $order->get_meta( self::ORDER_RELEASED ) ) {
			return 0;
		}
		$lock = self::RELEASE_LOCK . (int) $order->get_id();
		if ( ! add_option( $lock, time(), '', 'no' ) ) {
			// Otro proceso está liberando; un candado de más de 2 minutos quedó huérfano.
			$since = (int) get_option( $lock );
			if ( $since && ( time() - $since ) < 120 ) {
				return 0;
			}
			update_option( $lock, time(), false );
		}
		$released = 0;
		try {
			$order->update_meta_data( self::ORDER_RELEASED, 'yes' );
			$order->save();
			if ( '' === $note ) {
				$note = sprintf( 'Saldo devuelto: el pedido #%s cambió a %s.', $order->get_order_number(), $order->get_status() );
			}
			$labels = array();
			foreach ( $rows as $row ) {
				$card_id = isset( $row['card_id'] ) ? (int) $row['card_id'] : 0;
				$amount  = isset( $row['amount'] ) ? (float) $row['amount'] : 0;
				if ( ! $card_id || $amount <= 0 ) {
					continue;
				}
				$after = Nakama_GC_Repository::credit( $card_id, $amount );
				if ( false !== $after ) {
					Nakama_GC_Repository::log( $card_id, 'release', $amount, $after, $order->get_id(), $note );
					$labels[] = Nakama_GC_Codes::mask( isset( $row['last4'] ) ? $row['last4'] : '' ) . ' (' . self::money_text( $amount ) . ')';
					$released++;
				}
			}
			if ( $labels ) {
				$order->add_order_note( 'Saldo devuelto a las tarjetas de regalo: ' . implode( ', ', $labels ) . '.' );
			}
		} finally {
			delete_option( $lock );
		}
		return $released;
	}

	/**
	 * Si un pedido cancelado o fallido se paga después (por ejemplo, desde
	 * "Pagar pedido"), vuelve a descontar el saldo liberado.
	 */
	public static function maybe_reapply( $order_id, $from, $to, $order = null ) {
		if ( ! in_array( $to, array( 'processing', 'completed', 'on-hold' ), true ) || ! in_array( $from, array( 'cancelled', 'failed' ), true ) ) {
			return 0;
		}
		$order = self::order( $order ? $order : $order_id );
		if ( ! $order || 'yes' !== $order->get_meta( self::ORDER_RELEASED ) ) {
			return 0;
		}
		$rows    = self::redemptions( $order );
		$charged = 0;
		$failed  = array();
		foreach ( $rows as $row ) {
			$after = Nakama_GC_Repository::debit( $row['card_id'], $row['amount'] );
			if ( false === $after ) {
				$failed[] = Nakama_GC_Codes::mask( $row['last4'] ) . ' (' . self::money_text( $row['amount'] ) . ')';
				continue;
			}
			Nakama_GC_Repository::log( $row['card_id'], 'redeem', $row['amount'], $after, $order->get_id(), sprintf( 'Nuevo cargo: el pedido #%s se pagó después de cambiar a %s.', $order->get_order_number(), $from ) );
			$charged++;
		}
		$order->delete_meta_data( self::ORDER_RELEASED );
		if ( $failed ) {
			$order->add_order_note( 'Atención: no se pudo volver a descontar el saldo de estas tarjetas porque ya no alcanza. Cobra la diferencia antes de enviar: ' . implode( ', ', $failed ) . '.' );
		}
		$order->save();
		return $charged;
	}

	/* ---------------------------------------------------------------------
	 * Interfaz
	 * ------------------------------------------------------------------- */

	public static function assets() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) ) {
			return;
		}
		wp_enqueue_style( 'nakama-gift-cards', NAKAMA_GC_URL . 'assets/css/checkout.css', array(), NAKAMA_GC_VERSION );
		wp_enqueue_script( 'nakama-gift-cards', NAKAMA_GC_URL . 'assets/js/checkout.js', array( 'jquery' ), NAKAMA_GC_VERSION, true );
		wp_localize_script( 'nakama-gift-cards', 'NakamaGC', array(
			'ajax_url' => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( self::NONCE ),
			'max_message' => Nakama_GC_Purchase::MESSAGE_MAX,
			'messages' => array(
				'required' => 'Escribe el código de tu tarjeta de regalo.',
				'applying' => 'Aplicando…',
				'removing' => 'Quitando…',
				'error'    => 'No pudimos aplicar la tarjeta. Inténtalo de nuevo.',
			),
		) );
	}

	public static function applied_list_html() {
		$applied = self::applied();
		if ( ! $applied ) {
			return '';
		}
		$fees = array();
		$cart = function_exists( 'WC' ) && WC() ? WC()->cart : null;
		if ( $cart && method_exists( $cart, 'get_fees' ) ) {
			foreach ( (array) $cart->get_fees() as $fee ) {
				if ( isset( $fee->id ) && 0 === strpos( (string) $fee->id, self::FEE_PREFIX ) ) {
					$fees[ (int) substr( $fee->id, strlen( self::FEE_PREFIX ) ) ] = abs( (float) $fee->amount );
				}
			}
		}
		$held = self::held_amounts();
		$html = '<ul class="nk-gc-applied-list">';
		foreach ( $applied as $entry ) {
			$card    = Nakama_GC_Repository::find( $entry['id'] );
			$balance = $card ? self::effective_balance( $card, $held ) : 0;
			$used    = isset( $fees[ $entry['id'] ] ) ? $fees[ $entry['id'] ] : 0;
			$html   .= sprintf(
				'<li><span class="nk-gc-applied-name">Tarjeta %1$s</span> <span class="nk-gc-applied-amount">Se aplican %2$s de %3$s</span> <button type="button" class="nk-gc-remove" data-card="%4$d" aria-label="%5$s">Quitar</button></li>',
				esc_html( Nakama_GC_Codes::mask( $entry['last4'] ) ),
				esc_html( self::money_text( $used ) ),
				esc_html( self::money_text( $balance ) ),
				(int) $entry['id'],
				esc_attr( 'Quitar la tarjeta ' . Nakama_GC_Codes::mask( $entry['last4'] ) )
			);
		}
		return $html . '</ul>';
	}

	public static function render_form() {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}
		if ( Nakama_GC_Product::cart_has_gift_cards() ) {
			return;
		}
		?>
		<section class="nk-gc-redeem" aria-labelledby="nk-gc-redeem-title">
			<h3 id="nk-gc-redeem-title">¿Tienes una tarjeta de regalo?</h3>
			<div class="nk-gc-applied" data-nk-gc-applied><?php echo self::applied_list_html(); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
			<form class="nk-gc-redeem-form" novalidate>
				<label for="nk-gc-code">Código de la tarjeta de regalo</label>
				<div class="nk-gc-redeem-row">
					<input type="text" id="nk-gc-code" name="nk_gc_code" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="NK-XXXX-XXXX-XXXX" aria-describedby="nk-gc-help nk-gc-feedback" required>
					<button type="submit" class="button nk-gc-submit">Aplicar tarjeta</button>
				</div>
				<p id="nk-gc-help" class="nk-gc-help">Puedes usar hasta 3 tarjetas. El saldo que no uses se queda en la tarjeta.</p>
				<p id="nk-gc-feedback" class="nk-gc-feedback" role="status" aria-live="polite" aria-atomic="true" tabindex="-1"></p>
			</form>
		</section>
		<?php
	}

	/** Detalle del pedido en el admin: tarjetas canjeadas y emitidas. */
	public static function render_admin_order( $order ) {
		$redeemed = self::redemptions( $order );
		$issued   = Nakama_GC_Repository::by_order( $order->get_id() );
		if ( ! $redeemed && ! $issued ) {
			return;
		}
		$released = 'yes' === $order->get_meta( self::ORDER_RELEASED );
		echo '<div class="form-field form-field-wide nk-gc-order-box"><h3>Tarjetas de regalo</h3>';
		if ( $redeemed ) {
			echo '<p><strong>Canjeadas en este pedido</strong>' . ( $released ? ' <em>(saldo devuelto)</em>' : '' ) . '</p><ul>';
			foreach ( $redeemed as $row ) {
				printf(
					'<li><a href="%s">%s</a> · %s</li>',
					esc_url( Nakama_GC_Admin::card_url( $row['card_id'] ) ),
					esc_html( Nakama_GC_Codes::mask( $row['last4'] ) ),
					esc_html( self::money_text( $row['amount'] ) )
				);
			}
			echo '</ul>';
		}
		if ( $issued ) {
			echo '<p><strong>Emitidas por este pedido</strong></p><ul>';
			foreach ( $issued as $card ) {
				printf(
					'<li><a href="%s">%s</a> · %s · saldo %s · %s</li>',
					esc_url( Nakama_GC_Admin::card_url( $card['id'] ) ),
					esc_html( Nakama_GC_Codes::mask( $card['last4'] ) ),
					esc_html( Nakama_GC_Product::amount_label( $card['initial_amount'] ) ),
					esc_html( self::money_text( $card['balance'] ) ),
					esc_html( Nakama_GC_Admin::status_label( $card['status'] ) )
				);
			}
			echo '</ul>';
		}
		echo '</div>';
	}
}
