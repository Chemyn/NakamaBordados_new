<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'NAKAMA_DISC_CODES_OPTION', 'nakama_discount_codes' );

$registered_actions = array();
$removed_actions = array();
$fired_actions = array();
$test_discount_options = array(
	NAKAMA_DISC_CODES_OPTION => array(
		'version' => 2,
		'items' => array(
			'manual-combo' => array(
				'id' => 'manual-combo', 'code' => 'MANUAL15', 'rate' => 0.15,
				'enabled' => 'yes', 'start' => '', 'end' => '',
				'allow_modifiers' => 'yes', 'entry_mode' => 'manual',
			),
			'duplicate-code' => array(
				'id' => 'duplicate-code', 'code' => 'DUPLICATE', 'rate' => 0.20,
				'enabled' => 'yes', 'start' => '', 'end' => '',
				'allow_modifiers' => 'no', 'entry_mode' => 'manual',
			),
		),
	),
);

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	global $registered_actions;
	$registered_actions[ $hook ][] = $callback;
}
function remove_action( $hook, $callback, $priority = 10 ) {
	global $removed_actions;
	$removed_actions[] = array( $hook, $callback, $priority );
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
function do_action( $hook ) {
	global $fired_actions;
	$args = func_get_args();
	array_shift( $args );
	$fired_actions[ $hook ][] = $args;
}
function get_current_user_id() { return 0; }
function has_term( $term, $taxonomy, $product_id ) { return false; }
function get_post_meta( $post_id, $key = '', $single = false ) { return ''; }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function wp_unslash( $value ) { return $value; }
function wp_slash( $value ) { return $value; }
function __( $text, $domain = null ) { return $text; }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = null ) { return esc_html( $text ); }
function esc_html_e( $text, $domain = null ) { echo esc_html( $text ); }
function wp_kses_post( $value ) { return (string) $value; }
function wc_price( $amount ) { return '$' . number_format( (float) $amount, 2 ); }
function get_option( $key, $fallback = false ) {
	global $test_discount_options;
	return array_key_exists( $key, $test_discount_options ) ? $test_discount_options[ $key ] : $fallback;
}
function update_option( $key, $value ) {
	global $test_discount_options;
	$test_discount_options[ $key ] = $value;
	return true;
}
function current_datetime() { return new DateTimeImmutable( '2026-09-23 12:00:00', new DateTimeZone( 'UTC' ) ); }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function apply_filters( $hook, $value ) { return $value; }
function is_checkout() { return true; }
function is_wc_endpoint_url( $endpoint = '' ) { return false; }

class WC_Coupon {
	private $code;
	public function __construct( $code ) { $this->code = strtoupper( trim( (string) $code ) ); }
	public function get_id() { return in_array( $this->code, array( 'NATIVE20', 'DUPLICATE' ), true ) ? 99 : 0; }
	public function is_valid() { return (bool) $this->get_id(); }
}

final class Nakama_Affiliates_Codes {
	public static function resolve( $code ) {
		$code = strtoupper( trim( (string) $code ) );
		if ( 'AFFILIATE10' !== $code ) {
			return array( 'valid' => false );
		}
		return array(
			'valid' => true,
			'code' => $code,
			'profile' => array( 'id' => 7 ),
		);
	}
}

final class Nakama_Affiliates_Discounts {
	public static $selected = '';
	public static function select_code( $code, $source = 'manual' ) {
		self::$selected = strtoupper( trim( (string) $code ) );
		return array( 'success' => true, 'code' => self::$selected, 'source' => $source );
	}
}

class Nakama_Settings {
	public static $values = array(
		'transfer_enabled' => 'yes',
		'transfer_rate'    => 0.05,
	);
	public static function get( $key, $fallback = null ) {
		if ( 'special_3x2_categories' === $key ) {
			return array();
		}
		if ( 'special_auto_if_better' === $key ) {
			return 'no';
		}
		return array_key_exists( $key, self::$values ) ? self::$values[ $key ] : $fallback;
	}
	public static function amount( $key ) { return 0.0; }
	public static function pct( $rate ) { return (string) ( (float) $rate * 100 ) . '%'; }
}

class Nakama_Campaigns {
	public static function special_10_active() { return false; }
	public static function special_3x2_active() { return false; }
}

class Nakama_Customer_History {
	public static function get_welcome_tier( $customer_id, $email ) { return null; }
}

final class FakeDiscountSession {
	public $values = array();
	public function get( $key, $fallback = '' ) {
		return array_key_exists( $key, $this->values ) ? $this->values[ $key ] : $fallback;
	}
	public function set( $key, $value ) { $this->values[ $key ] = $value; }
}

final class FakeDiscountCart {
	public $coupons = array( 'RECUPERA20' );
	public $remove_calls = 0;
	public $calculate_calls = 0;
	public function get_subtotal() { return 1000.0; }
	public function get_cart() {
		return array( array( 'product_id' => 10, 'line_subtotal' => 1000.0, 'quantity' => 1 ) );
	}
	public function get_applied_coupons() { return $this->coupons; }
	public function get_discount_total() { return 200.0; }
	public function remove_coupons() {
		$this->coupons = array();
		$this->remove_calls++;
	}
	public function has_discount( $code ) {
		return in_array( strtoupper( (string) $code ), array_map( 'strtoupper', $this->coupons ), true );
	}
	public function apply_coupon( $code ) {
		$code = strtoupper( (string) $code );
		$coupon = new WC_Coupon( $code );
		if ( ! $coupon->get_id() ) {
			return false;
		}
		if ( ! $this->has_discount( $code ) ) {
			$this->coupons[] = $code;
		}
		return true;
	}
	public function calculate_totals() { $this->calculate_calls++; }
}

final class FakeDiscountWooCommerce {
	public $session;
	public $cart;
	public $customer = null;
	public function __construct() {
		$this->session = new FakeDiscountSession();
		$this->cart = new FakeDiscountCart();
	}
}

final class FakeDiscountOrder {
	public $meta = array();
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
}

$fake_discount_wc = new FakeDiscountWooCommerce();
function WC() {
	global $fake_discount_wc;
	return $fake_discount_wc;
}

function assert_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( sprintf(
			"%s\nExpected: %s\nActual: %s",
			$message,
			var_export( $expected, true ),
			var_export( $actual, true )
		) );
	}
}

require dirname( __DIR__ ) . '/nakama-discounts/includes/class-discount-codes.php';
require dirname( __DIR__ ) . '/nakama-discounts/includes/class-context.php';
require dirname( __DIR__ ) . '/nakama-discounts/includes/class-engine.php';
require dirname( __DIR__ ) . '/nakama-discounts/includes/class-cart.php';
require dirname( __DIR__ ) . '/nakama-discounts/includes/class-shipping.php';

Nakama_Shipping::init();
assert_same( 1, count( $registered_actions['woocommerce_checkout_update_order_review'] ?? array() ), 'WooCommerce restores shipping selections before reading the checkout request.' );
$update_shipping_selection = $registered_actions['woocommerce_checkout_update_order_review'][0];
$listed_rates = array(
	0 => array( 'envia-23-0', 'envia-10-0', 'envia-13-0' ),
	1 => array( 'flat_rate:4', 'flat_rate:5' ),
);
WC()->session->set( 'previous_shipping_methods', $listed_rates );
WC()->session->set( 'chosen_shipping_methods', array( 0 => 'envia-23-0', 1 => 'flat_rate:4' ) );

// Model WooCommerce reading the outer shipping_method after the checkout hook.
$update_order_review = static function ( $form_data, $request ) use ( $update_shipping_selection, $listed_rates ) {
	$_POST = $request;
	$update_shipping_selection( $form_data );
	$chosen_rates = WC()->session->get( 'chosen_shipping_methods' );
	foreach ( (array) ( $_POST['shipping_method'] ?? array() ) as $package => $rate_id ) {
		if ( in_array( $rate_id, $listed_rates[ $package ] ?? array(), true ) ) {
			$chosen_rates[ $package ] = $rate_id;
		}
	}
	WC()->session->set( 'chosen_shipping_methods', $chosen_rates );
	return $chosen_rates;
};

$rates = $update_order_review( 'shipping_method%5B0%5D=envia-13-0&billing_country=MX', array() );
assert_same( array( 'envia-13-0', 'flat_rate:4' ), $rates, 'Selecting UPS recalculates using its rate when the method arrives in the form.' );
$rates = $update_order_review( 'shipping_method%5B0%5D=envia-10-0', array( 'shipping_method' => 'invalid' ) );
assert_same( array( 'envia-10-0', 'flat_rate:4' ), $rates, 'The form selection is recovered when the outer field has the wrong shape.' );
$rates = $update_order_review(
	'shipping_method%5B0%5D=envia-10-0&shipping_method%5B1%5D=flat_rate%3A5',
	array( 'shipping_method' => array( 0 => 'envia-23-0' ) )
);
assert_same( array( 'envia-23-0', 'flat_rate:5' ), $rates, 'An explicit WooCommerce selection takes precedence and a second package can be recovered from the form.' );
$rates = $update_order_review( 'shipping_method%5B0%5D=unknown', array() );
assert_same( array( 'envia-23-0', 'flat_rate:5' ), $rates, 'Only a rate WooCommerce offered for the package can change the selection.' );
$update_order_review( 'shipping_method%5B0%5D%5Bextra%5D=envia-13-0&shipping_method%5B1%5D=', array() );
assert_same( array(), $_POST, 'Malformed or blank form options are ignored.' );
$_POST = array();

$context = Nakama_Context::build( WC()->cart );
assert_same( array( 'RECUPERA20' ), $context->native_coupon_codes, 'The engine context sees native abandoned-cart coupons.' );
assert_same( 200.0, $context->native_coupon_amount, 'The engine context sees the native coupon discount.' );

$resolved_manual = Nakama_Discount_Codes::resolve_manual_code( array( 'handled' => false ), ' manual15 ' );
assert_same( true, $resolved_manual['valid'] ?? false, 'An active manual code resolves on the server.' );
assert_same( 'public_code:manual-combo', $resolved_manual['selection_key'] ?? null, 'Manual resolution exposes only the stable selection key.' );

$bridge_result = Nakama_Discount_Codes::apply_checkout_bridge( array( 'handled' => false ), 'MANUAL15' );
assert_same( true, $bridge_result['success'] ?? false, 'The bridge revalidates and applies a manual code.' );
assert_same( 'manual-combo', WC()->session->get( 'nakama_unlocked_public_code_id' ), 'The validated manual ID is unlocked in the WooCommerce session.' );
assert_same( 'public_code:manual-combo', WC()->session->get( 'nakama_selected_promo' ), 'The validated manual code is selected immediately.' );
assert_same( array(), WC()->cart->coupons, 'Applying the manual code removes native coupons.' );

Nakama_Discount_Codes::on_promotion_selected( 'affiliate_code:7' );
assert_same( '', WC()->session->get( 'nakama_unlocked_public_code_id' ), 'Selecting an affiliate clears the manual Nakama unlock.' );

WC()->cart->coupons = array( 'RECUPERA20' );
WC()->cart->remove_calls = 0;
$fired_actions = array();

$options = array(
	'public_code:combo' => array( 'type' => 'public_code', 'code' => 'PUBLICO15' ),
);
assert_same(
	true,
	Nakama_Cart::apply_selection( 'public_code:combo', $options ),
	'A valid Nakama selection is accepted.'
);
assert_same( array(), WC()->cart->coupons, 'Selecting Nakama removes the abandoned-cart coupon.' );
assert_same( 1, WC()->cart->remove_calls, 'Native coupons are removed exactly once.' );
assert_same( 'public_code:combo', WC()->session->get( 'nakama_selected_promo' ), 'The confirmed Nakama selection is stored in session.' );
assert_same( 1, count( $fired_actions['nakama_discount_selection_applied'] ?? array() ), 'Independent integrations are notified after a primary selection changes.' );

Nakama_Cart::clear_selected_promo( 'RECUPERA20' );
assert_same( '', WC()->session->get( 'nakama_selected_promo' ), 'Applying a native coupon clears the Nakama selection.' );

WC()->cart->coupons = array( 'RECUPERA20' );
assert_same(
	false,
	Nakama_Cart::apply_selection( 'public_code:missing', $options ),
	'An unavailable promotion cannot be selected by forging its key.'
);
assert_same( array( 'RECUPERA20' ), WC()->cart->coupons, 'A rejected selection does not remove the current coupon.' );

$render_plan = array(
	'primary' => array(
		'type'            => 'public_code',
		'selection_key'   => 'public_code:combo',
		'id'              => 'combo',
		'code'            => 'PUBLICO15',
		'rate'            => 0.15,
		'amount'          => 150.0,
		'allow_modifiers' => true,
		'entry_mode'      => 'manual',
	),
	'options' => array(
		'public_code:combo' => array(
			'type'            => 'public_code',
			'selection_key'   => 'public_code:combo',
			'code'            => 'PUBLICO15',
			'label'           => 'Código PUBLICO15 (15%)',
			'amount'          => 150.0,
			'allow_modifiers' => true,
			'entry_mode'      => 'manual',
			'auto'            => false,
		),
		'affiliate_code:7' => array(
			'type'            => 'affiliate_code',
			'selection_key'   => 'affiliate_code:7',
			'code'            => 'NICO',
			'label'           => 'Código de afiliado NICO',
			'amount'          => 100.0,
			'allow_modifiers' => false,
			'auto'            => false,
			'visible'         => false,
		),
	),
	'free_ship' => false,
	'msi' => array( 'months' => 0 ),
	'transfer' => array( 'applies' => false, 'amount' => 0.0 ),
	'allows_modifiers' => true,
	'totals' => array( 'eligible_subtotal' => 1000.0 ),
);
$plan_property = new ReflectionProperty( Nakama_Cart::class, 'plan' );
$plan_property->setValue( null, $render_plan );
ob_start();
Nakama_Cart::render_promo_ui();
$promo_html = ob_get_clean();
assert_same( true, false !== strpos( $promo_html, 'PUBLICO15' ), 'The checkout renders every eligible public code.' );
assert_same( true, false !== strpos( $promo_html, 'aria-pressed="true"' ), 'The selected public code exposes its accessible state.' );
assert_same( true, false !== strpos( $promo_html, 'Conserva transferencia, envío gratis y MSI' ), 'The customer can see what a combinable code preserves.' );
assert_same( false, false !== strpos( $promo_html, 'NICO' ), 'A hidden affiliate candidate never becomes a public promotion button.' );

$render_plan['primary']['allow_modifiers'] = false;
$render_plan['options']['public_code:combo']['allow_modifiers'] = false;
$render_plan['allows_modifiers'] = false;
$plan_property->setValue( null, $render_plan );
ob_start();
Nakama_Cart::render_promo_ui();
$exclusive_html = ob_get_clean();
assert_same( false, false !== strpos( $exclusive_html, 'Paga por transferencia' ), 'A non-combinable code never advertises an unavailable transfer benefit.' );

$render_plan['primary']['allow_modifiers'] = true;
$render_plan['options']['public_code:combo']['allow_modifiers'] = true;
$render_plan['allows_modifiers'] = true;
$plan_property->setValue( null, $render_plan );
$order = new FakeDiscountOrder();
Nakama_Cart::save_order_meta( $order, array() );
assert_same( 'PUBLICO15', $order->meta['_nakama_public_code'] ?? null, 'The order snapshots the selected public code.' );
assert_same( 0.15, $order->meta['_nakama_primary_rate'] ?? null, 'The order snapshots the selected percentage.' );
assert_same( 'yes', $order->meta['_nakama_primary_combinable'] ?? null, 'The order snapshots whether complementary benefits were allowed.' );
assert_same( 'manual', $order->meta['_nakama_public_code_entry_mode'] ?? null, 'The order snapshots how the public code was entered.' );
assert_same( 1, count( $fired_actions['nakama_discounts_order_plan_saved'] ?? array() ), 'The final discount plan is exposed once for independent integrations.' );
assert_same( $order, $fired_actions['nakama_discounts_order_plan_saved'][0][0] ?? null, 'The order-plan hook receives the order being created.' );

Nakama_Cart::init();
assert_same(
	true,
	in_array( array( Nakama_Cart::class, 'render_checkout_code_form' ), $registered_actions['woocommerce_before_checkout_form'] ?? array(), true ),
	'The unified code form is registered on the classic WooCommerce checkout.'
);

Nakama_Cart::hide_native_checkout_coupon();
assert_same(
	true,
	in_array( array( 'woocommerce_before_checkout_form', 'woocommerce_checkout_coupon_form', 10 ), $removed_actions, true ),
	'The native WooCommerce coupon form is removed from checkout.'
);

ob_start();
Nakama_Cart::render_checkout_code_form();
$code_form_html = ob_get_clean();
assert_same( true, false !== strpos( $code_form_html, 'for="nakama-checkout-code"' ), 'The unified code field has a visible programmatic label.' );
assert_same( true, false !== strpos( $code_form_html, 'id="nakama-checkout-code"' ), 'The unified code field has a stable accessible ID.' );
assert_same( true, false !== strpos( $code_form_html, 'aria-describedby="nakama-checkout-code-help nakama-checkout-code-feedback"' ), 'The field is connected to its helper and feedback text.' );
assert_same( true, false !== strpos( $code_form_html, 'type="submit"' ), 'The unified code form offers an explicit submit action.' );
assert_same( true, false !== strpos( $code_form_html, 'aria-live="polite"' ), 'The unified code form announces asynchronous feedback.' );

WC()->cart->coupons = array();
$nakama_apply = Nakama_Cart::apply_checkout_code( ' manual15 ' );
assert_same( true, $nakama_apply['success'] ?? false, 'The unified checkout field applies an active Nakama promotion.' );
assert_same( 'nakama', $nakama_apply['kind'] ?? '', 'The applied Nakama code identifies its source.' );
assert_same( 'public_code:manual-combo', WC()->session->get( 'nakama_selected_promo' ), 'The Nakama promotion becomes the selected primary.' );

Nakama_Affiliates_Discounts::$selected = '';
$affiliate_apply = Nakama_Cart::apply_checkout_code( 'affiliate10' );
assert_same( true, $affiliate_apply['success'] ?? false, 'The unified checkout field applies an active affiliate code.' );
assert_same( 'affiliate', $affiliate_apply['kind'] ?? '', 'The applied affiliate code identifies its source.' );
assert_same( 'AFFILIATE10', Nakama_Affiliates_Discounts::$selected, 'The affiliate integration receives the normalized customer code.' );

WC()->cart->coupons = array();
$native_apply = Nakama_Cart::apply_checkout_code( 'native20' );
assert_same( true, $native_apply['success'] ?? false, 'The unified checkout field preserves support for native WooCommerce coupons.' );
assert_same( 'woocommerce', $native_apply['kind'] ?? '', 'The applied native coupon identifies its source.' );
assert_same( true, WC()->cart->has_discount( 'NATIVE20' ), 'The native coupon is applied to the WooCommerce cart.' );

WC()->cart->coupons = array();
Nakama_Affiliates_Discounts::$selected = '';
$duplicate_apply = Nakama_Cart::apply_checkout_code( 'duplicate' );
assert_same( false, $duplicate_apply['success'] ?? true, 'A code shared by two discount systems is rejected as ambiguous.' );
assert_same( 'ambiguous', $duplicate_apply['kind'] ?? '', 'The ambiguous response can be explained clearly in checkout.' );
assert_same( array(), WC()->cart->coupons, 'An ambiguous code does not change the cart.' );

$empty_apply = Nakama_Cart::apply_checkout_code( '   ' );
assert_same( false, $empty_apply['success'] ?? true, 'An empty submission is rejected before touching the cart.' );
assert_same( 'empty', $empty_apply['kind'] ?? '', 'The empty response tells the interface to retain focus on the field.' );

echo "PHP Nakama Discounts cart integration tests passed.\n";
