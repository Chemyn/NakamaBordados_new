<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Emisión: una tarjeta activa por unidad cuando el pedido pasa a "procesando"
 * o "completado". Un pedido en espera (transferencia) no emite nada hasta que
 * se confirme el pago. Un reembolso deshabilita las tarjetas sin usar.
 */
class Nakama_GC_Issuance {
	const ITEM_META   = '_nakama_gc_issued';
	const LOCK_PREFIX = 'nakama_gc_issue_lock_';
	const LOCK_TTL    = 120;

	public static function init() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'issue_for_order' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'issue_for_order' ), 20 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'disable_for_order' ), 20 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'disable_for_refund' ), 20, 2 );
	}

	private static function order( $order ) {
		if ( is_object( $order ) ) {
			return $order;
		}
		return function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order ) : null;
	}

	public static function is_gift_card_item( $item ) {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return false;
		}
		if ( 'yes' === $item->get_meta( Nakama_GC_Product::META ) ) {
			return true;
		}
		$product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
		return $product ? Nakama_GC_Product::is_gift_card_product( $product ) : false;
	}

	public static function item_amount( $item ) {
		$amount = (float) $item->get_meta( Nakama_GC_Product::AMOUNT_META );
		if ( $amount <= 0 && method_exists( $item, 'get_product' ) && $item->get_product() ) {
			$amount = Nakama_GC_Product::amount_for( $item->get_product() );
		}
		if ( $amount <= 0 ) {
			$qty    = max( 1, (int) $item->get_quantity() );
			$amount = (float) $item->get_subtotal() / $qty;
		}
		return Nakama_GC_Repository::money( $amount );
	}

	public static function issued_ids( $item ) {
		return array_values( array_filter( array_map( 'intval', (array) $item->get_meta( self::ITEM_META ) ) ) );
	}

	/** Candado corto para que dos avisos de pago simultáneos no emitan doble. */
	private static function lock( $order_id ) {
		$key = self::LOCK_PREFIX . (int) $order_id;
		if ( add_option( $key, time(), '', 'no' ) ) {
			return true;
		}
		$since = (int) get_option( $key );
		if ( $since && ( time() - $since ) < self::LOCK_TTL ) {
			return false;
		}
		update_option( $key, time(), false );
		return true;
	}

	private static function unlock( $order_id ) {
		delete_option( self::LOCK_PREFIX . (int) $order_id );
	}

	/**
	 * Emite las tarjetas que falten. Idempotente: la línea guarda los IDs
	 * emitidos en _nakama_gc_issued y solo se crean las unidades faltantes.
	 *
	 * @return array Tarjetas recién emitidas (con el código en claro para el correo).
	 */
	public static function issue_for_order( $order_ref ) {
		$order = self::order( $order_ref );
		if ( ! $order || ! $order->has_status( array( 'processing', 'completed' ) ) ) {
			return array();
		}

		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( self::is_gift_card_item( $item ) ) {
				$items[] = $item;
			}
		}
		if ( ! $items ) {
			return array();
		}

		$order_id = (int) $order->get_id();
		if ( ! self::lock( $order_id ) ) {
			return array();
		}

		$issued = array();
		try {
			$recipient = Nakama_GC_Purchase::recipient_for_order( $order );
			$purchaser = (string) $order->get_billing_email();

			foreach ( $items as $item ) {
				$ids    = self::issued_ids( $item );
				$qty    = (int) $item->get_quantity();
				if ( method_exists( $order, 'get_qty_refunded_for_item' ) ) {
					$qty += (int) $order->get_qty_refunded_for_item( $item->get_id() ); // devuelve negativo
				}
				$amount = self::item_amount( $item );
				if ( $amount <= 0 ) {
					continue;
				}

				for ( $i = count( $ids ); $i < $qty; $i++ ) {
					$card = self::create_card( $order, $item, $amount, $purchaser, $recipient );
					if ( ! $card ) {
						$order->add_order_note( 'No se pudo emitir una tarjeta de regalo. Usa "Tarjetas de regalo" para revisar el pedido.' );
						break;
					}
					$ids[] = $card['id'];
					// Guardar después de cada tarjeta: si algo falla a la mitad, no se duplica.
					$item->update_meta_data( self::ITEM_META, $ids );
					$item->save();
					$issued[] = $card;
				}
			}

			if ( $issued ) {
				$labels = array();
				foreach ( $issued as $card ) {
					$labels[] = Nakama_GC_Codes::mask( $card['last4'] ) . ' (' . Nakama_GC_Product::amount_label( $card['amount'] ) . ')';
				}
				$order->add_order_note( sprintf(
					'Tarjetas de regalo emitidas para %s: %s.',
					$recipient['email'],
					implode( ', ', $labels )
				) );
				do_action( 'nakama_gc_cards_issued', $order, $issued, $recipient );
			}
		} finally {
			self::unlock( $order_id );
		}

		return $issued;
	}

	private static function create_card( $order, $item, $amount, $purchaser, array $recipient ) {
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$code = Nakama_GC_Codes::generate();
			$id   = Nakama_GC_Repository::create( $code, array(
				'type'            => 'digital',
				'status'          => 'active',
				'amount'          => $amount,
				'order_id'        => $order->get_id(),
				'order_item_id'   => $item->get_id(),
				'purchaser_email' => $purchaser,
				'recipient_name'  => $recipient['name'],
				'recipient_email' => $recipient['email'],
				'message'         => $recipient['message'],
			) );
			if ( $id ) {
				Nakama_GC_Repository::log( $id, 'issue', $amount, $amount, $order->get_id(), sprintf( 'Emitida por el pedido #%s', $order->get_order_number() ), 0 );
				return array(
					'id'     => $id,
					'code'   => $code,
					'last4'  => Nakama_GC_Codes::last4( $code ),
					'amount' => $amount,
				);
			}
		}
		return null;
	}

	/** Reembolso total: deshabilita todas las tarjetas del pedido que sigan sin usar. */
	public static function disable_for_order( $order_ref ) {
		$order = self::order( $order_ref );
		if ( ! $order ) {
			return 0;
		}
		$count = 0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( self::is_gift_card_item( $item ) ) {
				$count += self::disable_unused_for_item( $order, $item, PHP_INT_MAX, 'Pedido reembolsado' );
			}
		}
		return $count;
	}

	/** Reembolso parcial: deshabilita tantas tarjetas sin usar como unidades reembolsadas. */
	public static function disable_for_refund( $order_id, $refund_id ) {
		$order  = self::order( $order_id );
		$refund = self::order( $refund_id );
		if ( ! $order || ! $refund ) {
			return 0;
		}
		$count = 0;
		foreach ( $refund->get_items( 'line_item' ) as $refund_item ) {
			$qty = abs( (int) $refund_item->get_quantity() );
			$original_id = (int) $refund_item->get_meta( '_refunded_item_id' );
			if ( $qty <= 0 || ! $original_id ) {
				continue;
			}
			$item = $order->get_item( $original_id );
			if ( $item && self::is_gift_card_item( $item ) ) {
				$count += self::disable_unused_for_item( $order, $item, $qty, 'Reembolso parcial' );
			}
		}
		return $count;
	}

	private static function disable_unused_for_item( $order, $item, $limit, $reason ) {
		$disabled = array();
		$used     = array();
		foreach ( Nakama_GC_Repository::by_order_item( $item->get_id() ) as $card ) {
			if ( count( $disabled ) >= $limit ) {
				break;
			}
			if ( 'disabled' === $card['status'] ) {
				continue;
			}
			$unused = 'active' === $card['status']
				&& Nakama_GC_Repository::money( $card['balance'] ) === Nakama_GC_Repository::money( $card['initial_amount'] );
			if ( ! $unused ) {
				$used[] = Nakama_GC_Codes::mask( $card['last4'] );
				continue;
			}
			if ( Nakama_GC_Repository::disable( $card['id'] ) ) {
				Nakama_GC_Repository::log( $card['id'], 'disable', 0, $card['balance'], $order->get_id(), $reason );
				$disabled[] = Nakama_GC_Codes::mask( $card['last4'] );
			}
		}
		if ( $disabled ) {
			$order->add_order_note( sprintf( 'Tarjetas de regalo deshabilitadas por reembolso: %s.', implode( ', ', $disabled ) ) );
		}
		if ( $used && count( $disabled ) < $limit ) {
			$order->add_order_note( sprintf( 'Estas tarjetas ya se usaron y siguen activas; revisa su saldo antes de cerrar el reembolso: %s.', implode( ', ', $used ) ) );
		}
		return count( $disabled );
	}
}
