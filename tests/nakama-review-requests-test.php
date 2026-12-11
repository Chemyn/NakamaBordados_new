<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['test_options']   = array();
$GLOBALS['test_orders']    = array();
$GLOBALS['test_products']  = array();
$GLOBALS['test_scheduled'] = array();
$GLOBALS['test_sent']      = array();
$GLOBALS['test_mail_ok']   = true;

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function get_option( $key, $default = false ) { return $GLOBALS['test_options'][ $key ] ?? $default; }
function home_url( $path ) { return 'https://nakamabordados.com' . $path; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url( $value ) { return (string) $value; }
function wc_get_order( $id ) { return $GLOBALS['test_orders'][ $id ] ?? false; }
function wc_get_product( $id ) { return $GLOBALS['test_products'][ $id ] ?? false; }
function as_schedule_single_action( $timestamp, $hook, $args, $group, $unique ) {
    $GLOBALS['test_scheduled'][] = array( $timestamp, $hook, $args, $group );
    return 1;
}

final class ReviewMailer {
    public function wrap_message( $heading, $body ) { return '<h1>' . $heading . '</h1>' . $body; }
    public function send( $to, $subject, $message ) {
        $GLOBALS['test_sent'][] = array( $to, $subject, $message );
        return $GLOBALS['test_mail_ok'];
    }
}
final class ReviewWC {
    public function mailer() { return new ReviewMailer(); }
}
function WC() { return new ReviewWC(); }

final class ReviewProduct {
    public $meta = array();
    public function __construct( private int $id, private string $name, private string $slug, private int $parent = 0 ) {}
    public function get_id() { return $this->id; }
    public function get_parent_id() { return $this->parent; }
    public function get_name() { return $this->name; }
    public function get_slug() { return $this->slug; }
    public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
}

final class ReviewItem {
    public function __construct( private $product ) {}
    public function get_product() { return $this->product; }
}

final class ReviewOrder {
    public $meta  = array();
    public $notes = array();
    public $saves = 0;
    public function __construct( public string $status, public array $items, public string $email = 'cliente@example.com' ) {}
    public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
    public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
    public function save() { $this->saves++; }
    public function get_status() { return $this->status; }
    public function get_items( $type ) { return $this->items; }
    public function get_billing_email() { return $this->email; }
    public function get_billing_first_name() { return 'Ana'; }
    public function add_order_note( $note ) { $this->notes[] = $note; }
}

require dirname( __DIR__ ) . '/nakama-review-requests.php';

function same( $expected, $actual, $message ) {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . "\n" . var_export( $actual, true ) );
    }
}

function reset_state() {
    $GLOBALS['test_options']   = array();
    $GLOBALS['test_scheduled'] = array();
    $GLOBALS['test_sent']      = array();
    $GLOBALS['test_mail_ok']   = true;
}

// Productos: una playera variable (dos tallas), una gorra simple y una tarjeta de regalo.
$shirt = new ReviewProduct( 10, 'Levi Ackerman Look', 'levi-ackerman-look' );
$cap   = new ReviewProduct( 20, 'Gorra Ace', 'oversize-premium-240g-m%c2%b2' );
$gift  = new ReviewProduct( 30, 'Tarjeta de regalo', 'tarjeta-de-regalo' );
$gift->meta['_nakama_gift_card'] = 'yes';
$GLOBALS['test_products'] = array( 10 => $shirt, 20 => $cap, 30 => $gift );

$items = array(
    new ReviewItem( new ReviewProduct( 11, 'Levi M', '', 10 ) ),
    new ReviewItem( new ReviewProduct( 12, 'Levi L', '', 10 ) ),
    new ReviewItem( $cap ),
    new ReviewItem( new ReviewProduct( 31, 'Tarjeta $500', '', 30 ) ),
);

// 1) Programa una sola vez, con el retraso configurado.
reset_state();
$order = new ReviewOrder( 'completed', $items );
$GLOBALS['test_orders'][1] = $order;
$GLOBALS['test_options']['nakama_review_request_delay_days'] = '3';
$before = time();
same( true, nakama_review_request_schedule( 1 ), 'schedules on completion' );
same( false, nakama_review_request_schedule( 1 ), 'does not schedule twice' );
same( 1, count( $GLOBALS['test_scheduled'] ), 'one scheduled action' );
same( true, $GLOBALS['test_scheduled'][0][0] >= $before + 3 * DAY_IN_SECONDS, 'uses the configured delay' );
same( array( 1 ), $GLOBALS['test_scheduled'][0][2], 'passes the order id' );

// 2) Desactivado: no programa.
reset_state();
$GLOBALS['test_orders'][2] = new ReviewOrder( 'completed', $items );
$GLOBALS['test_options']['nakama_review_request_enabled'] = 'no';
same( false, nakama_review_request_schedule( 2 ), 'disabled option skips scheduling' );

// 3) Productos: sin repetir variaciones y sin tarjetas de regalo.
$products = nakama_review_request_products( $order );
same( 2, count( $products ), 'one entry per parent product, gift cards excluded' );
same( 'https://nakamabordados.com/producto/levi-ackerman-look/?resena=1', $products[0]['url'], 'static product link opens the review form' );
same( 'https://nakamabordados.com/product/?id=oversize-premium-240g-m%25c2%25b2&resena=1', $products[1]['url'], 'legacy link for non-simple slugs' );

// 4) Envío idempotente, con cupón opcional.
reset_state();
$GLOBALS['test_options']['nakama_review_request_coupon'] = ' gracias10 ';
same( true, nakama_review_request_send( 1 ), 'sends the email' );
same( false, nakama_review_request_send( 1 ), 'does not send twice' );
same( 1, count( $GLOBALS['test_sent'] ), 'one email' );
same( 'cliente@example.com', $GLOBALS['test_sent'][0][0], 'sent to the billing email' );
same( true, str_contains( $GLOBALS['test_sent'][0][2], 'GRACIAS10' ), 'mentions the coupon' );
same( true, str_contains( $GLOBALS['test_sent'][0][2], 'Hola Ana,' ), 'greets the customer' );
same( false, str_contains( $GLOBALS['test_sent'][0][2], 'Tarjeta de regalo' ), 'gift cards are not in the email' );
same( 1, count( $order->notes ), 'adds an order note' );

// 5) Pedido reembolsado o sin correo: no se envía.
reset_state();
$GLOBALS['test_orders'][3] = new ReviewOrder( 'refunded', $items );
same( false, nakama_review_request_send( 3 ), 'skips refunded orders' );
$GLOBALS['test_orders'][4] = new ReviewOrder( 'completed', $items, '' );
same( false, nakama_review_request_send( 4 ), 'skips orders without email' );

// 6) Si el correo falla, no se marca como enviado (se puede reintentar).
reset_state();
$GLOBALS['test_mail_ok'] = false;
$GLOBALS['test_orders'][5] = new ReviewOrder( 'completed', $items );
same( false, nakama_review_request_send( 5 ), 'reports failure' );
same( '', $GLOBALS['test_orders'][5]->get_meta( NAKAMA_REVIEW_REQUEST_SENT ), 'failed email is not marked as sent' );

echo "nakama-review-requests tests passed\n";
