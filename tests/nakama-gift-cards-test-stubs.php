<?php
/**
 * Stubs compartidos por las pruebas de nakama-gift-cards.
 *
 * Incluye un $wpdb falso que interpreta las sentencias que usa el
 * repositorio (UPDATE ... SET ... WHERE con condiciones AND), de modo que las
 * pruebas de "descuento atómico" ejercitan la condición real del SQL
 * (balance >= monto) en lugar de un doble que siempre dice que sí.
 */
declare(strict_types=1);

if ( isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) {
	echo "Stubs compartidos de nakama-gift-cards (sin pruebas propias).\n";
	exit( 0 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'AUTH_KEY', 'test-auth-key' );
define( 'NAKAMA_GC_VERSION', 'test' );
define( 'NAKAMA_GC_PATH', dirname( __DIR__ ) . '/nakama-gift-cards/' );
define( 'NAKAMA_GC_URL', 'https://example.test/wp-content/plugins/nakama-gift-cards/' );

$_SERVER['REMOTE_ADDR'] = '203.0.113.10';

/* -------------------------------------------------------------------------
 * WordPress
 * ----------------------------------------------------------------------- */
$gc_actions = array();
$gc_fired   = array();
$gc_options = array();
$gc_transients = array();
$gc_post_meta  = array();
$gc_post_parent = array();
$gc_notices = array();
$gc_orders  = array();
$gc_user_id = 0;

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	global $gc_actions;
	$gc_actions[ $hook ][] = array( 'callback' => $callback, 'priority' => $priority );
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) { add_action( $hook, $callback, $priority, $accepted_args ); }
function do_action( $hook, ...$args ) {
	global $gc_fired;
	$gc_fired[ $hook ][] = $args;
}
function apply_filters( $hook, $value ) { return $value; }
function get_option( $key, $fallback = false ) {
	global $gc_options;
	return array_key_exists( $key, $gc_options ) ? $gc_options[ $key ] : $fallback;
}
function update_option( $key, $value, $autoload = null ) {
	global $gc_options;
	$gc_options[ $key ] = $value;
	return true;
}
function add_option( $key, $value = '', $deprecated = '', $autoload = 'yes' ) {
	global $gc_options;
	if ( array_key_exists( $key, $gc_options ) ) {
		return false;
	}
	$gc_options[ $key ] = $value;
	return true;
}
function delete_option( $key ) {
	global $gc_options;
	unset( $gc_options[ $key ] );
	return true;
}
function get_transient( $key ) {
	global $gc_transients;
	return array_key_exists( $key, $gc_transients ) ? $gc_transients[ $key ] : false;
}
function set_transient( $key, $value, $ttl = 0 ) {
	global $gc_transients;
	$gc_transients[ $key ] = $value;
	return true;
}
function delete_transient( $key ) {
	global $gc_transients;
	unset( $gc_transients[ $key ] );
	return true;
}
function current_time( $type, $gmt = false ) { return gmdate( 'Y-m-d H:i:s' ); }
function get_current_user_id() { global $gc_user_id; return $gc_user_id; }
function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
function get_post_meta( $post_id, $key = '', $single = false ) {
	global $gc_post_meta;
	return isset( $gc_post_meta[ (int) $post_id ][ $key ] ) ? $gc_post_meta[ (int) $post_id ][ $key ] : '';
}
function wp_get_post_parent_id( $post_id ) {
	global $gc_post_parent;
	return isset( $gc_post_parent[ (int) $post_id ] ) ? $gc_post_parent[ (int) $post_id ] : 0;
}
$gc_terms = array();
function has_term( $term, $taxonomy, $product_id ) {
	global $gc_terms;
	return in_array( $term, $gc_terms[ (int) $product_id ] ?? array(), true );
}
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_email( $value ) { return trim( (string) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_title( $value ) { return preg_replace( '/[^a-z0-9\-]/', '', strtolower( (string) $value ) ); }
function is_email( $value ) { return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ? $value : false; }
function wp_unslash( $value ) { return $value; }
function absint( $value ) { return abs( (int) $value ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return (string) $value; }
function is_admin() { return false; }
function wc_add_notice( $message, $type = 'success' ) {
	global $gc_notices;
	$gc_notices[] = array( $type, $message );
}
function wc_get_order( $id ) {
	global $gc_orders;
	return isset( $gc_orders[ (int) $id ] ) ? $gc_orders[ (int) $id ] : false;
}

/* -------------------------------------------------------------------------
 * $wpdb falso con intérprete mínimo de SQL
 * ----------------------------------------------------------------------- */
final class GC_Fake_Wpdb {
	public $prefix    = 'wp_';
	public $tables    = array();
	public $auto      = array();
	public $insert_id = 0;
	public $queries   = array();
	public $unique    = array( 'wp_nakama_gift_cards' => array( 'code_hash' ) );

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback( '/%[dfs]/', function ( $m ) use ( &$args, &$i ) {
			$value = $args[ $i++ ];
			if ( '%d' === $m[0] ) {
				return (string) (int) $value;
			}
			if ( '%f' === $m[0] ) {
				return sprintf( '%F', (float) $value );
			}
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $query );
	}

	public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
	public function get_charset_collate() { return ''; }

	private static function store( $value ) {
		if ( null === $value ) {
			return null;
		}
		if ( is_float( $value ) ) {
			return number_format( $value, 2, '.', '' );
		}
		return (string) $value;
	}

	public function insert( $table, array $data, $format = null ) {
		foreach ( isset( $this->unique[ $table ] ) ? $this->unique[ $table ] : array() as $col ) {
			foreach ( isset( $this->tables[ $table ] ) ? $this->tables[ $table ] : array() as $row ) {
				if ( isset( $data[ $col ] ) && $row[ $col ] === (string) $data[ $col ] ) {
					return false;
				}
			}
		}
		$this->auto[ $table ] = ( isset( $this->auto[ $table ] ) ? $this->auto[ $table ] : 0 ) + 1;
		$id = $this->auto[ $table ];
		$row = array( 'id' => (string) $id );
		foreach ( $data as $key => $value ) {
			$row[ $key ] = self::store( $value );
		}
		$this->tables[ $table ][ $id ] = $row;
		$this->insert_id = $id;
		return 1;
	}

	private function value( $expr, array $row ) {
		$expr = trim( $expr );
		if ( preg_match( "/^'(.*)'$/s", $expr, $m ) ) {
			return str_replace( "''", "'", $m[1] );
		}
		if ( is_numeric( $expr ) ) {
			return (float) $expr;
		}
		if ( preg_match( '/^(\w+)\s*([+-])\s*(-?[\d.]+)$/', $expr, $m ) ) {
			$base = (float) $row[ $m[1] ];
			return '+' === $m[2] ? $base + (float) $m[3] : $base - (float) $m[3];
		}
		if ( preg_match( '/^\w+$/', $expr ) ) {
			return $row[ $expr ];
		}
		throw new RuntimeException( 'Expresión SQL no soportada en el stub: ' . $expr );
	}

	private function matches( $where, array $row ) {
		if ( null === $where || '' === trim( $where ) ) {
			return true;
		}
		foreach ( preg_split( '/\s+AND\s+/', trim( $where ) ) as $cond ) {
			$cond = trim( $cond );
			if ( '1=1' === $cond ) {
				continue;
			}
			if ( preg_match( '/^(\w+)\s+IN\s+\((.+)\)$/', $cond, $m ) ) {
				$values = array_map( function ( $v ) { return trim( trim( $v ), "'" ); }, explode( ',', $m[2] ) );
				if ( ! in_array( (string) $row[ $m[1] ], $values, true ) ) {
					return false;
				}
				continue;
			}
			if ( ! preg_match( '/^(.+?)\s*(>=|<=|<>|=|>|<)\s*(.+)$/', $cond, $m ) ) {
				throw new RuntimeException( 'Condición SQL no soportada en el stub: ' . $cond );
			}
			$left  = $this->value( $m[1], $row );
			$right = $this->value( $m[3], $row );
			if ( is_numeric( $left ) && is_numeric( $right ) ) {
				$left  = round( (float) $left, 2 );
				$right = round( (float) $right, 2 );
			} else {
				$left  = (string) $left;
				$right = (string) $right;
			}
			switch ( $m[2] ) {
				case '=':  $ok = $left == $right; break; // phpcs:ignore
				case '<>': $ok = $left != $right; break; // phpcs:ignore
				case '>=': $ok = $left >= $right; break;
				case '<=': $ok = $left <= $right; break;
				case '>':  $ok = $left > $right; break;
				default:   $ok = $left < $right;
			}
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}

	public function query( $sql ) {
		$this->queries[] = $sql;
		if ( ! preg_match( '/^UPDATE (\w+) SET (.+?) WHERE (.+)$/s', trim( $sql ), $m ) ) {
			throw new RuntimeException( 'Consulta no soportada en el stub: ' . $sql );
		}
		$table = $m[1];
		$sets  = preg_split( '/,\s*(?=\w+\s*=)/', $m[2] );
		$affected = 0;
		foreach ( isset( $this->tables[ $table ] ) ? $this->tables[ $table ] : array() as $id => $row ) {
			if ( ! $this->matches( $m[3], $row ) ) {
				continue;
			}
			$new = $row;
			foreach ( $sets as $set ) {
				list( $col, $expr ) = array_map( 'trim', explode( '=', $set, 2 ) );
				$value = $this->value( $expr, $row );
				$new[ $col ] = is_float( $value ) ? number_format( round( $value, 2 ), 2, '.', '' ) : (string) $value;
			}
			$this->tables[ $table ][ $id ] = $new;
			$affected++;
		}
		return $affected;
	}

	private function select( $sql ) {
		if ( ! preg_match( '/^SELECT (\*|COUNT\(\*\)) FROM (\w+)(?: WHERE (.+?))?(?: ORDER BY (\w+) (ASC|DESC))?(?: LIMIT (\d+))?(?: OFFSET (\d+))?$/s', trim( $sql ), $m ) ) {
			throw new RuntimeException( 'SELECT no soportado en el stub: ' . $sql );
		}
		$rows = array();
		foreach ( isset( $this->tables[ $m[2] ] ) ? $this->tables[ $m[2] ] : array() as $row ) {
			if ( $this->matches( isset( $m[3] ) ? $m[3] : '', $row ) ) {
				$rows[] = $row;
			}
		}
		if ( ! empty( $m[4] ) ) {
			$col = $m[4];
			$dir = $m[5];
			usort( $rows, function ( $a, $b ) use ( $col, $dir ) {
				$cmp = (float) $a[ $col ] <=> (float) $b[ $col ];
				return 'DESC' === $dir ? -$cmp : $cmp;
			} );
		}
		if ( ! empty( $m[7] ) ) {
			$rows = array_slice( $rows, (int) $m[7] );
		}
		if ( ! empty( $m[6] ) ) {
			$rows = array_slice( $rows, 0, (int) $m[6] );
		}
		return array( '*' === $m[1] ? $rows : array( array( 'count' => (string) count( $rows ) ) ) );
	}

	public function get_row( $sql, $output = null ) {
		list( $rows ) = $this->select( $sql );
		return $rows ? $rows[0] : null;
	}

	public function get_results( $sql, $output = null ) {
		list( $rows ) = $this->select( $sql );
		return $rows;
	}

	public function get_var( $sql ) {
		list( $rows ) = $this->select( $sql );
		return $rows ? reset( $rows[0] ) : null;
	}

	/** Ayuda de prueba: fila de una tarjeta por ID. */
	public function card( $id ) {
		return $this->tables['wp_nakama_gift_cards'][ (int) $id ];
	}

	public function tx( $type = null ) {
		$rows = array_values( isset( $this->tables['wp_nakama_gift_card_tx'] ) ? $this->tables['wp_nakama_gift_card_tx'] : array() );
		if ( null === $type ) {
			return $rows;
		}
		return array_values( array_filter( $rows, function ( $row ) use ( $type ) { return $row['type'] === $type; } ) );
	}
}

$wpdb = new GC_Fake_Wpdb();

/* -------------------------------------------------------------------------
 * WooCommerce
 * ----------------------------------------------------------------------- */
final class GC_Fake_Session {
	public $values = array();
	public $customer_id = 'session-1';
	public function get( $key, $fallback = null ) { return array_key_exists( $key, $this->values ) ? $this->values[ $key ] : $fallback; }
	public function set( $key, $value ) { $this->values[ $key ] = $value; }
	public function get_customer_id() { return $this->customer_id; }
}

final class GC_Fake_Fees {
	public $fees = array();
	public function add_fee( array $fee ) {
		$this->fees[ $fee['id'] ] = (object) $fee;
		return $this->fees[ $fee['id'] ];
	}
}

final class GC_Fake_Cart {
	public $items = array();
	public $contents_total = 0.0;
	public $contents_tax = 0.0;
	public $shipping_total = 0.0;
	public $shipping_tax = 0.0;
	public $fees;
	public function __construct() { $this->fees = new GC_Fake_Fees(); }
	public function get_cart() { return $this->items; }
	public function get_cart_contents_total() { return $this->contents_total; }
	public function get_cart_contents_tax() { return $this->contents_tax; }
	public function get_shipping_total() { return $this->shipping_total; }
	public function get_shipping_tax() { return $this->shipping_tax; }
	public function get_fees() { return $this->fees->fees; }
	public function fees_api() { return $this->fees; }
	public function add_fee( $name, $amount ) { $this->fees->add_fee( array( 'id' => sanitize_title( $name ), 'name' => $name, 'amount' => $amount ) ); }
	public function calculate_totals() {}
	public function get_total( $context = 'view' ) {
		$total = $this->contents_total + $this->shipping_total;
		foreach ( $this->fees->fees as $fee ) {
			$total += $fee->amount;
		}
		return $total;
	}
}

final class GC_Fake_WooCommerce {
	public $session;
	public $cart;
	public $customer = null;
	public function __construct() {
		$this->session = new GC_Fake_Session();
		$this->cart    = new GC_Fake_Cart();
	}
}

$gc_wc = new GC_Fake_WooCommerce();
function WC() { global $gc_wc; return $gc_wc; }

final class GC_Fake_Product {
	public $id;
	public $meta = array();
	public $parent_id = 0;
	public $price = 0.0;
	public function __construct( $id, array $meta = array(), $parent_id = 0, $price = 0.0 ) {
		$this->id = $id;
		$this->meta = $meta;
		$this->parent_id = $parent_id;
		$this->price = $price;
	}
	public function get_id() { return $this->id; }
	public function get_meta( $key ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function get_parent_id() { return $this->parent_id; }
	public function get_regular_price() { return (string) $this->price; }
	public function get_price() { return $this->price; }
}

final class GC_Fake_Item {
	public $id;
	public $quantity;
	public $meta = array();
	public $product = null;
	public $product_id = 0;
	public $subtotal = 0.0;
	public $total = 0.0;
	public $saves = 0;
	public function __construct( $id, $quantity = 1, array $meta = array() ) {
		$this->id = $id;
		$this->quantity = $quantity;
		$this->meta = $meta;
	}
	public function get_id() { return $this->id; }
	public function get_quantity() { return $this->quantity; }
	public function get_meta( $key ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function add_meta_data( $key, $value, $unique = false ) { $this->meta[ $key ] = $value; }
	public function save() { $this->saves++; return $this->id; }
	public function get_product() { return $this->product; }
	public function get_product_id() { return $this->product_id; }
	public function get_subtotal() { return $this->subtotal; }
	public function get_total() { return $this->total; }
}

final class GC_Fake_Order {
	public $id;
	public $status;
	public $meta = array();
	public $items = array( 'line_item' => array(), 'fee' => array() );
	public $notes = array();
	public $billing_email = 'compra@example.test';
	public $billing_first = 'Ana';
	public $billing_last = 'Pérez';
	public $customer_id = 0;
	public $total = 0.0;
	public $saves = 0;
	public function __construct( $id, $status = 'pending' ) {
		global $gc_orders;
		$this->id = $id;
		$this->status = $status;
		$gc_orders[ $id ] = $this;
	}
	public function get_id() { return $this->id; }
	public function get_order_number() { return (string) $this->id; }
	public function get_status() { return $this->status; }
	public function has_status( $statuses ) { return in_array( $this->status, (array) $statuses, true ); }
	public function get_meta( $key ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
	public function save() { $this->saves++; return $this->id; }
	public function add_order_note( $note ) { $this->notes[] = $note; }
	public function get_items( $type = 'line_item' ) { return isset( $this->items[ $type ] ) ? $this->items[ $type ] : array(); }
	public function get_item( $id ) {
		foreach ( $this->items as $items ) {
			foreach ( $items as $item ) {
				if ( $item->get_id() === (int) $id ) {
					return $item;
				}
			}
		}
		return false;
	}
	public function get_qty_refunded_for_item( $item_id ) { return 0; }
	public function get_billing_email() { return $this->billing_email; }
	public function get_billing_first_name() { return $this->billing_first; }
	public function get_billing_last_name() { return $this->billing_last; }
	public function get_customer_id() { return $this->customer_id; }
	public function get_total() { return $this->total; }
}

/* -------------------------------------------------------------------------
 * Ayudas de prueba
 * ----------------------------------------------------------------------- */
function gc_assert_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( sprintf(
			"%s\nExpected: %s\nActual: %s",
			$message,
			var_export( $expected, true ),
			var_export( $actual, true )
		) );
	}
}

function gc_assert_true( $condition, $message ) {
	gc_assert_same( true, (bool) $condition, $message );
}

/** Reinicia base de datos, sesión, carrito, opciones y avisos entre escenarios. */
function gc_reset() {
	global $wpdb, $gc_wc, $gc_options, $gc_transients, $gc_notices, $gc_fired, $gc_orders;
	$wpdb          = new GC_Fake_Wpdb();
	$gc_wc         = new GC_Fake_WooCommerce();
	$gc_options    = array();
	$gc_transients = array();
	$gc_notices    = array();
	$gc_fired      = array();
	$gc_orders     = array();
}

function gc_load_plugin() {
	foreach ( array( 'installer', 'codes', 'repository', 'product', 'purchase', 'issuance', 'emails', 'checkout', 'admin', 'rest' ) as $name ) {
		require_once NAKAMA_GC_PATH . 'includes/class-gc-' . $name . '.php';
	}
}

/** Crea una tarjeta activa y devuelve array( id, código ). */
function gc_make_card( $amount, $status = 'active', $type = 'digital' ) {
	$code = Nakama_GC_Codes::generate();
	$id   = Nakama_GC_Repository::create( $code, array( 'type' => $type, 'status' => $status, 'amount' => $amount ) );
	return array( $id, $code );
}
