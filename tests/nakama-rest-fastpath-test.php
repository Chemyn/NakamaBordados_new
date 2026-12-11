<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );

$GLOBALS['test_options'] = array( 'nakama_rest_fastpath' => 'on' );
$GLOBALS['test_filters'] = array();

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['test_filters'][ $hook ][] = $callback; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
function get_option( $key, $default = false ) { return $GLOBALS['test_options'][ $key ] ?? $default; }

function assert_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        fwrite( STDERR, "FAIL: {$message}\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) . "\n" );
        exit( 1 );
    }
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET['rest_route']        = '/nakama/v1/products';
$_COOKIE                   = array();

require __DIR__ . '/../nakama-rest-fastpath.php';

assert_same( true, isset( $GLOBALS['test_filters']['option_active_plugins'] ), 'filters active plugins on a public catalog read when enabled' );

$plugins = array(
    'woocommerce/woocommerce.php',
    'nakama-products-api.php',
    'nakama-drops/nakama-drops.php',
    'nakama-checkout-tools/nakama-checkout-tools.php',
    'wordfence/wordfence.php',
    'elementor/elementor.php',
    'google-site-kit/google-site-kit.php',
    'woocommerce-gateway-stripe/woocommerce-gateway-stripe.php',
);
assert_same(
    array(
        'woocommerce/woocommerce.php',
        'nakama-products-api.php',
        'nakama-drops/nakama-drops.php',
        'nakama-checkout-tools/nakama-checkout-tools.php',
        'wordfence/wordfence.php',
    ),
    nakama_fastpath_filter_plugins( $plugins ),
    'keeps WooCommerce, Nakama plugins and Wordfence only'
);

// Elegibilidad de la petición.
$_GET['rest_route'] = '/nakama/v1/product';
assert_same( true, nakama_fastpath_is_public_read(), 'single product read is eligible' );

$_GET['rest_route'] = '/nakama/v1/next-folio';
assert_same( false, nakama_fastpath_is_public_read(), 'folio counter keeps the normal path' );

$_GET['rest_route'] = '/nakama/v1/products-extra';
assert_same( false, nakama_fastpath_is_public_read(), 'only exact routes are eligible' );

$_GET['rest_route']        = '/nakama/v1/maintenance';
$_SERVER['REQUEST_METHOD'] = 'POST';
assert_same( false, nakama_fastpath_is_public_read(), 'writes keep the normal path' );

$_SERVER['REQUEST_METHOD']     = 'GET';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer token';
assert_same( false, nakama_fastpath_is_public_read(), 'authenticated requests keep the normal path' );
unset( $_SERVER['HTTP_AUTHORIZATION'] );

$_COOKIE = array( 'wordpress_logged_in_abc' => '1' );
assert_same( false, nakama_fastpath_is_public_read(), 'logged-in WordPress sessions keep the normal path' );
$_COOKIE = array();

unset( $_GET['rest_route'] );
$_SERVER['REQUEST_URI'] = '/wp-json/nakama/v1/products/?limit=12';
assert_same( true, nakama_fastpath_is_public_read(), 'pretty /wp-json URLs are recognised' );

$_SERVER['REQUEST_URI'] = '/store/';
assert_same( false, nakama_fastpath_is_public_read(), 'regular pages are not affected' );

echo "nakama-rest-fastpath tests passed\n";
