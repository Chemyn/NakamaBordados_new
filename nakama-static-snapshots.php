<?php
/**
 * Snapshots JSON estáticos para el frontend (Next.js export estático).
 *
 * Cada llamada a /?rest_route=/nakama/v1/... arranca WordPress completo
 * (~1 s de TTFB en el hosting compartido) aunque la respuesta venga de un
 * transient. Los datos que pide CADA visita (modo mantenimiento, hero,
 * categorías del menú, más vendidos y las filas de la portada/tienda) se
 * escriben aquí como archivos JSON en uploads/nakama-cache/, que LiteSpeed
 * sirve como estáticos en ~0.1 s sin tocar PHP.
 *
 * - site-config.json se regenera al momento (es barato) cuando cambia el modo
 *   mantenimiento, el hero o una categoría.
 * - products-*.json se regeneran en segundo plano (wp-cron) cuando cambia la
 *   versión del caché de productos (nakama_products_bump_cache en el plugin
 *   Nakama Products API: guardar producto, stock, ventas o reseñas).
 * - Un evento horario regenera todo como red de seguridad.
 *
 * El frontend siempre tiene respaldo: si un archivo no existe, usa el REST.
 * Una lista vacía nunca sobrescribe la anterior por un fallo; si la categoría
 * quedó realmente vacía, el archivo se borra y el frontend vuelve al REST.
 *
 * Módulo de Nakama Checkout Tools (se despliega por FTP con cada build).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'NAKAMA_SNAPSHOT_DIR' ) ) {
    define( 'NAKAMA_SNAPSHOT_DIR', 'nakama-cache' );
}
if ( ! defined( 'NAKAMA_SNAPSHOT_PRODUCTS_HOOK' ) ) {
    define( 'NAKAMA_SNAPSHOT_PRODUCTS_HOOK', 'nakama_snapshots_regenerate_products' );
}
if ( ! defined( 'NAKAMA_SNAPSHOT_REFRESH_HOOK' ) ) {
    define( 'NAKAMA_SNAPSHOT_REFRESH_HOOK', 'nakama_snapshots_refresh_all' );
}

/**
 * Categorías de las filas de la portada y de la primera página de la tienda.
 * Debe coincidir con SNAPSHOT_CATEGORIES en src/lib/static-snapshot.ts.
 */
function nakama_snapshot_home_categories() {
    return array( 'bordados', 'bordado-con-estampado', 'estampados', 'gorras', 'lisas', 'variedad' );
}

/**
 * Listados que se publican como snapshot: nombre => parámetros del endpoint
 * /nakama/v1/products. Mismos límites que usa el frontend.
 *
 * @return array<string, array<string, mixed>>
 */
function nakama_snapshot_product_lists() {
    $lists = array(
        'bestsellers' => array( 'limit' => 20, 'orderby' => 'sales' ),
        'store-all'   => array( 'limit' => 16 ),
    );
    foreach ( nakama_snapshot_home_categories() as $slug ) {
        $lists[ 'home-' . $slug ]  = array( 'limit' => 12, 'category' => $slug );
        $lists[ 'store-' . $slug ] = array( 'limit' => 16, 'category' => $slug );
    }
    return $lists;
}

/** Ruta absoluta del directorio de snapshots ('' si uploads no está disponible). */
function nakama_snapshot_dir() {
    $uploads = wp_upload_dir( null, false );
    if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
        return '';
    }
    return rtrim( $uploads['basedir'], '/\\' ) . '/' . NAKAMA_SNAPSHOT_DIR;
}

/** Ruta del archivo de un snapshot, o '' si el nombre no es válido. */
function nakama_snapshot_path( $name ) {
    if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9-]+$/', $name ) ) {
        return '';
    }
    $dir = nakama_snapshot_dir();
    return '' === $dir ? '' : $dir . '/' . $name . '.json';
}

/**
 * Escribe un snapshot de forma atómica (archivo temporal + rename): un
 * visitante nunca lee un JSON a medio escribir.
 */
function nakama_snapshot_write( $name, $payload ) {
    $target = nakama_snapshot_path( $name );
    if ( '' === $target ) {
        return nakama_snapshot_fail( $name, 'uploads no disponible o nombre inválido' );
    }
    $dir = dirname( $target );
    if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
        return nakama_snapshot_fail( $name, 'no se pudo crear ' . $dir );
    }
    $json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    if ( ! is_string( $json ) || '' === $json ) {
        return nakama_snapshot_fail( $name, 'JSON inválido' );
    }
    $tmp = $target . '.' . uniqid( '', true ) . '.tmp';
    if ( false === @file_put_contents( $tmp, $json, LOCK_EX ) ) {
        @unlink( $tmp );
        return nakama_snapshot_fail( $name, 'file_put_contents' );
    }
    if ( ! @rename( $tmp, $target ) ) {
        @unlink( $tmp );
        return nakama_snapshot_fail( $name, 'rename' );
    }
    return true;
}

/**
 * Guarda el último error de escritura (para el diagnóstico del panel) y
 * devuelve false.
 */
function nakama_snapshot_fail( $name, $step ) {
    $last = function_exists( 'error_get_last' ) ? error_get_last() : null;
    if ( function_exists( 'update_option' ) ) {
        update_option(
            'nakama_snapshot_last_error',
            array(
                'snapshot' => (string) $name,
                'step'     => (string) $step,
                'php'      => is_array( $last ) ? (string) $last['message'] : '',
                'at'       => gmdate( 'c' ),
            ),
            false
        );
    }
    return false;
}

/**
 * Diagnóstico para administradores: GET devuelve el estado; POST regenera
 * todo al momento. /?rest_route=/nakama/v1/snapshots-status
 */
function nakama_snapshots_status() {
    $dir   = nakama_snapshot_dir();
    $files = array();
    if ( '' !== $dir && is_dir( $dir ) ) {
        foreach ( (array) glob( $dir . '/*.json' ) as $file ) {
            $files[ basename( (string) $file ) ] = array(
                'bytes'    => (int) @filesize( $file ),
                'modified' => gmdate( 'c', (int) @filemtime( $file ) ),
            );
        }
    }
    return array(
        'module'        => 'loaded',
        'dir'           => $dir,
        'dirExists'     => '' !== $dir && is_dir( $dir ),
        'dirWritable'   => '' !== $dir && is_dir( $dir ) ? wp_is_writable( $dir ) : ( '' !== $dir && wp_is_writable( dirname( $dir ) ) ),
        'files'         => $files,
        'lastError'     => get_option( 'nakama_snapshot_last_error', null ),
        'retryWait'     => (bool) get_transient( 'nakama_snapshot_retry_wait' ),
        'nextRefresh'   => ( $next = wp_next_scheduled( NAKAMA_SNAPSHOT_REFRESH_HOOK ) ) ? gmdate( 'c', $next ) : null,
        'nextProducts'  => ( $next = wp_next_scheduled( NAKAMA_SNAPSHOT_PRODUCTS_HOOK ) ) ? gmdate( 'c', $next ) : null,
        'cronDisabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
        'productsApi'   => function_exists( 'nakama_products_list' ),
        'heroManager'   => function_exists( 'nakama_hero_rest_get' ),
    );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'nakama/v1', '/snapshots-status', array(
        array(
            'methods'             => 'GET',
            'callback'            => function () {
                return rest_ensure_response( nakama_snapshots_status() );
            },
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
        ),
        array(
            'methods'             => 'POST',
            'callback'            => function () {
                delete_transient( 'nakama_snapshot_retry_wait' );
                $site = nakama_snapshots_regenerate_site_config();
                $products = nakama_snapshots_regenerate_products();
                $status = nakama_snapshots_status();
                $status['regenerated'] = array( 'siteConfig' => $site, 'productLists' => $products );
                return rest_ensure_response( $status );
            },
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
        ),
    ) );
} );

/** Borra un snapshot (el frontend vuelve a consultar el REST). */
function nakama_snapshot_delete( $name ) {
    $target = nakama_snapshot_path( $name );
    if ( '' !== $target && file_exists( $target ) ) {
        @unlink( $target );
    }
}

/** Datos de una respuesta REST (WP_REST_Response o array). */
function nakama_snapshot_response_data( $response ) {
    if ( is_object( $response ) && method_exists( $response, 'get_data' ) ) {
        $response = $response->get_data();
    }
    return is_array( $response ) ? $response : null;
}

/**
 * Construye un listado reutilizando el handler del REST (mismo shape, mismos
 * transients). null = no se pudo construir (se conserva el snapshot anterior).
 */
function nakama_snapshot_build_list( array $params ) {
    if ( ! function_exists( 'nakama_products_list' ) || ! class_exists( 'WP_REST_Request' ) ) {
        return null;
    }
    $request = new WP_REST_Request( 'GET', '/nakama/v1/products' );
    foreach ( $params as $key => $value ) {
        $request->set_param( $key, $value );
    }
    $data = nakama_snapshot_response_data( nakama_products_list( $request ) );
    if ( null === $data || ! isset( $data['products'] ) || ! is_array( $data['products'] ) ) {
        return null;
    }
    return $data;
}

/** Regenera todos los listados de productos. */
function nakama_snapshots_regenerate_products() {
    $written = 0;
    foreach ( nakama_snapshot_product_lists() as $name => $params ) {
        $data = nakama_snapshot_build_list( $params );
        if ( null === $data ) {
            continue;
        }
        if ( empty( $data['products'] ) ) {
            nakama_snapshot_delete( 'products-' . $name );
            continue;
        }
        $data['generatedAt'] = gmdate( 'c' );
        if ( nakama_snapshot_write( 'products-' . $name, $data ) ) {
            $written++;
        }
    }
    return $written;
}

/**
 * Categorías de producto con el mismo shape que WPCategory del frontend
 * ({ id, name, slug, parentSlug }), para el menú sin pasar por WPGraphQL.
 */
function nakama_snapshot_categories() {
    $terms = get_terms(
        array(
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
        )
    );
    if ( ! is_array( $terms ) ) {
        return array();
    }
    $slugs = array();
    foreach ( $terms as $term ) {
        $slugs[ (int) $term->term_id ] = (string) $term->slug;
    }
    $categories = array();
    foreach ( $terms as $term ) {
        $parent       = (int) $term->parent;
        $categories[] = array(
            'id'         => (int) $term->term_id,
            'name'       => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ),
            'slug'       => (string) $term->slug,
            'parentSlug' => $parent && isset( $slugs[ $parent ] ) ? $slugs[ $parent ] : null,
        );
    }
    return $categories;
}

/**
 * site-config.json: modo mantenimiento + hero + categorías. Cada sección es
 * opcional; si falta, el frontend la pide al REST.
 */
function nakama_snapshots_regenerate_site_config() {
    $config = array( 'generatedAt' => gmdate( 'c' ) );

    if ( function_exists( 'nakama_get_maintenance_status' ) ) {
        $maintenance = nakama_snapshot_response_data( nakama_get_maintenance_status() );
        if ( null !== $maintenance ) {
            $config['maintenance'] = $maintenance;
        }
    }
    if ( function_exists( 'nakama_hero_rest_get' ) ) {
        $hero = nakama_snapshot_response_data( nakama_hero_rest_get() );
        if ( null !== $hero ) {
            $config['hero'] = $hero;
        }
    }
    $categories = nakama_snapshot_categories();
    if ( ! empty( $categories ) ) {
        $config['categories'] = $categories;
    }

    return nakama_snapshot_write( 'site-config', $config );
}

/** Regenera todo (evento horario y primera instalación). */
function nakama_snapshots_refresh_all() {
    nakama_snapshots_regenerate_site_config();
    nakama_snapshots_regenerate_products();
}

/**
 * Programa la regeneración de productos con un pequeño retraso: una edición
 * masiva dispara muchos cambios de versión y se agrupan en una sola corrida.
 */
function nakama_snapshots_schedule_products() {
    if ( ! wp_next_scheduled( NAKAMA_SNAPSHOT_PRODUCTS_HOOK ) ) {
        wp_schedule_single_event( time() + 20, NAKAMA_SNAPSHOT_PRODUCTS_HOOK );
    }
}

add_action( NAKAMA_SNAPSHOT_PRODUCTS_HOOK, 'nakama_snapshots_regenerate_products' );
add_action( NAKAMA_SNAPSHOT_REFRESH_HOOK, 'nakama_snapshots_refresh_all' );

// Productos: la versión del caché cambia en cada guardado/stock/venta/reseña.
add_action( 'update_option_nakama_products_cache_ver', 'nakama_snapshots_schedule_products' );
add_action( 'add_option_nakama_products_cache_ver', 'nakama_snapshots_schedule_products' );

// Configuración del sitio: se regenera al momento para que activar el modo
// mantenimiento o cambiar el hero se vea en cuanto expire el caché del navegador.
foreach ( array(
    'nakama_maintenance_mode',
    'nakama_maintenance_message',
    'nakama_maintenance_image',
    'nakama_hero_config',
) as $nakama_snapshot_option ) {
    add_action( 'update_option_' . $nakama_snapshot_option, 'nakama_snapshots_regenerate_site_config' );
    add_action( 'add_option_' . $nakama_snapshot_option, 'nakama_snapshots_regenerate_site_config' );
}
unset( $nakama_snapshot_option );

foreach ( array( 'created_product_cat', 'edited_product_cat', 'delete_product_cat' ) as $nakama_snapshot_term_hook ) {
    add_action( $nakama_snapshot_term_hook, 'nakama_snapshots_regenerate_site_config' );
}
unset( $nakama_snapshot_term_hook );

// Red de seguridad horaria y primera generación tras el despliegue: la
// primera corrida horaria llega en un minuto y crea también los listados.
add_action( 'init', function () {
    if ( ! wp_next_scheduled( NAKAMA_SNAPSHOT_REFRESH_HOOK ) ) {
        wp_schedule_event( time() + 60, 'hourly', NAKAMA_SNAPSHOT_REFRESH_HOOK );
    }
    $site_config = nakama_snapshot_path( 'site-config' );
    if ( '' !== $site_config && ! file_exists( $site_config ) && ! get_transient( 'nakama_snapshot_retry_wait' ) ) {
        // Barato (opciones + categorías): se crea en la misma petición. Si
        // uploads no admite escritura se reintenta cada 10 minutos, no en
        // cada petición.
        if ( ! nakama_snapshots_regenerate_site_config() ) {
            set_transient( 'nakama_snapshot_retry_wait', 1, 10 * MINUTE_IN_SECONDS );
        }
    }
}, 20 );
