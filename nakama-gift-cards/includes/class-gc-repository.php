<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Acceso a datos. Toda modificación de saldo es un UPDATE condicional en una
 * sola sentencia: si dos pedidos intentan usar el mismo saldo a la vez, solo
 * uno cumple la condición y el otro recibe 0 filas afectadas.
 */
class Nakama_GC_Repository {
	const STATUSES = array( 'inactive', 'active', 'disabled', 'depleted' );
	const TYPES    = array( 'digital', 'physical' );
	const TX_TYPES = array( 'issue', 'activate', 'redeem', 'release', 'adjust', 'disable' );

	public static function money( $amount ) {
		return round( (float) $amount, 2 );
	}

	private static function now() {
		return function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
	}

	/** Inserta una tarjeta. $code es el código en claro (solo para hash/cifrado). */
	public static function create( $code, array $data ) {
		global $wpdb;
		$canonical = Nakama_GC_Codes::normalize( $code );
		if ( '' === $canonical ) {
			return 0;
		}
		$now  = self::now();
		$type = isset( $data['type'] ) && in_array( $data['type'], self::TYPES, true ) ? $data['type'] : 'digital';
		$status = isset( $data['status'] ) && in_array( $data['status'], self::STATUSES, true ) ? $data['status'] : 'inactive';
		$amount = self::money( isset( $data['amount'] ) ? $data['amount'] : 0 );

		$row = array(
			'code_hash'       => Nakama_GC_Codes::hash( $canonical ),
			'code_enc'        => Nakama_GC_Codes::encrypt( $canonical ),
			'last4'           => Nakama_GC_Codes::last4( $canonical ),
			'type'            => $type,
			'status'          => $status,
			'initial_amount'  => $amount,
			'balance'         => $amount,
			'batch_id'        => isset( $data['batch_id'] ) ? (string) $data['batch_id'] : '',
			'order_id'        => isset( $data['order_id'] ) ? (int) $data['order_id'] : 0,
			'order_item_id'   => isset( $data['order_item_id'] ) ? (int) $data['order_item_id'] : 0,
			'purchaser_email' => isset( $data['purchaser_email'] ) ? (string) $data['purchaser_email'] : '',
			'recipient_name'  => isset( $data['recipient_name'] ) ? (string) $data['recipient_name'] : '',
			'recipient_email' => isset( $data['recipient_email'] ) ? (string) $data['recipient_email'] : '',
			'message'         => isset( $data['message'] ) ? (string) $data['message'] : '',
			'activated_at'    => 'active' === $status ? $now : null,
			'created_at'      => $now,
			'updated_at'      => $now,
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%f', '%f', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		$ok = $wpdb->insert( Nakama_GC_Installer::cards_table(), $row, $formats );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function find( $id ) {
		global $wpdb;
		$t = Nakama_GC_Installer::cards_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d LIMIT 1", (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	public static function find_by_code( $code ) {
		$canonical = Nakama_GC_Codes::normalize( $code );
		if ( '' === $canonical ) {
			return null;
		}
		return self::find_by_hash( Nakama_GC_Codes::hash( $canonical ) );
	}

	public static function find_by_hash( $hash ) {
		global $wpdb;
		$t = Nakama_GC_Installer::cards_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE code_hash = %s LIMIT 1", (string) $hash ), ARRAY_A );
		return $row ? $row : null;
	}

	public static function by_order( $order_id ) {
		global $wpdb;
		$t = Nakama_GC_Installer::cards_table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE order_id = %d ORDER BY id ASC", (int) $order_id ), ARRAY_A );
	}

	public static function by_order_item( $item_id ) {
		global $wpdb;
		$t = Nakama_GC_Installer::cards_table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE order_item_id = %d ORDER BY id ASC", (int) $item_id ), ARRAY_A );
	}

	/**
	 * Resta saldo solo si alcanza. Devuelve el saldo restante o false si la
	 * tarjeta no está activa o el saldo ya no cubre el monto.
	 */
	public static function debit( $id, $amount ) {
		global $wpdb;
		$amount = self::money( $amount );
		if ( $amount <= 0 ) {
			return false;
		}
		$t   = Nakama_GC_Installer::cards_table();
		$now = self::now();
		$affected = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET balance = balance - %f, updated_at = %s WHERE id = %d AND status = 'active' AND balance >= %f",
			$amount, $now, (int) $id, $amount
		) );
		if ( 1 !== (int) $affected ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET status = 'depleted', updated_at = %s WHERE id = %d AND status = 'active' AND balance <= 0",
			$now, (int) $id
		) );
		$card = self::find( $id );
		return $card ? self::money( $card['balance'] ) : 0.0;
	}

	/** Devuelve saldo (liberación de un canje). Reactiva si estaba agotada. */
	public static function credit( $id, $amount ) {
		global $wpdb;
		$amount = self::money( $amount );
		if ( $amount <= 0 ) {
			return false;
		}
		$t   = Nakama_GC_Installer::cards_table();
		$now = self::now();
		$affected = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET balance = balance + %f, updated_at = %s WHERE id = %d",
			$amount, $now, (int) $id
		) );
		if ( 1 !== (int) $affected ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET status = 'active', updated_at = %s WHERE id = %d AND status = 'depleted' AND balance > 0",
			$now, (int) $id
		) );
		$card = self::find( $id );
		return $card ? self::money( $card['balance'] ) : 0.0;
	}

	/** Ajuste manual (positivo o negativo) sin dejar saldo negativo. */
	public static function adjust( $id, $delta ) {
		global $wpdb;
		$delta = self::money( $delta );
		if ( 0.0 === $delta ) {
			return false;
		}
		$t   = Nakama_GC_Installer::cards_table();
		$now = self::now();
		$affected = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET balance = balance + %f, updated_at = %s WHERE id = %d AND balance + %f >= 0 AND status IN ('active','depleted')",
			$delta, $now, (int) $id, $delta
		) );
		if ( 1 !== (int) $affected ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET status = 'depleted', updated_at = %s WHERE id = %d AND status = 'active' AND balance <= 0",
			$now, (int) $id
		) );
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET status = 'active', updated_at = %s WHERE id = %d AND status = 'depleted' AND balance > 0",
			$now, (int) $id
		) );
		$card = self::find( $id );
		return $card ? self::money( $card['balance'] ) : 0.0;
	}

	/** Activa una tarjeta física inactiva con su monto. Solo una vez. */
	public static function activate( $id, $amount ) {
		global $wpdb;
		$amount = self::money( $amount );
		if ( $amount <= 0 ) {
			return false;
		}
		$t   = Nakama_GC_Installer::cards_table();
		$now = self::now();
		$affected = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET status = 'active', initial_amount = %f, balance = %f, activated_at = %s, updated_at = %s WHERE id = %d AND status = 'inactive'",
			$amount, $amount, $now, $now, (int) $id
		) );
		return 1 === (int) $affected;
	}

	public static function disable( $id ) {
		global $wpdb;
		$t = Nakama_GC_Installer::cards_table();
		$affected = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET status = 'disabled', updated_at = %s WHERE id = %d AND status <> 'disabled'",
			self::now(), (int) $id
		) );
		return 1 === (int) $affected;
	}

	public static function log( $card_id, $type, $amount, $balance_after, $order_id = 0, $note = '', $user_id = null ) {
		global $wpdb;
		if ( ! in_array( $type, self::TX_TYPES, true ) ) {
			return 0;
		}
		if ( null === $user_id ) {
			$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		}
		$ok = $wpdb->insert(
			Nakama_GC_Installer::tx_table(),
			array(
				'card_id'       => (int) $card_id,
				'type'          => $type,
				'amount'        => self::money( $amount ),
				'balance_after' => self::money( $balance_after ),
				'order_id'      => (int) $order_id,
				'user_id'       => (int) $user_id,
				'note'          => (string) $note,
				'created_at'    => self::now(),
			),
			array( '%d', '%s', '%f', '%f', '%d', '%d', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function transactions( $card_id ) {
		global $wpdb;
		$tx = Nakama_GC_Installer::tx_table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$tx} WHERE card_id = %d ORDER BY id DESC", (int) $card_id ), ARRAY_A );
	}

	/**
	 * Listado del admin. $args: search (últimos 4 o correo), status, type,
	 * page, per_page. Devuelve array( rows, total ).
	 */
	public static function search( array $args ) {
		global $wpdb;
		$t      = Nakama_GC_Installer::cards_table();
		$where  = array( '1=1' );
		$params = array();

		$search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		if ( '' !== $search ) {
			if ( false !== strpos( $search, '@' ) ) {
				$like     = '%' . $wpdb->esc_like( $search ) . '%';
				$where[]  = '(purchaser_email LIKE %s OR recipient_email LIKE %s)';
				$params[] = $like;
				$params[] = $like;
			} else {
				$where[]  = 'last4 = %s';
				$params[] = substr( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $search ) ), -4 );
			}
		}
		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['type'] ) && in_array( $args['type'], self::TYPES, true ) ) {
			$where[]  = 'type = %s';
			$params[] = $args['type'];
		}
		if ( ! empty( $args['batch_id'] ) ) {
			$where[]  = 'batch_id = %s';
			$params[] = (string) $args['batch_id'];
		}

		$per_page = isset( $args['per_page'] ) ? max( 1, min( 200, (int) $args['per_page'] ) ) : 25;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$offset   = ( $page - 1 ) * $per_page;
		$sql_where = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$t} WHERE {$sql_where}";
		$list_sql  = "SELECT * FROM {$t} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d";

		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );

		return array( $rows, $total );
	}
}
