<?php
declare(strict_types=1);

require __DIR__ . '/nakama-gift-cards-test-stubs.php';
gc_load_plugin();

// Stubs mínimos que necesita Nakama_Context::build().
class Nakama_Discount_Codes {
	const SESSION_UNLOCKED_ID = 'nakama_unlocked_public_code_id';
}
class Nakama_Settings {
	public static function get( $key, $fallback = null ) {
		return 'special_3x2_categories' === $key ? array( 'bordados' ) : $fallback;
	}
}
final class Nakama_Affiliates_Domain {
	public static function money( $amount ) { return round( (float) $amount, 2 ); }
}

require dirname( __DIR__ ) . '/nakama-discounts/includes/class-context.php';
require dirname( __DIR__ ) . '/nakama-affiliates/includes/class-affiliates-orders.php';

/** Producto con precio para el carrito de discounts. */
final class GC_Priced_Product {
	public function __construct( private float $price ) {}
	public function get_price() { return $this->price; }
}

final class GC_Context_Cart {
	public function get_subtotal() { return 2950.0; }
	public function get_cart() {
		return array(
			array( 'product_id' => 10, 'quantity' => 2, 'line_subtotal' => 900.0, 'data' => new GC_Priced_Product( 450.0 ) ),
			array( 'product_id' => 50, 'quantity' => 1, 'line_subtotal' => 2000.0, 'data' => new GC_Priced_Product( 2000.0 ) ),
			array( 'product_id' => 11, 'quantity' => 1, 'line_subtotal' => 50.0, 'data' => new GC_Priced_Product( 50.0 ) ),
		);
	}
}

$gc_post_meta[50]['_nakama_gift_card'] = 'yes';
$gc_terms[10] = array( 'bordados' );
$gc_terms[50] = array( 'bordados' ); // aunque se asigne a una categoría 3x2
$gc_terms[11] = array( 'lisas' );

/* -------------------------------------------------------------------------
 * Discounts: las tarjetas no reciben descuentos
 * ----------------------------------------------------------------------- */
$context = Nakama_Context::build( new GC_Context_Cart() );
gc_assert_same( 2950.0, $context->subtotal, 'The full subtotal still includes the gift card.' );
gc_assert_same( 900.0, $context->eligible_subtotal, 'The gift card line is excluded from the discount base (alongside the existing lisas exclusion).' );
gc_assert_same( array( 450.0, 450.0 ), $context->threexthree_prices, 'Gift cards never count toward 3x2, even inside a 3x2 category.' );

/* -------------------------------------------------------------------------
 * Afiliados: las tarjetas no generan comisión
 * ----------------------------------------------------------------------- */
final class GC_Affiliate_Line {
	public function __construct( private float $subtotal, private array $meta = array(), private int $product_id = 0 ) {}
	public function get_subtotal() { return $this->subtotal; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function get_product_id() { return $this->product_id; }
}
final class GC_Affiliate_Order {
	public function __construct( private array $lines ) {}
	public function get_items( $type = 'line_item' ) { return 'line_item' === $type ? $this->lines : array(); }
}

$order = new GC_Affiliate_Order( array(
	new GC_Affiliate_Line( 900.0, array(), 10 ),
	new GC_Affiliate_Line( 500.0, array( '_nakama_gift_card' => 'yes' ), 99 ),
	new GC_Affiliate_Line( 2000.0, array(), 50 ),
) );
gc_assert_same( 900.0, Nakama_Affiliates_Orders::eligible_subtotal( $order ), 'Affiliate commission bases skip gift card lines (by line meta or by product meta).' );

/* -------------------------------------------------------------------------
 * Detección del producto
 * ----------------------------------------------------------------------- */
$gc_post_parent[51] = 50;
gc_assert_same( true, Nakama_GC_Product::is_gift_card_product( 50 ), 'The parent product is detected by ID.' );
gc_assert_same( true, Nakama_GC_Product::is_gift_card_product( 51 ), 'A variation is detected through its parent.' );
gc_assert_same( false, Nakama_GC_Product::is_gift_card_product( 10 ), 'Regular garments are not gift cards.' );
gc_assert_same( true, Nakama_GC_Product::is_gift_card_product( new GC_Fake_Product( 51, array(), 50 ) ), 'A variation object is detected through its parent.' );
gc_assert_same( 1000.0, Nakama_GC_Product::amount_for( new GC_Fake_Product( 52, array( '_nakama_gc_amount' => '1000' ), 50, 999.0 ) ), 'The face amount comes from the variation meta.' );
gc_assert_same( '$1,000', Nakama_GC_Product::amount_label( 1000 ), 'Amounts are labeled in Mexican format.' );

echo "PHP Nakama Gift Cards exclusion tests passed.\n";
