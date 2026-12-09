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
function check_ajax_referer( $action, $field, $die ) { return ( $_POST[ $field ] ?? '' ) === 'valid'; }

final class RestockAjaxResponse extends RuntimeException {
    public $data;
    public function __construct( $data, $status ) {
        parent::__construct( '', $status );
        $this->data = $data;
    }
}

function wp_send_json_error( $data, $status ) { throw new RestockAjaxResponse( $data, $status ); }
function wp_send_json_success( $data ) { throw new RestockAjaxResponse( $data, 200 ); }

final class RestockCart {
    public $items = array();
    public function get_cart() { return $this->items; }
}

final class RestockSession {
    public $id = 'first-session';
    public function get_customer_id() { return $this->id; }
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

function current_token() {
    $context = Nakama_Checkout_Restock::refresh_context( array() )['#nk-restock-context'];
    preg_match( '/data-cart="([^"]*)"/', $context, $match );
    return $match[1];
}

function accept_for( $cart, $nonce = 'valid' ) {
    $_POST = array( 'cart' => $cart, 'nonce' => $nonce );
    try {
        Nakama_Checkout_Restock::accept();
    } catch ( RestockAjaxResponse $response ) {
        return $response;
    }
    throw new RuntimeException( 'Expected a WooCommerce AJAX response.' );
}

function must_accept() {
    $errors = new RestockErrors();
    Nakama_Checkout_Restock::validate( array(), $errors );
    return isset( $errors->errors['nakama_restock_required'] );
}

require dirname( __DIR__ ) . '/nakama-checkout-restock.php';

$test_woocommerce = (object) array( 'cart' => new RestockCart(), 'session' => new RestockSession() );
$test_products = array( 3 => new RestockProduct( 'Diseño', 'Playera | Hoodie' ) );
$test_orders = array( 20 => new RestockOrder(), 21 => new RestockOrder() );
$test_orders[20]->meta['_nakama_quote_garment_models'] = array( 'Playera', 'Sudadera Cuello Redondo' );
$test_orders[21]->fees = array( new RestockProduct( 'Cotización NK-12 — Prendas Textiles (Hoodie, Negro, L - 1pz)' ) );
$shirt = array( 'data' => new RestockProduct( 'Diseño de hoodie', '', 3 ), 'variation' => array( 'attribute_pa_estilo' => 'playera' ), 'quantity' => 1 );
$hoodie = $shirt;
$hoodie['variation']['attribute_pa_estilo'] = 'hoodie';
$cart = WC()->cart;
$cart->items = array( 'shirt' => $shirt );
same( false, must_accept(), 'Only the chosen style should trigger the notice.' );

$cart->items['hoodie'] = $hoodie;
$token = current_token();
same( true, must_accept(), 'The checkout requires acceptance for hoodies.' );
same( 403, accept_for( $token, 'expired' )->getCode(), 'A stale nonce cannot accept the notice.' );
same( 409, accept_for( 'old-cart' )->getCode(), 'A stale cart cannot accept the notice.' );
$acknowledgement = accept_for( $token );
same( 200, $acknowledgement->getCode(), 'The current cart can accept the notice.' );
$_POST = array( 'nakama_restock_receipt' => $acknowledgement->data['receipt'] );
same( false, must_accept(), 'Acceptance unlocks the current checkout.' );
$order = new RestockOrder();
Nakama_Checkout_Restock::save_order( $order );
$accepted_at = $order->get_meta( '_nakama_restock_notice_accepted_at' );
same( (int) explode( '.', $_POST['nakama_restock_receipt'] )[0], $accepted_at, 'The order records the moment of acceptance.' );
ob_start();
Nakama_Checkout_Restock::show_order( $order );
$admin = ob_get_clean();
same( true, strpos( $admin, 'Aviso de resurtido aceptado' ) !== false && strpos( $admin, gmdate( 'Y-m-d H:i', $accepted_at ) ) !== false, 'The order details show the acceptance and time.' );

$cart->items['shirt']['quantity'] = 3;
same( false, must_accept(), 'An unaffected product can change without losing the acceptance.' );
$cart->items['hoodie']['quantity'] = 2;
same( true, must_accept(), 'Changing the affected quantity requires a new acceptance.' );
$cart->items = array( 'shirt' => $shirt, 'other-hoodie' => $hoodie );
same( true, must_accept(), 'A different affected variation requires a new acceptance.' );
$cart->items = array( 'hoodie' => $hoodie );
WC()->session->id = 'another-session';
same( true, must_accept(), 'The acceptance cannot be reused across customer sessions.' );
$cart->items = array( 'shirt' => $shirt );
same( false, must_accept(), 'Removing the last affected item removes the requirement.' );
Nakama_Checkout_Restock::save_order( $order );
same( '', $order->get_meta( '_nakama_restock_notice_accepted_at' ), 'A reused order with no affected items does not retain stale acceptance.' );

foreach ( array( 20, 21 ) as $quote_id ) {
    $cart->items = array( 'quote' => array( 'nakama_quote_order_id' => $quote_id, 'quantity' => 1 ) );
    same( true, must_accept(), 'Both structured and identifiable historical quotes are covered.' );
}

echo "Nakama checkout restock tests passed.\n";
