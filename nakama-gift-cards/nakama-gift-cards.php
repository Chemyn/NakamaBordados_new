<?php
/**
 * Plugin Name: Nakama Gift Cards
 * Description: Tarjetas de regalo Nakama para WooCommerce: venta en montos fijos, envío por correo, canje en el checkout, tarjetas físicas por lote y bitácora de movimientos.
 * Version:     1.0.1
 * Author:      Nakama Bordados
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Text Domain: nakama-gift-cards
 *
 * -------------------------------------------------------------------------
 * IDEA CENTRAL
 * -------------------------------------------------------------------------
 * - Cada tarjeta vive en su propia tabla con saldo y estado; cada cambio de
 *   saldo queda en una bitácora inmutable.
 * - El código nunca se guarda en claro: se guarda su hash (búsqueda) y una
 *   copia cifrada (solo para reenviar el correo).
 * - El canje se aplica como fee negativo no gravable (prioridad 99, después
 *   de los descuentos) y el saldo se descuenta con un UPDATE atómico cuando
 *   se crea el pedido.
 * - El saldo no vence.
 * -------------------------------------------------------------------------
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'NAKAMA_GC_VERSION', '1.0.1' );
define( 'NAKAMA_GC_FILE', __FILE__ );
define( 'NAKAMA_GC_PATH', plugin_dir_path( __FILE__ ) );
define( 'NAKAMA_GC_URL', plugin_dir_url( __FILE__ ) );

// Carga de clases (loader simple, sin PSR-4 para máxima portabilidad).
$nakama_gc_includes = array(
	'includes/class-gc-installer.php',
	'includes/class-gc-codes.php',
	'includes/class-gc-repository.php',
	'includes/class-gc-product.php',
	'includes/class-gc-purchase.php',
	'includes/class-gc-issuance.php',
	'includes/class-gc-emails.php',
	'includes/class-gc-checkout.php',
	'includes/class-gc-admin.php',
	'includes/class-gc-rest.php',
);

foreach ( $nakama_gc_includes as $nakama_gc_file ) {
	require_once NAKAMA_GC_PATH . $nakama_gc_file;
}

// Compatibilidad declarada con pedidos en tablas propias (HPOS).
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', NAKAMA_GC_FILE, true );
	}
} );

/**
 * Arranque: solo si WooCommerce está activo.
 */
add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>Nakama Gift Cards requiere WooCommerce activo.</p></div>';
		} );
		return;
	}

	Nakama_GC_Installer::maybe_upgrade();
	Nakama_GC_Product::init();   // detección del producto y creación diferida
	Nakama_GC_Purchase::init();  // datos del destinatario en el checkout
	Nakama_GC_Issuance::init();  // emisión al pagar y baja al reembolsar
	Nakama_GC_Emails::init();    // correo "Tarjeta de regalo Nakama"
	Nakama_GC_Checkout::init();  // canje con fee negativo
	Nakama_GC_Admin::init();     // WooCommerce → Tarjetas de regalo
	Nakama_GC_Rest::init();      // consulta de saldo desde la tienda
} );

register_activation_hook( __FILE__, array( 'Nakama_GC_Installer', 'activate' ) );
