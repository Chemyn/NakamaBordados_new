<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_salt( $scheme ) { return 'restock-test-salt'; }
function wp_unslash( $value ) { return $value; }
function wc_get_order( $id ) { return $GLOBALS['test_orders'][ $id ] ?? false; }
function wc_get_product( $id ) { return $GLOBALS['test_products'][ $id ] ?? false; }
function WC() { return $GLOBALS['test_woocommerce']; }
final class RestockCart {
    public $items = array();
    public function get_cart() { return $this->items; }
}

final class RestockProduct {
    private $name;
    private $style;
    private $parent;
    public function __construct( $name, $style = '', $parent = 0 ) {
        $this->name = $name;
        $this->style = $style;
        $this->parent = $parent;
    }
    public function get_name() { return $this->name; }
    public function get_attribute( $attribute ) { return 'pa_estilo' === $attribute ? $this->style : ''; }
    public function get_parent_id() { return $this->parent; }
}

final class RestockOrder {
    public $meta = array();
    public $fees = array();
    public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
    public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
    public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
    public function get_items( $type ) { return 'fee' === $type ? $this->fees : array(); }
}

final class RestockErrors {
    public $errors = array();
    public function add( $code, $message, $data ) { $this->errors[ $code ] = $data; }
}

function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function wp_date( $format, $timestamp ) { return gmdate( $format, $timestamp ); }
function get_option( $key ) { return 'date_format' === $key ? 'Y-m-d' : 'H:i'; }

function same( $expected, $actual, $message ) {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . "\n" . var_export( $actual, true ) );
    }
}

function must_accept() {
    $errors = new RestockErrors();
    Nakama_Checkout_Restock::validate( array(), $errors );
    return isset( $errors->errors['nakama_restock_required'] );
}

function checkbox_html() {
    ob_start();
    Nakama_Checkout_Restock::render();
    return ob_get_clean();
}

require dirname( __DIR__ ) . '/nakama-checkout-restock.php';

$test_woocommerce = (object) array( 'cart' => new RestockCart() );
$test_products = array( 3 => new RestockProduct( 'Diseño', 'Playera | Hoodie' ) );
$test_orders = array( 20 => new RestockOrder(), 21 => new RestockOrder() );
$test_orders[20]->meta['_nakama_quote_garment_models'] = array( 'Playera', 'Sudadera Cuello Redondo' );
$test_orders[21]->fees = array( new RestockProduct( 'Cotización NK-12 — Prendas Textiles (Hoodie, Negro, L - 1pz)' ) );
$shirt = array( 'data' => new RestockProduct( 'Diseño de hoodie', '', 3 ), 'variation' => array( 'attribute_pa_estilo' => 'playera' ), 'quantity' => 1 );
$hoodie = $shirt;
$hoodie['variation']['attribute_pa_estilo'] = 'hoodie';
$cart = WC()->cart;
$cart->items = array( 'shirt' => $shirt );
$_POST = array();
same( false, must_accept(), 'Only the chosen style should trigger the notice.' );
same( '', checkbox_html(), 'No checkbox is rendered without affected items.' );

$cart->items['hoodie'] = $hoodie;
same( true, must_accept(), 'The checkout requires acceptance for hoodies.' );
$html = checkbox_html();
same( true, strpos( $html, 'type="checkbox"' ) !== false && strpos( $html, 'name="nakama_restock_accept"' ) !== false, 'The checkbox is rendered for hoodies.' );
same( true, strpos( $html, 'nk-restock-summary' ) !== false && strpos( $html, 'nk-restock-detail' ) !== false, 'The one-line summary and the full notice are rendered.' );
same( true, strpos( $html, 'fecha de resurtido' ) !== false, 'The full notice text is available on hover.' );
same( false, strpos( $html, ' checked' ) !== false, 'The checkbox starts unchecked.' );
same( true, strpos( $html, 'aria-describedby="nk-restock-detail"' ) !== false, 'The full notice is tied to the checkbox for assistive technology.' );

$_POST = array( 'post_data' => 'billing_first_name=Ana&nakama_restock_accept=1&terms=on' );
same( true, strpos( checkbox_html(), ' checked' ) !== false, 'The checkbox stays checked after the checkout refreshes.' );
$_POST = array( 'post_data' => 'billing_first_name=Ana' );
same( false, strpos( checkbox_html(), ' checked' ) !== false, 'An unchecked checkbox stays unchecked after a refresh.' );

$_POST = array( 'nakama_restock_accept' => '0' );
same( true, must_accept(), 'Only the checked box unlocks the checkout.' );
$_POST = array( 'nakama_restock_accept' => '1' );
same( false, must_accept(), 'Acceptance unlocks the current checkout.' );

$order = new RestockOrder();
Nakama_Checkout_Restock::save_order( $order );
$accepted_at = $order->get_meta( '_nakama_restock_notice_accepted_at' );
same( true, is_int( $accepted_at ) && abs( time() - $accepted_at ) < 5, 'The order records the moment of acceptance.' );
ob_start();
Nakama_Checkout_Restock::show_order( $order );
$admin = ob_get_clean();
same( true, strpos( $admin, 'Aviso de resurtido aceptado' ) !== false && strpos( $admin, gmdate( 'Y-m-d H:i', $accepted_at ) ) !== false, 'The order details show the acceptance and time.' );

$cart->items = array( 'shirt' => $shirt );
same( false, must_accept(), 'Removing the last affected item removes the requirement.' );
Nakama_Checkout_Restock::save_order( $order );
same( '', $order->get_meta( '_nakama_restock_notice_accepted_at' ), 'A reused order with no affected items does not retain stale acceptance.' );

$_POST = array();
foreach ( array( 20, 21 ) as $quote_id ) {
    $cart->items = array( 'quote' => array( 'nakama_quote_order_id' => $quote_id, 'quantity' => 1 ) );
    same( true, must_accept(), 'Both structured and identifiable historical quotes are covered.' );
}

echo "Nakama checkout restock tests passed.\n";
