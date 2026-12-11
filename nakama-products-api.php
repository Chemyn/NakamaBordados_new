<?php
/**
 * Plugin Name: Nakama Products API
 * Description: API REST pública y RÁPIDA de productos (WooCommerce/$wpdb directo, sin WPGraphQL) para el frontend estático de Next.js.
 * Version: 2.2
 * Author: Nakama
 */

if (!defined('ABSPATH')) {
    exit; // Salir si se accede directamente.
}

// Se incluye en las claves de caché: al actualizar el plugin (nuevo shape de
// respuesta, p. ej. regularPrice en 1.8, stock efectivo + baseSku en 2.0) los
// transients viejos quedan huérfanos en lugar de servirse 15 minutos con el
// formato anterior.
define('NAKAMA_PRODUCTS_API_VER', '2.1');

// Semilla one-time del contador de folios: deja el contador en 11 para que el
// PRIMER folio emitido por /next-folio sea NK-12. Va protegida por un flag para
// que se ejecute UNA sola vez y NO se repita en cada request ni en cada
// despliegue (el contador es una opción de WordPress y persiste por sí solo;
// los builds del frontend no lo tocan). No retrocede folios ya emitidos porque
// tras la semilla el flag impide volver a correr.
add_action('init', function () {
    if (get_option('nakama_folio_seed_v12') !== 'done') {
        update_option('nakama_quote_folio_counter', 11);
        update_option('nakama_folio_seed_v12', 'done');
    }
});

// Evitar errores fatales si WooCommerce no está activo
if (!class_exists('WooCommerce') && !in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    return;
}

/**
 * ATRIBUTOS DE VARIACIÓN DE ESTA TIENDA
 * WooCommerce guarda los atributos globales como taxonomías con prefijo `pa_`.
 * El frontend espera las claves capitalizadas (Color / Estilo / Talla).
 * Este mapa traduce las taxonomías internas -> claves que consume el TS.
 */
function nakama_products_attribute_key_map()
{
    return array(
        'pa_color' => 'Color',
        'pa_estilo' => 'Estilo',
        'pa_talla' => 'Talla',
    );
}

/**
 * Convierte el nombre técnico de un atributo (ej. "pa_color", "attribute_pa_color",
 * "Color") a la clave capitalizada que espera el frontend.
 */
function nakama_products_normalize_attribute_key($raw_key)
{
    $map = nakama_products_attribute_key_map();

    // Normalizar: quitar prefijo "attribute_" que usan las meta de variación.
    $key = str_replace('attribute_', '', (string) $raw_key);
    $key = strtolower($key);

    if (isset($map[$key])) {
        return $map[$key];
    }

    // Atributo no global o personalizado: capitalizar de forma legible.
    $clean = str_replace('pa_', '', $key);
    $clean = str_replace(array('-', '_'), ' ', $clean);
    return ucwords($clean);
}

/**
 * Añade cabeceras CORS estándar a una respuesta REST (frontend estático).
 */
function nakama_products_add_cors($response)
{
    $response->header('Access-Control-Allow-Origin', '*');
    $response->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
    $response->header('Access-Control-Allow-Headers', 'Content-Type, Authorization');
    // Evitar que LiteSpeed cachee respuestas del API: una respuesta vacía
    // cacheada dejaba categorías enteras "sin productos" hasta purgar.
    $response->header('X-LiteSpeed-Cache-Control', 'no-cache');
    $response->header('Cache-Control', 'no-cache, must-revalidate, max-age=0');
    return $response;
}

/**
 * Handler del preflight OPTIONS (CORS) compartido por los endpoints públicos.
 */
function nakama_products_preflight()
{
    return nakama_products_add_cors(rest_ensure_response(null));
}

// ============================================================================
// CACHÉ DE RESPUESTAS (transients)
// ============================================================================
// Construir cada respuesta ejecuta cientos de consultas (términos, imágenes y
// variaciones por producto) y las cabeceras no-cache — necesarias por el bug
// de respuestas vacías cacheadas en LiteSpeed — hacen que CADA visita pague
// ese costo completo: la carga de productos era muy lenta. El caché vive en
// transients del servidor (la BD responde en ms) y se invalida al instante
// cuando se guarda un producto, así que no reintroduce el problema de datos
// viejos que tenía LiteSpeed.

/** Sello de versión del caché: cambia cuando se edita/guarda un producto. */
function nakama_products_cache_version()
{
    return (string) get_option('nakama_products_cache_ver', '1');
}

/** Invalida TODO el caché de productos (las claves viejas expiran solas). */
function nakama_products_bump_cache()
{
    update_option('nakama_products_cache_ver', (string) microtime(true), false);
}

// Cualquier cambio relevante invalida: guardar/editar producto o stock,
// registrar ventas (afecta el orden de "más vendidos") y aprobar reseñas.
add_action('save_post_product', 'nakama_products_bump_cache');
add_action('woocommerce_update_product', 'nakama_products_bump_cache');
add_action('woocommerce_product_set_stock', 'nakama_products_bump_cache');
add_action('woocommerce_variation_set_stock', 'nakama_products_bump_cache');
add_action('woocommerce_recorded_sales', 'nakama_products_bump_cache');
add_action('transition_comment_status', 'nakama_products_bump_cache');
add_action('wp_insert_comment', 'nakama_products_bump_cache');

/** Clave de transient estable para un conjunto de parámetros. */
function nakama_products_cache_key($prefix, $parts)
{
    $parts[] = nakama_products_cache_version();
    $parts[] = NAKAMA_PRODUCTS_API_VER;
    return $prefix . '_' . md5(wp_json_encode($parts));
}

// ============================================================================
// REGISTRO DE RUTAS REST
// ============================================================================
add_action('rest_api_init', function () {

    // 1) Listado / búsqueda / paginación de productos.
    //    URL: https://nakamabordados.com/wp-json/nakama/v1/products
    register_rest_route('nakama/v1', '/products', array(
        array(
            'methods' => 'GET',
            'callback' => 'nakama_products_list',
            'permission_callback' => '__return_true', // Lectura pública.
        ),
        array(
            'methods' => 'OPTIONS',
            'callback' => 'nakama_products_preflight',
            'permission_callback' => '__return_true',
        ),
    ));

    // 2) Producto único (por slug), con variaciones.
    //    URL: https://nakamabordados.com/wp-json/nakama/v1/product?slug=<slug>
    register_rest_route('nakama/v1', '/product', array(
        array(
            'methods' => 'GET',
            'callback' => 'nakama_products_single',
            'permission_callback' => '__return_true',
        ),
        array(
            'methods' => 'OPTIONS',
            'callback' => 'nakama_products_preflight',
            'permission_callback' => '__return_true',
        ),
    ));

    // 3) Lista ligera de TODOS los slugs publicados (para generar rutas en build).
    //    URL: https://nakamabordados.com/wp-json/nakama/v1/product-slugs
    register_rest_route('nakama/v1', '/product-slugs', array(
        array(
            'methods' => 'GET',
            'callback' => 'nakama_products_slugs',
            'permission_callback' => '__return_true',
        ),
        array(
            'methods' => 'OPTIONS',
            'callback' => 'nakama_products_preflight',
            'permission_callback' => '__return_true',
        ),
    ));

    // 3.5) Catálogo público para Meta/Facebook en CSV.
    //      URL: https://nakamabordados.com/wp-json/nakama/v1/facebook-catalog
    register_rest_route('nakama/v1', '/facebook-catalog', array(
        array(
            'methods' => 'GET',
            'callback' => 'nakama_products_facebook_catalog',
            'permission_callback' => '__return_true',
        ),
        array(
            'methods' => 'OPTIONS',
            'callback' => 'nakama_products_preflight',
            'permission_callback' => '__return_true',
        ),
    ));

    // 4) Modo Mantenimiento GET/POST/OPTIONS
    register_rest_route('nakama/v1', '/maintenance', array(
        array(
            'methods' => 'GET',
            'callback' => 'nakama_get_maintenance_status',
            'permission_callback' => '__return_true',
        ),
        array(
            'methods' => 'POST',
            'callback' => 'nakama_set_maintenance_status',
            'permission_callback' => function () {
                return current_user_can('manage_options');
            },
        ),
        array(
            'methods' => 'OPTIONS',
            'callback' => 'nakama_products_preflight',
            'permission_callback' => '__return_true',
        ),
    ));

    // 5) Folio de cotización incremental
    register_rest_route('nakama/v1', '/next-folio', array(
        array(
            'methods' => array('GET', 'POST'),
            'callback' => 'nakama_products_get_next_folio',
            'permission_callback' => '__return_true',
        ),
        array(
            'methods' => 'OPTIONS',
            'callback' => 'nakama_products_preflight',
            'permission_callback' => '__return_true',
        ),
    ));

    // 6) Enviar valoración/reseña
    register_rest_route('nakama/v1', '/submit-review', array(
        array(
            'methods' => 'POST',
            'callback' => 'nakama_products_submit_review',
            'permission_callback' => '__return_true',
        ),
        array(
            'methods' => 'OPTIONS',
            'callback' => 'nakama_products_preflight',
            'permission_callback' => '__return_true',
        ),
    ));
});

function nakama_products_get_next_folio()
{
    // Default 11 => el primer folio es NK-12 (coincide con la semilla de arriba
    // para instalaciones nuevas donde la opción aún no existe).
    $current_folio = (int) get_option('nakama_quote_folio_counter', 11);
    $next_folio = $current_folio + 1;
    update_option('nakama_quote_folio_counter', $next_folio);
    
    $response = rest_ensure_response(array(
        'success' => true,
        'folio' => $next_folio,
        'formatted' => 'NK-' . $next_folio
    ));
    return nakama_products_add_cors($response);
}

function nakama_products_submit_review($request)
{
    $params = $request->get_json_params();
    if (empty($params)) {
        $params = $request->get_body_params();
    }

    $product_id = isset($params['product_id']) ? (int)$params['product_id'] : 0;
    $author_name = isset($params['name']) ? sanitize_text_field($params['name']) : '';
    $author_email = isset($params['email']) ? sanitize_email($params['email']) : '';
    $comment = isset($params['comment']) ? sanitize_textarea_field($params['comment']) : '';
    $rating = isset($params['rating']) ? (int)$params['rating'] : 5;

    if ($product_id <= 0 || empty($author_name) || empty($author_email) || empty($comment)) {
        $response = new WP_Error('missing_fields', 'Faltan campos obligatorios para la valoración.', array('status' => 400));
        return nakama_products_add_cors(rest_ensure_response($response));
    }

    if (!is_email($author_email) || 'product' !== get_post_type($product_id)) {
        $response = new WP_Error('invalid_fields', 'Revisa tu correo y vuelve a intentarlo.', array('status' => 400));
        return nakama_products_add_cors(rest_ensure_response($response));
    }
    $rating = max(1, min(5, $rating));

    // Límite por IP: las reseñas pueden traer fotos.
    $ip_key = 'nakama_review_rl_' . md5((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $attempts = (int) get_transient($ip_key);
    if ($attempts >= 5) {
        $response = new WP_Error('too_many_reviews', 'Enviaste varias valoraciones seguidas. Intenta de nuevo en una hora.', array('status' => 429));
        return nakama_products_add_cors(rest_ensure_response($response));
    }
    set_transient($ip_key, $attempts + 1, HOUR_IN_SECONDS);

    $photo_files = nakama_products_review_photo_files($request->get_file_params());
    if (is_wp_error($photo_files)) {
        return nakama_products_add_cors(rest_ensure_response($photo_files));
    }

    $commentdata = array(
        'comment_post_ID' => $product_id,
        'comment_author' => $author_name,
        'comment_author_email' => $author_email,
        'comment_content' => $comment,
        'comment_type' => 'review',
        'comment_approved' => 0, // Requiere aprobación manual
    );

    $comment_id = wp_insert_comment($commentdata);
    if ($comment_id) {
        update_comment_meta($comment_id, 'rating', $rating);
        $photo_ids = nakama_products_save_review_photos($photo_files, $product_id);
        if ($photo_ids) {
            update_comment_meta($comment_id, 'nakama_review_photos', $photo_ids);
        }
        $response = rest_ensure_response(array(
            'success' => true,
            'message' => 'Valoración enviada correctamente. Será visible una vez aprobada.'
        ));
        return nakama_products_add_cors($response);
    }

    $response = new WP_Error('insert_failed', 'No se pudo guardar la valoración.', array('status' => 500));
    return nakama_products_add_cors(rest_ensure_response($response));
}

const NAKAMA_REVIEW_MAX_PHOTOS = 2;
const NAKAMA_REVIEW_MAX_PHOTO_BYTES = 3145728; // 3 MB

/**
 * Normaliza y valida las fotos subidas en el campo photos[] (jpg, png o webp,
 * máximo 2 de 3 MB). Comprueba el contenido real del archivo, no solo la extensión.
 *
 * @return array<int, array>|WP_Error
 */
function nakama_products_review_photo_files($file_params)
{
    if (empty($file_params['photos']) || !is_array($file_params['photos'])) {
        return array();
    }
    $raw = $file_params['photos'];
    $files = array();
    if (is_array($raw['name'] ?? null)) {
        foreach ($raw['name'] as $index => $name) {
            $files[] = array(
                'name' => $name,
                'type' => $raw['type'][$index] ?? '',
                'tmp_name' => $raw['tmp_name'][$index] ?? '',
                'error' => $raw['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                'size' => $raw['size'][$index] ?? 0,
            );
        }
    } else {
        $files[] = $raw;
    }
    $files = array_values(array_filter($files, function ($file) {
        return UPLOAD_ERR_NO_FILE !== (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    }));

    if (count($files) > NAKAMA_REVIEW_MAX_PHOTOS) {
        return new WP_Error('too_many_photos', 'Puedes subir hasta 2 fotos.', array('status' => 400));
    }

    $allowed = array('image/jpeg' => true, 'image/png' => true, 'image/webp' => true);
    foreach ($files as $file) {
        if (UPLOAD_ERR_OK !== (int) $file['error'] || !is_uploaded_file($file['tmp_name'])) {
            return new WP_Error('photo_upload_failed', 'No se pudo subir una de las fotos.', array('status' => 400));
        }
        if ((int) $file['size'] > NAKAMA_REVIEW_MAX_PHOTO_BYTES) {
            return new WP_Error('photo_too_large', 'Cada foto puede pesar hasta 3 MB.', array('status' => 400));
        }
        $info = @getimagesize($file['tmp_name']);
        $check = wp_check_filetype_and_ext($file['tmp_name'], $file['name']);
        if (!$info || empty($allowed[$info['mime']]) || empty($check['type']) || empty($allowed[$check['type']])) {
            return new WP_Error('photo_invalid_type', 'Las fotos deben ser JPG, PNG o WEBP.', array('status' => 400));
        }
    }
    return $files;
}

/** Guarda las fotos validadas en la biblioteca de medios. @return int[] */
function nakama_products_save_review_photos(array $files, $product_id)
{
    if (!$files) {
        return array();
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $ids = array();
    foreach ($files as $file) {
        $file['name'] = 'resena-' . (int) $product_id . '-' . wp_generate_password(8, false) . '.' . strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $attachment_id = media_handle_sideload($file, (int) $product_id, 'Foto de reseña');
        if (!is_wp_error($attachment_id)) {
            $ids[] = (int) $attachment_id;
        }
    }
    return $ids;
}

function nakama_products_catalog_clean_text($value)
{
    $text = wp_strip_all_tags((string) $value);
    $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

function nakama_products_catalog_csv_cell($value)
{
    $text = (string) $value;
    if (preg_match('/[",\r\n]/', $text)) {
        return '"' . str_replace('"', '""', $text) . '"';
    }
    return $text;
}

function nakama_products_catalog_price($price)
{
    $amount = (float) $price;
    return $amount > 0 ? number_format($amount, 2, '.', '') . ' MXN' : '';
}

function nakama_products_catalog_product_link($product)
{
    // Ficha estática del frontend (/producto/<slug>/). Si aún no existe (producto
    // nuevo antes del build diario), el .htaccess redirige a /product/?slug=.
    $slug = $product->get_slug();
    if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
        return home_url('/producto/' . $slug . '/');
    }
    return home_url('/product/?slug=' . rawurlencode($slug));
}

function nakama_products_catalog_image($product, $variation = null)
{
    if ($variation instanceof WC_Product && $variation->get_image_id()) {
        $url = wp_get_attachment_url($variation->get_image_id());
        if ($url) {
            return $url;
        }
    }

    if ($product->get_image_id()) {
        $url = wp_get_attachment_url($product->get_image_id());
        if ($url) {
            return $url;
        }
    }

    return '';
}

function nakama_products_catalog_write_row($row)
{
    echo implode(',', array_map('nakama_products_catalog_csv_cell', $row)) . "\n";
}

function nakama_products_catalog_quantity($product)
{
    if (function_exists('nakama_wh_effective_stock') && $product->is_type('variation')) {
        list($stock) = nakama_wh_effective_stock($product);
        if (is_numeric($stock)) {
            return max(0, (int) $stock);
        }
    }

    if ($product->managing_stock()) {
        $stock = $product->get_stock_quantity();
        return is_numeric($stock) ? max(0, (int) $stock) : 0;
    }

    return $product->is_in_stock() ? 1 : 0;
}

function nakama_products_catalog_variation_title($product, $variation)
{
    $parts = array();
    foreach ($variation->get_variation_attributes() as $taxonomy => $value) {
        if ('' === (string) $value) {
            continue;
        }

        $taxonomy = str_replace('attribute_', '', (string) $taxonomy);
        $term = taxonomy_exists($taxonomy) ? get_term_by('slug', $value, $taxonomy) : null;
        $parts[] = $term && !is_wp_error($term) ? $term->name : $value;
    }

    return $parts ? $product->get_name() . ' - ' . implode(' / ', $parts) : $product->get_name();
}

function nakama_products_catalog_send_headers()
{
    status_header(200);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: inline; filename="nakama-facebook-catalog.csv"');
    header('Cache-Control: public, max-age=300');
    header('Access-Control-Allow-Origin: *');
    header('X-Content-Type-Options: nosniff');
}

function nakama_products_facebook_catalog($request)
{
    @set_time_limit(0);
    ignore_user_abort(true);
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }

    nakama_products_catalog_send_headers();

    $headers = array('id', 'item_group_id', 'title', 'description', 'availability', 'condition', 'price', 'link', 'image_link', 'brand', 'google_product_category', 'quantity_to_sell_on_facebook');
    nakama_products_catalog_write_row($headers);

    if ('1' === (string) $request->get_param('diagnostic')) {
        nakama_products_catalog_write_row(array(
            'NAKAMA-DIAGNOSTIC',
            '',
            'Nakama diagnostic product',
            'Endpoint diagnostic row',
            'in stock',
            'new',
            '1.00 MXN',
            home_url('/'),
            home_url('/favicon.ico'),
            'Nakama Bordados',
            'Apparel & Accessories > Clothing',
            '1',
        ));
        exit;
    }

    $page = 1;
    $per_page = 10;
    $rows_written = 0;

    do {
        $result = wc_get_products(array(
            'status' => 'publish',
            'visibility' => 'visible',
            'limit' => $per_page,
            'page' => $page,
            'paginate' => true,
            'orderby' => 'ID',
            'order' => 'ASC',
            'return' => 'objects',
        ));

        $products = is_object($result) && isset($result->products) && is_array($result->products)
            ? $result->products
            : array();
        $max_pages = is_object($result) && isset($result->max_num_pages)
            ? max(1, (int) $result->max_num_pages)
            : 1;

        foreach ($products as $product) {
            if (!$product instanceof WC_Product) {
                continue;
            }

            $rows_written += nakama_products_catalog_write_product($product);
            if (0 === $rows_written % 100) {
                flush();
            }
        }

        $page++;
    } while ($page <= $max_pages);

    exit;
}

function nakama_products_catalog_write_product($product)
{
    $description = nakama_products_catalog_clean_text($product->get_description());
    if ('' === $description) {
        $description = nakama_products_catalog_clean_text($product->get_short_description());
    }
    if ('' === $description) {
        $description = nakama_products_catalog_clean_text($product->get_name());
    }

    $base = array(
        'description' => $description,
        'condition' => 'new',
        'link' => nakama_products_catalog_product_link($product),
        'brand' => 'Nakama Bordados',
        'google_product_category' => 'Apparel & Accessories > Clothing',
    );

    if ($product->is_type('variable')) {
        $written = 0;
        foreach ($product->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);
            if (!$variation instanceof WC_Product || !$variation->exists() || !$variation->is_purchasable()) {
                continue;
            }

            $price = nakama_products_catalog_price($variation->get_price());
            $image = nakama_products_catalog_image($product, $variation);
            if ('' === $price || '' === $image) {
                continue;
            }

            $quantity = nakama_products_catalog_quantity($variation);
            nakama_products_catalog_write_row(array(
                'id' => (string) $variation->get_id(),
                'item_group_id' => (string) $product->get_id(),
                'title' => nakama_products_catalog_variation_title($product, $variation),
                'description' => $base['description'],
                'availability' => $quantity > 0 ? 'in stock' : 'out of stock',
                'condition' => $base['condition'],
                'price' => $price,
                'link' => $base['link'],
                'image_link' => $image,
                'brand' => $base['brand'],
                'google_product_category' => $base['google_product_category'],
                'quantity_to_sell_on_facebook' => (string) $quantity,
            ));
            $written++;
        }

        return $written;
    }

    $price = nakama_products_catalog_price($product->get_price());
    $image = nakama_products_catalog_image($product);
    if ('' === $price || '' === $image) {
        return 0;
    }

    $quantity = nakama_products_catalog_quantity($product);
    nakama_products_catalog_write_row(array(
        'id' => (string) $product->get_id(),
        'item_group_id' => '',
        'title' => $product->get_name(),
        'description' => $base['description'],
        'availability' => $quantity > 0 ? 'in stock' : 'out of stock',
        'condition' => $base['condition'],
        'price' => $price,
        'link' => $base['link'],
        'image_link' => $image,
        'brand' => $base['brand'],
        'google_product_category' => $base['google_product_category'],
        'quantity_to_sell_on_facebook' => (string) $quantity,
    ));

    return 1;
}

// ============================================================================
// CONSTRUCTORES DE OBJETOS (mapean WC_Product -> shape del frontend)
// ============================================================================

/**
 * Construye un objeto Variation a partir de un WC_Product_Variation.
 * Coincide con el tipo `Variation` de src/types/product.ts.
 */
/**
 * srcset de una imagen (todos los tamaños intermedios que genera WordPress,
 * p. ej. 100/150/300/600/768 px). Las tarjetas y miniaturas lo usan para no
 * descargar el original de 1080 px o más. '' si no hay tamaños.
 */
function nakama_products_image_srcset($attachment_id)
{
    $srcset = wp_get_attachment_image_srcset((int) $attachment_id, 'full');
    return is_string($srcset) ? $srcset : '';
}

function nakama_products_build_variation($variation)
{
    if (!$variation instanceof WC_Product) {
        return null;
    }

    $variation_id = $variation->get_id();

    // SKU: usar el de WC o generar uno estable "WP-VAR-<id>".
    $sku = $variation->get_sku();
    if (empty($sku)) {
        $sku = 'WP-VAR-' . $variation_id;
    }

    // Precio numérico actual (WC ya resuelve oferta vs regular en get_price())
    // y precio regular para poder mostrar el descuento tachado en el frontend.
    $price = (float) $variation->get_price();
    $regular_price = (float) $variation->get_regular_price();

    // Imagen específica de la variación (si tiene), si no [].
    $images = array();
    $image_srcsets = array();
    $image_id = $variation->get_image_id();
    if ($image_id) {
        $url = wp_get_attachment_url($image_id);
        if ($url) {
            $images[] = $url;
            $image_srcsets[] = nakama_products_image_srcset($image_id);
        }
    }

    // Atributos: get_attributes() devuelve [ 'pa_color' => 'rojo', ... ] (valores = slug del término).
    $attributes = array();
    foreach ($variation->get_attributes() as $attr_key => $attr_value) {
        if ('' === $attr_value || null === $attr_value) {
            continue;
        }

        $label_key = nakama_products_normalize_attribute_key($attr_key);

        // Si es taxonomía global, convertir el slug del término a su nombre legible.
        $display_value = $attr_value;
        if (taxonomy_exists($attr_key)) {
            $term = get_term_by('slug', $attr_value, $attr_key);
            if ($term && !is_wp_error($term)) {
                $display_value = $term->name;
            }
        }

        $attributes[$label_key] = wp_specialchars_decode($display_value);
    }

    // Stock efectivo desde el almacén de SKU base (plugin nakama-warehouse).
    // null = fuera del sistema o clave aún no capturada → disponible/ilimitado.
    // int  = existencias reales de la prenda base compartida (0 = agotado).
    // Con el plugin de almacén desactivado se devuelve null (comportamiento seguro:
    // nada se marca agotado).
    $stock = null;
    $base  = null;
    if ( function_exists( 'nakama_wh_effective_stock' ) ) {
        list( $stock, $base ) = nakama_wh_effective_stock( $variation );
    }

    return array(
        'id' => (string) $variation_id,
        'databaseId' => (int) $variation_id,
        'sku' => $sku,
        'price' => $price,
        'regularPrice' => $regular_price,
        'images' => $images,
        'imageSrcsets' => $image_srcsets, // alineado con images.
        'attributes' => (object) $attributes, // objeto JSON, no array, incluso vacío.
        'stock' => $stock,
        'baseSku' => $base,
    );
}

/**
 * Construye un objeto Product completo a partir de un WC_Product.
 * Coincide con el tipo `Product` de src/types/product.ts.
 *
 * $light = true (listados): omite descripción y reseñas — las tarjetas de la
 * tienda/sliders no las usan y get_comments por producto encarecía cada
 * listado. El detalle del producto (endpoint /product) siempre va completo.
 */
function nakama_products_build_product($product, $light = false)
{
    if (!$product instanceof WC_Product) {
        return null;
    }

    $database_id = $product->get_id();

    // id = slug (post_name); identificador primario usado en /product/<id>.
    $slug = $product->get_slug();

    // SKU: WC o "WP-<id>".
    $sku = $product->get_sku();
    if (empty($sku)) {
        $sku = 'WP-' . $database_id;
    }

    // Precio numérico actual (oferta si aplica, si no regular) y precio
    // regular para el tachado de descuentos. En variables, el regular del
    // rango más barato (las tarjetas muestran "desde" el precio mínimo).
    $price = (float) $product->get_price();
    if ($product->is_type('variable') && method_exists($product, 'get_variation_regular_price')) {
        $regular_price = (float) $product->get_variation_regular_price('min');
    } else {
        $regular_price = (float) $product->get_regular_price();
    }

    // Categorías -> array de SLUGS.
    $categories = wp_get_post_terms($database_id, 'product_cat', array('fields' => 'slugs'));
    if (is_wp_error($categories)) {
        $categories = array();
    }

    // Tags -> array de NOMBRES.
    $tags = wp_get_post_terms($database_id, 'product_tag', array('fields' => 'names'));
    if (is_wp_error($tags)) {
        $tags = array();
    }

    // Imágenes: destacada primero, luego galería.
    // imageSrcsets va alineado con images (mismo índice) con los tamaños
    // intermedios de cada imagen.
    $images = array();
    $image_srcsets = array();
    $image_ids = array_merge(array($product->get_image_id()), $product->get_gallery_image_ids());
    foreach ($image_ids as $image_id) {
        if (!$image_id) {
            continue;
        }
        $url = wp_get_attachment_url($image_id);
        if ($url) {
            $images[] = $url;
            $image_srcsets[] = nakama_products_image_srcset($image_id);
        }
    }

    // Tipo: 'variable' o 'simple' (cualquier otro tipo se trata como simple para el frontend).
    $type = $product->is_type('variable') ? 'variable' : 'simple';

    // Variaciones: [] para simples; para variables recorrer los hijos.
    $variations = array();
    if ('variable' === $type) {
        foreach ($product->get_children() as $child_id) {
            $child = wc_get_product($child_id);
            $built = nakama_products_build_variation($child);
            if ($built) {
                $variations[] = $built;
            }
        }
    }

    // Rating: promedio de WC o 5 si no hay reseñas.
    $rating = (float) $product->get_average_rating();
    if ($rating <= 0) {
        $rating = 5;
    }

    // Ventas reales (total_sales de WooCommerce). El frontend lo muestra como
    // "N vendidos", así que nunca se inventa: 0 significa sin ventas aún.
    $sales_count = max(0, (int) $product->get_total_sales());

    // Obtener valoraciones reales de WooCommerce (solo en modo completo).
    $reviews = array();
    $comments = $light ? array() : get_comments(array(
        'post_id' => $database_id,
        'status' => 'approve',
        'type' => 'review'
    ));

    if (!empty($comments) && !is_wp_error($comments)) {
        foreach ($comments as $comment) {
            $review_rating = (int) get_comment_meta($comment->comment_ID, 'rating', true);
            if ($review_rating <= 0) {
                $review_rating = 5;
            }
            
            $review_date = human_time_diff(get_comment_date('U', $comment->comment_ID), current_time('timestamp'));
            
            $photos = array();
            foreach ((array) get_comment_meta($comment->comment_ID, 'nakama_review_photos', true) as $photo_id) {
                $full = wp_get_attachment_image_url((int) $photo_id, 'large');
                if ($full) {
                    $photos[] = array(
                        'full' => $full,
                        'thumb' => wp_get_attachment_image_url((int) $photo_id, 'thumbnail') ?: $full,
                    );
                }
            }

            $reviews[] = array(
                'id' => (string) $comment->comment_ID,
                'name' => esc_html($comment->comment_author),
                'rating' => $review_rating,
                'comment' => esc_html($comment->comment_content),
                'date' => sprintf('Hace %s', $review_date),
                'photos' => $photos,
            );
        }
    }

    return array(
        'id' => (string) $slug,
        'databaseId' => (int) $database_id,
        'name' => wp_specialchars_decode($product->get_name()),
        'sku' => $sku,
        'price' => $price,
        'regularPrice' => $regular_price,
        'description' => $light ? '' : $product->get_description(), // HTML permitido.
        'categories' => array_values($categories),
        'tags' => array_values($tags),
        'images' => $images,
        'imageSrcsets' => $image_srcsets,
        'type' => $type,
        'variations' => $variations,
        'rating' => $rating,
        'salesCount' => $sales_count,
        'reviews' => $reviews,
        // Producto del plugin Nakama Gift Cards: la ficha oculta tallas y envío.
        'isGiftCard' => 'yes' === $product->get_meta('_nakama_gift_card'),
    );
}

// ============================================================================
// 1) HANDLER: LISTADO / BÚSQUEDA / PAGINACIÓN
// ============================================================================
function nakama_products_list($request)
{
    // Sanitizar parámetros de entrada.
    $limit = absint($request->get_param('limit'));
    $offset = absint($request->get_param('offset'));
    $category = sanitize_text_field((string) $request->get_param('category'));
    $tag = sanitize_text_field((string) $request->get_param('tag'));
    $search = sanitize_text_field((string) $request->get_param('search'));
    $orderby = sanitize_text_field((string) $request->get_param('orderby'));

    if ($limit <= 0) {
        $limit = 20; // Por defecto.
    }
    // offset ya es >= 0 gracias a absint().

    // Caché servidor: la misma consulta se sirve desde transient hasta que un
    // producto cambie (ver nakama_products_bump_cache).
    $cache_key = nakama_products_cache_key('nkp_list', array($limit, $offset, $category, $tag, $search, $orderby));
    $cached = get_transient($cache_key);
    if (false !== $cached && is_array($cached)) {
        return nakama_products_add_cors(rest_ensure_response($cached));
    }

    // Construir argumentos para wc_get_products (devuelve precios/variaciones correctos).
    // Pedimos limit+1 para saber si hay página siguiente sin un COUNT extra.
    // visibility=visible: excluye productos ocultos del catálogo (p. ej. el
    // producto interno "Cotización Personalizada Nakama").
    $args = array(
        'status' => 'publish',
        'visibility' => 'visible',
        'limit' => $limit + 1,
        'offset' => $offset,
        'orderby' => 'date',
        'order' => 'DESC',
        'return' => 'objects',
    );

    // orderby=sales: más vendidos primero (contador total_sales de WooCommerce).
    if ('sales' === $orderby) {
        $args['orderby'] = 'meta_value_num';
        $args['meta_key'] = 'total_sales';
        $args['order'] = 'DESC';
    }

    // Filtro por categoría (slug). WC 'category' acepta slugs e incluye hijos por defecto.
    if (!empty($category)) {
        $args['category'] = array($category);
    }

    // Filtro por tag (slug).
    if (!empty($tag)) {
        $args['tag'] = array($tag);
    }

    // Búsqueda de texto en título/contenido.
    if (!empty($search)) {
        $args['s'] = $search;
    }

    $wc_products = wc_get_products($args);
    if (!is_array($wc_products)) {
        $wc_products = array();
    }

    // Determinar si hay página siguiente (obtuvimos más de $limit).
    $has_next_page = count($wc_products) > $limit;
    if ($has_next_page) {
        // Descartar el elemento extra usado solo para la detección.
        $wc_products = array_slice($wc_products, 0, $limit);
    }

    // Mapear al shape del frontend (modo ligero: sin descripción ni reseñas).
    $products = array();
    foreach ($wc_products as $wc_product) {
        $built = nakama_products_build_product($wc_product, true);
        if ($built) {
            $products[] = $built;
        }
    }

    // Paginación basada en offset. endCursor = String(offset+limit) si hay más, si no null.
    $end_cursor = $has_next_page ? (string) ($offset + $limit) : null;

    // categories/tags solo se incluyen cuando hay `search` y es la primera página (offset 0).
    $categories = array();
    $tags = array();
    if (!empty($search) && 0 === $offset) {
        $categories = nakama_products_search_categories($search);
        $tags = nakama_products_search_tags($search);
    }

    $payload = array(
        'products' => $products,
        'pageInfo' => array(
            'hasNextPage' => (bool) $has_next_page,
            'endCursor' => $end_cursor,
        ),
        'categories' => $categories,
        'tags' => $tags,
    );

    // Solo cachear respuestas con productos: una vacía (fallo transitorio)
    // dejaría una categoría "sin productos" hasta la siguiente invalidación.
    if (!empty($products)) {
        set_transient($cache_key, $payload, 15 * MINUTE_IN_SECONDS);
    }

    return nakama_products_add_cors(rest_ensure_response($payload));
}

/**
 * Categorías (product_cat) cuyo nombre coincide con la búsqueda.
 * Shape WPCategory = { id, name, slug, parentSlug }.
 */
function nakama_products_search_categories($search)
{
    $terms = get_terms(array(
        'taxonomy' => 'product_cat',
        'hide_empty' => false,
        'search' => $search,
        'number' => 20,
    ));

    if (is_wp_error($terms) || empty($terms)) {
        return array();
    }

    $out = array();
    foreach ($terms as $term) {
        // Resolver el slug del padre (o null si es raíz).
        $parent_slug = null;
        if ($term->parent) {
            $parent = get_term($term->parent, 'product_cat');
            if ($parent && !is_wp_error($parent)) {
                $parent_slug = $parent->slug;
            }
        }

        $out[] = array(
            'id' => (int) $term->term_id,
            'name' => $term->name,
            'slug' => $term->slug,
            'parentSlug' => $parent_slug,
        );
    }

    return $out;
}

/**
 * Tags (product_tag) cuyo nombre coincide con la búsqueda.
 * Shape WPTag = { databaseId, name, slug }.
 */
function nakama_products_search_tags($search)
{
    $terms = get_terms(array(
        'taxonomy' => 'product_tag',
        'hide_empty' => false,
        'search' => $search,
        'number' => 20,
    ));

    if (is_wp_error($terms) || empty($terms)) {
        return array();
    }

    $out = array();
    foreach ($terms as $term) {
        $out[] = array(
            'databaseId' => (int) $term->term_id,
            'name' => $term->name,
            'slug' => $term->slug,
        );
    }

    return $out;
}

// ============================================================================
// 2) HANDLER: PRODUCTO ÚNICO POR SLUG
// ============================================================================
function nakama_products_single($request)
{
    $slug = sanitize_title((string) $request->get_param('slug'));

    if (empty($slug)) {
        return new WP_Error('missing_slug', 'El parámetro slug es requerido', array('status' => 400));
    }

    // Caché servidor por slug (se invalida al guardar cualquier producto).
    $cache_key = nakama_products_cache_key('nkp_single', array($slug));
    $cached = get_transient($cache_key);
    if (false !== $cached && is_array($cached)) {
        return nakama_products_add_cors(rest_ensure_response($cached));
    }

    // Buscar el post por su post_name (slug) dentro del tipo 'product'.
    $post = get_page_by_path($slug, OBJECT, 'product');

    if (!$post || 'publish' !== $post->post_status) {
        return new WP_Error('not_found', 'Producto no encontrado', array('status' => 404));
    }

    $product = wc_get_product($post->ID);
    if (!$product) {
        return new WP_Error('not_found', 'Producto no encontrado', array('status' => 404));
    }

    // Productos ocultos del catálogo (p. ej. el interno de cotizaciones):
    // no exponerlos ni por slug directo.
    if ('hidden' === $product->get_catalog_visibility()) {
        return new WP_Error('not_found', 'Producto no encontrado', array('status' => 404));
    }

    $built = nakama_products_build_product($product);
    if (!$built) {
        return new WP_Error('not_found', 'Producto no encontrado', array('status' => 404));
    }

    set_transient($cache_key, $built, 15 * MINUTE_IN_SECONDS);

    return nakama_products_add_cors(rest_ensure_response($built));
}

// ============================================================================
// 3) HANDLER: LISTA DE SLUGS (rápida, $wpdb directo)
// ============================================================================
function nakama_products_slugs($request)
{
    global $wpdb;

    // Una sola consulta directa a wp_posts por velocidad (se llama en build time).
    // El NOT IN excluye productos ocultos del catálogo/búsqueda (taxonomía
    // product_visibility), como el producto interno de cotizaciones.
    $slugs = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT p.post_name FROM {$wpdb->posts} p
             WHERE p.post_type = %s AND p.post_status = %s AND p.post_name != ''
               AND p.ID NOT IN (
                 SELECT tr.object_id
                 FROM {$wpdb->term_relationships} tr
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                 INNER JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
                 WHERE tt.taxonomy = 'product_visibility'
                   AND t.slug IN ('exclude-from-catalog', 'exclude-from-search')
               )",
            'product',
            'publish'
        )
    );

    if (!is_array($slugs)) {
        $slugs = array();
    }

    return nakama_products_add_cors(rest_ensure_response(array(
        'slugs' => array_values($slugs),
    )));
}

// ============================================================================
// 4) HANDLER: MODO MANTENIMIENTO
// ============================================================================
function nakama_get_maintenance_status()
{
    $enabled = get_option('nakama_maintenance_mode', 'off') === 'on';

    $message = get_option('nakama_maintenance_message', 'Estamos preparando nuevos diseños increíbles para ti. ¡Volvemos muy pronto!');
    $image = get_option('nakama_maintenance_image', 'https://nakamabordados.com/wp-content/uploads/2026/05/OPCR05-1.avif');
    $facebook = get_option('nakama_maintenance_fb', 'https://www.facebook.com/Nakamabordados');
    $instagram = get_option('nakama_maintenance_ig', 'https://www.instagram.com/nakama_bordados/');
    $tiktok = get_option('nakama_maintenance_tt', 'https://www.tiktok.com/@nakamabordados');

    return nakama_products_add_cors(rest_ensure_response(array(
        'maintenanceMode' => $enabled,
        'message' => $message,
        'image' => $image,
        'socialLinks' => array(
            'facebook' => $facebook,
            'instagram' => $instagram,
            'tiktok' => $tiktok,
        ),
    )));
}

function nakama_set_maintenance_status($request)
{
    $params = $request->get_json_params();
    $enabled = isset($params['enabled']) ? (bool) $params['enabled'] : false;

    update_option('nakama_maintenance_mode', $enabled ? 'on' : 'off');

    return nakama_products_add_cors(rest_ensure_response(array(
        'success' => true,
        'maintenanceMode' => $enabled,
    )));
}

// Bypassear el chequeo de nonce de WordPress solo para el endpoint de mantenimiento
add_filter('rest_authentication_errors', function ($result) {
    if (is_wp_error($result) && $result->get_error_code() === 'rest_cookie_invalid_nonce') {
        if (isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/nakama/v1/maintenance') !== false) {
            return null; // Bypassear error de nonce
        }
    }
    return $result;
}, 99);
