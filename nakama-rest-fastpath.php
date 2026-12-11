<?php
/**
 * Plugin Name: Nakama REST Fast Path
 * Description: Mide (Server-Timing) y, si se activa en Ajustes → Generales, acelera las lecturas públicas del API nakama/v1 cargando solo WooCommerce y los plugins Nakama.
 * Version: 1.0.0
 * Author: Nakama
 *
 * MU-plugin (wp-content/mu-plugins/), se despliega por FTP con cada build.
 *
 * Cada lectura del frontend (/?rest_route=/nakama/v1/products, ...) arranca
 * TODOS los plugins activos aunque solo necesite WooCommerce y el plugin de
 * productos. Con el modo rápido activo, esas peticiones GET anónimas cargan
 * solo WooCommerce, los plugins Nakama y Wordfence; el resto del sitio
 * (admin, checkout, cuentas, POST) no cambia.
 *
 * Viene APAGADO. Antes de dejarlo activo compara una ficha con y sin el modo
 * rápido (precios, variaciones, stock): si otro plugin modifica precios del
 * catálogo, debe añadirse a nakama_fastpath_keep_plugin().
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Rutas públicas de solo lectura que pueden usar el modo rápido. */
function nakama_fastpath_routes() {
    return array( 'products', 'product', 'product-slugs', 'hero-config', 'maintenance', 'drops' );
}

/** Ruta REST de la petición actual ('' si no es REST). */
function nakama_fastpath_current_route() {
    if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
        return '/' . ltrim( $_GET['rest_route'], '/' );
    }
    $uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
    $path = (string) parse_url( $uri, PHP_URL_PATH );
    $pos  = strpos( $path, '/wp-json/' );
    return false === $pos ? '' : substr( $path, $pos + strlen( '/wp-json' ) );
}

/** true si la petición es una lectura pública de nakama/v1 elegible. */
function nakama_fastpath_is_public_read() {
    $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
    if ( 'GET' !== $method ) {
        return false;
    }
    // Sesiones (admin, clientes con JWT o cookie de WP) siguen la ruta normal.
    if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
        return false;
    }
    foreach ( array_keys( $_COOKIE ) as $cookie ) {
        if ( 0 === strpos( (string) $cookie, 'wordpress_logged_in_' ) ) {
            return false;
        }
    }
    $route = rtrim( nakama_fastpath_current_route(), '/' );
    foreach ( nakama_fastpath_routes() as $allowed ) {
        if ( '/nakama/v1/' . $allowed === $route ) {
            return true;
        }
    }
    return false;
}

/** Plugins que se conservan en el modo rápido. */
function nakama_fastpath_keep_plugin( $plugin ) {
    $plugin = (string) $plugin;
    if ( 'woocommerce/woocommerce.php' === $plugin ) {
        return true;
    }
    if ( 0 === strpos( $plugin, 'wordfence/' ) ) {
        return true; // Seguridad: nunca se omite.
    }
    // nakama-products-api.php, nakama-hero-manager/..., nakama-drops/...,
    // nakama-discounts/..., nakama-gift-cards/..., nakama-checkout-tools/...
    $first_segment = explode( '/', $plugin )[0];
    return 0 === strpos( $first_segment, 'nakama' );
}

/** Lista de plugins activos reducida para la petición rápida. */
function nakama_fastpath_filter_plugins( $plugins ) {
    if ( ! is_array( $plugins ) ) {
        return $plugins;
    }
    return array_values( array_filter( $plugins, 'nakama_fastpath_keep_plugin' ) );
}

$nakama_fastpath_active = nakama_fastpath_is_public_read() && 'on' === get_option( 'nakama_rest_fastpath', 'off' );
if ( $nakama_fastpath_active ) {
    add_filter( 'option_active_plugins', 'nakama_fastpath_filter_plugins', 1 );
}

// ---------------------------------------------------------------------------
// Medición: Server-Timing en todas las respuestas nakama/v1 (visible en las
// DevTools del navegador → Network → Timing). boot = arranque de WordPress
// hasta despachar la ruta; handler = consulta y armado de la respuesta.
// ---------------------------------------------------------------------------
add_filter( 'rest_pre_dispatch', function ( $result ) {
    $GLOBALS['nakama_fastpath_dispatch_at'] = microtime( true );
    return $result;
}, 1 );

add_filter( 'rest_post_dispatch', function ( $response, $server, $request ) use ( $nakama_fastpath_active ) {
    if ( ! is_object( $response ) || ! method_exists( $response, 'header' ) || ! is_object( $request ) ) {
        return $response;
    }
    if ( 0 !== strpos( (string) $request->get_route(), '/nakama/v1/' ) ) {
        return $response;
    }
    $start    = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
    $dispatch = isset( $GLOBALS['nakama_fastpath_dispatch_at'] ) ? (float) $GLOBALS['nakama_fastpath_dispatch_at'] : $start;
    $now      = microtime( true );
    $response->header(
        'Server-Timing',
        sprintf(
            'boot;dur=%.1f, handler;dur=%.1f, fastpath;desc="%s"',
            max( 0, ( $dispatch - $start ) * 1000 ),
            max( 0, ( $now - $dispatch ) * 1000 ),
            $nakama_fastpath_active ? 'on' : 'off'
        )
    );
    return $response;
}, 99, 3 );

// ---------------------------------------------------------------------------
// Ajuste en Ajustes → Generales.
// ---------------------------------------------------------------------------
add_action( 'admin_init', function () {
    register_setting(
        'general',
        'nakama_rest_fastpath',
        array(
            'type'              => 'string',
            'default'           => 'off',
            'sanitize_callback' => function ( $value ) {
                return 'on' === $value ? 'on' : 'off';
            },
        )
    );
    add_settings_field(
        'nakama_rest_fastpath',
        'API rápida de Nakama',
        function () {
            $value = get_option( 'nakama_rest_fastpath', 'off' );
            echo '<input type="hidden" name="nakama_rest_fastpath" value="off" />';
            echo '<label><input type="checkbox" name="nakama_rest_fastpath" value="on" ' . checked( 'on', $value, false ) . ' /> ';
            echo 'Cargar solo WooCommerce y los plugins Nakama en las lecturas públicas del catálogo.</label>';
            echo '<p class="description">Acelera la tienda. Si algún plugin cambia precios o productos y deja de verse en la web, desactívalo.</p>';
        },
        'general'
    );
} );
