<?php
/**
 * Plugin Name: Nakama Checkout Tools
 * Description: Endpoints REST para validación de cupones, moneda, SSO, social login, pedidos de cotización, registro de clientes y sincronización de base de datos local (Next.js).
 * Version: 3.7.0
 * Author: Nakama
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( is_readable( __DIR__ . '/nakama-checkout-restock.php' ) ) {
    require_once __DIR__ . '/nakama-checkout-restock.php';
}

if ( is_readable( __DIR__ . '/nakama-review-requests.php' ) ) {
    require_once __DIR__ . '/nakama-review-requests.php';
}

if ( is_readable( __DIR__ . '/nakama-meta-purchase.php' ) ) {
    require_once __DIR__ . '/nakama-meta-purchase.php';
}

if ( is_readable( __DIR__ . '/nakama-static-snapshots.php' ) ) {
    require_once __DIR__ . '/nakama-static-snapshots.php';
}

// Keep the existing checkout available while an FTP deployment copies the modules.
if ( is_readable( __DIR__ . '/nakama-sales-carts.php' ) && is_readable( __DIR__ . '/nakama-sales-carts-admin.php' ) ) {
    require_once __DIR__ . '/nakama-sales-carts.php';
    if ( is_admin() ) {
        require_once __DIR__ . '/nakama-sales-carts-admin.php';
    }
}

// Duración de la sesión: el plugin "WPGraphQL JWT Authentication" (el que
// emite el authToken que usa el frontend, ver nakama_sso_set_cookie abajo)
// expira el token a los 300 segundos (5 minutos) por defecto vía este
// filtro. Se extiende a 2 horas para que el cliente no tenga que
// reloguearse a cada rato en Mi Cuenta/checkout. Solo aplica a tokens
// emitidos DESPUÉS de activar este cambio; las sesiones ya iniciadas
// conservan la expiración con la que se emitieron.
add_filter( 'graphql_jwt_auth_expire', function ( $expiration ) {
    return 2 * HOUR_IN_SECONDS;
} );

add_action( 'rest_api_init', function () {
    // Endpoint para checar el valor de un cupón
    register_rest_route( 'nakama/v1', '/check-coupon', array(
        'methods' => 'GET',
        'callback' => 'nakama_check_coupon_logic',
        'permission_callback' => '__return_true'
    ) );

    // SSO: convierte el JWT del frontend (que ya autentica esta petición vía
    // el plugin de WPGraphQL JWT) en las cookies de sesión de WordPress.
    // Usos: abrir /wp-admin sin re-login (admins) y mantener la sesión del
    // cliente en el checkout de WooCommerce (el bridge deja de ser "invitado").
    // Cualquier usuario logueado; no acepta usuario por parámetro (usa el del token).
    register_rest_route( 'nakama/v1', '/sso', array(
        'methods' => 'POST',
        'callback' => 'nakama_sso_set_cookie',
        'permission_callback' => 'is_user_logged_in'
    ) );

    // Pedido de cotización: al terminar una cotización en el cotizador se crea
    // un pedido "En espera" en WooCommerce con el folio (NK-xxxx) como número
    // de pedido. El cliente lo ve en Mi Cuenta y, cuando el taller asigna el
    // precio (editando el pedido y pasándolo a "Pendiente de pago"), puede pagar.
    // Si llega un JWT válido el pedido se asocia a ese usuario; si no, queda
    // como invitado con el email del formulario.
    register_rest_route( 'nakama/v1', '/quote-order', array(
        'methods' => 'POST',
        'callback' => 'nakama_create_quote_order',
        'permission_callback' => '__return_true'
    ) );

    // PDF de cotización: el cotizador sube aquí (multipart) el PDF generado en el
    // navegador para dejarlo guardado en el servidor y vinculado al pedido de
    // cotización (folio NK-xxxx). El pedido pagado lo hereda y el panel de
    // Producción lo muestra. Público como /quote-order (mismo momento del flujo);
    // se acota con escritura única, estado on-hold y ventana temporal (ver abajo).
    register_rest_route( 'nakama/v1', '/quote-pdf', array(
        'methods' => 'POST',
        'callback' => 'nakama_quote_pdf_upload',
        'permission_callback' => '__return_true'
    ) );

    // Info de moneda: expone el tipo de cambio MXN->USD que usa el snippet
    // "ImperioDev Currency Global V15.7" para que el frontend Next muestre
    // exactamente los mismos montos que el checkout de WooCommerce.
    register_rest_route( 'nakama/v1', '/currency', array(
        'methods' => 'GET',
        'callback' => 'nakama_currency_info',
        'permission_callback' => '__return_true'
    ) );

    // Registro de clientes: crea una cuenta de cliente de WooCommerce desde el
    // frontend estático (Next.js export). El sitio headless no expone el
    // registro nativo de WooCommerce, así que este endpoint lo suple creando
    // un cliente real (rol 'customer', correo de bienvenida). El frontend
    // inicia sesión enseguida con las mismas credenciales para obtener el JWT.
    register_rest_route( 'nakama/v1', '/register', array(
        'methods' => 'POST',
        'callback' => 'nakama_register_customer',
        'permission_callback' => '__return_true'
    ) );

    // Edición de la cuenta propia. La identidad se toma exclusivamente de la
    // sesión autenticada; el cliente no puede enviar un ID, correo o rol.
    register_rest_route( 'nakama/v1', '/account/profile', array(
        'methods'             => 'POST',
        'callback'            => 'nakama_update_account_profile',
        'permission_callback' => 'is_user_logged_in',
    ) );

    // Cierre remoto de la cookie sembrada por /sso. Es público porque borrar
    // una cookie solo afecta al navegador que realiza la petición.
    register_rest_route( 'nakama/v1', '/logout', array(
        'methods'             => 'POST',
        'callback'            => 'nakama_logout_session',
        'permission_callback' => '__return_true',
    ) );

    // Datos mínimos para la confirmación headless. El order key funciona como
    // credencial de un solo pedido y se valida dentro del callback.
    register_rest_route( 'nakama/v1', '/order-confirmation', array(
        'methods' => 'GET',
        'callback' => 'nakama_get_order_confirmation',
        'permission_callback' => '__return_true'
    ) );
});

/** Construye el destino headless que reemplaza la plantilla thankyou de Woo. */
function nakama_order_confirmation_url( $order ) {
    if ( ! $order || ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'get_order_key' ) ) {
        return '';
    }

    // `order-received` conserva la señal de conversión esperada por Meta Pixel.
    // El fragmento no se envía al servidor ni a Analytics: evita que la clave
    // del pedido termine en logs o métricas y el frontend la lee en el navegador.
    return home_url( '/pedido-confirmado/order-received/' )
        . '#order=' . rawurlencode( (string) $order->get_id() )
        . '&key=' . rawurlencode( (string) $order->get_order_key() );
}

/** Mantiene WooCommerce como procesador de pago y devuelve al frontend. */
function nakama_checkout_return_url( $return_url, $order = null ) {
    $headless_url = nakama_order_confirmation_url( $order );
    return $headless_url ?: $return_url;
}
add_filter( 'woocommerce_get_return_url', 'nakama_checkout_return_url', 20, 2 );
add_filter( 'woocommerce_get_checkout_order_received_url', 'nakama_checkout_return_url', 20, 2 );

/** Valida una URL thankyou antigua antes de enviarla al frontend. */
function nakama_legacy_confirmation_destination( $order_id, $key ) {
    $order = $order_id ? wc_get_order( (int) $order_id ) : false;
    $key   = sanitize_text_field( (string) $key );

    if ( ! $order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
        return '';
    }

    return nakama_order_confirmation_url( $order );
}

/** Evita que enlaces thankyou existentes vuelvan a mostrar la plantilla Woo. */
function nakama_redirect_legacy_order_received() {
    if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
        return;
    }

    $order_id = (int) get_query_var( 'order-received' );
    $key      = isset( $_GET['key'] ) ? wp_unslash( $_GET['key'] ) : '';
    $target   = nakama_legacy_confirmation_destination( $order_id, $key );

    if ( $target ) {
        wp_safe_redirect( $target );
        exit;
    }
}
add_action( 'template_redirect', 'nakama_redirect_legacy_order_received', 5 );

/** Entrega únicamente los datos que necesita la confirmación del pedido. */
function nakama_get_order_confirmation( WP_REST_Request $request ) {
    $order_id = (int) $request->get_param( 'order' );
    $key      = sanitize_text_field( (string) $request->get_param( 'key' ) );
    $order    = $order_id > 0 ? wc_get_order( $order_id ) : false;

    if ( ! $order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
        return new WP_Error(
            'nakama_order_not_found',
            'No pudimos validar este pedido.',
            array( 'status' => 404 )
        );
    }

    if ( 'GET' === $request->get_method() ) {
        do_action( 'nakama_order_confirmation_viewed', $order );
    }

    $payment_method       = (string) $order->get_payment_method();
    $transfer_instructions = '';
    $bank_accounts         = array();

    if ( 'bacs' === $payment_method ) {
        $settings              = get_option( 'woocommerce_bacs_settings', array() );
        $transfer_instructions = wp_strip_all_tags( $settings['instructions'] ?? '' );

        foreach ( (array) get_option( 'woocommerce_bacs_accounts', array() ) as $account ) {
            $bank_accounts[] = array(
                'accountName'   => sanitize_text_field( $account['account_name'] ?? '' ),
                'bankName'      => sanitize_text_field( $account['bank_name'] ?? '' ),
                'accountNumber' => sanitize_text_field( $account['account_number'] ?? '' ),
                'iban'          => sanitize_text_field( $account['iban'] ?? '' ),
                'bic'           => sanitize_text_field( $account['bic'] ?? '' ),
                'sortCode'      => sanitize_text_field( $account['sort_code'] ?? '' ),
            );
        }
    }

    $created          = $order->get_date_created();
    $content_ids      = array();
    $quote_product_id = (int) get_option( 'nakama_quote_product_id' );
    foreach ( $order->get_items( 'line_item' ) as $item ) {
        if ( ! $item instanceof WC_Order_Item_Product || $quote_product_id === $item->get_product_id() ) {
            continue;
        }

        // El feed de Meta publica las variaciones usando su ID de WooCommerce;
        // para productos simples, el ID del producto coincide con el del feed.
        $product_id = $item->get_variation_id() ?: $item->get_product_id();
        if ( $product_id > 0 ) {
            $content_ids[] = (string) $product_id;
        }
    }

    $response = rest_ensure_response( array(
        'orderNumber'         => (string) $order->get_order_number(),
        'status'              => (string) $order->get_status(),
        'isPaid'              => (bool) $order->is_paid(),
        'total'               => (string) $order->get_total(),
        'currency'            => (string) $order->get_currency(),
        'contentIds'          => array_values( array_unique( $content_ids ) ),
        'metaPurchaseBrowserFallback' => function_exists( 'nakama_meta_purchase_can_fallback' ) && nakama_meta_purchase_can_fallback( $order ),
        'dateCreated'         => $created ? $created->date( 'c' ) : '',
        'paymentMethod'       => $payment_method,
        'paymentTitle'        => wp_strip_all_tags( $order->get_payment_method_title() ),
        'firstName'           => sanitize_text_field( $order->get_billing_first_name() ),
        'transferInstructions'=> $transfer_instructions,
        'bankAccounts'        => $bank_accounts,
    ) );
    $response->header( 'Cache-Control', 'no-store, max-age=0' );
    $response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    return $response;
}

/**
 * Alta de cliente de WooCommerce. Devuelve { success, username, email } o un
 * WP_Error con status 4xx/5xx. No requiere activar "Cualquiera puede
 * registrarse" en WP: wc_create_new_customer crea la cuenta de forma
 * programática con el rol 'customer'.
 */
function nakama_register_customer( WP_REST_Request $request ) {
    if ( ! function_exists( 'wc_create_new_customer' ) ) {
        return new WP_Error( 'no_wc', 'WooCommerce no está activo', array( 'status' => 500 ) );
    }

    $params   = $request->get_json_params();
    $email    = sanitize_email( $params['email'] ?? '' );
    $password = (string) ( $params['password'] ?? '' );
    $first    = sanitize_text_field( $params['firstName'] ?? '' );
    $last     = sanitize_text_field( $params['lastName'] ?? '' );
    $phone    = sanitize_text_field( $params['phone'] ?? '' );

    if ( ! is_email( $email ) ) {
        return new WP_Error( 'bad_email', 'Correo electrónico inválido', array( 'status' => 400 ) );
    }
    if ( email_exists( $email ) ) {
        // 409: el frontend lo traduce a "ya existe una cuenta con este correo".
        return new WP_Error( 'email_exists', 'Ya existe una cuenta con este correo', array( 'status' => 409 ) );
    }
    if ( strlen( $password ) < 6 ) {
        return new WP_Error( 'weak_password', 'La contraseña debe tener al menos 6 caracteres', array( 'status' => 400 ) );
    }

    // Username vacío => WooCommerce lo genera a partir del correo.
    $user_id = wc_create_new_customer( $email, '', $password, array(
        'first_name' => $first,
        'last_name'  => $last,
    ) );

    if ( is_wp_error( $user_id ) ) {
        return new WP_Error(
            'register_failed',
            $user_id->get_error_message(),
            array( 'status' => 400 )
        );
    }

    // Meta de facturación para que el prellenado del cotizador y Mi Cuenta
    // tengan datos desde el primer inicio de sesión.
    if ( $first ) { update_user_meta( $user_id, 'billing_first_name', $first ); }
    if ( $last )  { update_user_meta( $user_id, 'billing_last_name', $last ); }
    if ( $phone ) { update_user_meta( $user_id, 'billing_phone', $phone ); }
    update_user_meta( $user_id, 'billing_email', $email );

    $user = get_user_by( 'id', $user_id );

    $response = rest_ensure_response( array(
        'success'  => true,
        'username' => $user ? $user->user_login : '',
        'email'    => $email,
    ) );
    $response->header( 'Access-Control-Allow-Origin', '*' );
    $response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    $response->header( 'Cache-Control', 'no-store' );
    return $response;
}

/**
 * Ruta interna segura o cadena vacía.
 *
 * Los destinos del login social llegan por la URL, así que sin esto cualquiera
 * podría usar el sitio como trampolín hacia otro dominio (open redirect). Se
 * aceptan solo rutas relativas: '/algo', nunca '//host' ni 'https://…'.
 */
function nakama_safe_internal_path( $path ) {
    $path = is_string( $path ) ? $path : '';
    return preg_match( '#^/(?!/)[A-Za-z0-9\-_./?=&%]*$#', $path ) ? $path : '';
}

/**
 * Datos del proveedor social durante un alta cancelada.
 *
 * Nextend pregunta primero si puede registrar y solo después a dónde mandar al
 * usuario, en dos filtros distintos y sin pasar los datos al segundo. Este
 * estático los traslada de uno a otro; ambos corren en la misma petición.
 */
function nakama_social_signup_data( $set = null ) {
    static $data = array( 'email' => '', 'first_name' => '', 'last_name' => '' );
    if ( is_array( $set ) ) {
        $data = wp_parse_args( $set, $data );
    }
    return $data;
}

/**
 * Un correo sin cuenta no se registra solo: se manda a completar el registro.
 *
 * Nextend consulta este filtro únicamente cuando el correo del proveedor no
 * corresponde a ningún usuario (en un correo ya conocido vincula la cuenta y
 * ni pasa por aquí), así que llegar hasta este punto ya significa "cliente
 * nuevo". Devolver false cancela el alta automática y hace que Nextend pida el
 * destino con el filtro de abajo, donde armamos el formulario prellenado.
 *
 * Prioridad 99 para tener la última palabra sobre el propio filtro de Nextend.
 */
add_filter( 'nsl_is_register_allowed', 'nakama_social_block_auto_register', 99, 2 );
function nakama_social_block_auto_register( $allowed, $provider = null ) {
    $read = static function ( $key ) use ( $provider ) {
        if ( ! is_object( $provider ) || ! method_exists( $provider, 'getAuthUserData' ) ) {
            return '';
        }
        $value = $provider->getAuthUserData( $key );
        return is_string( $value ) ? $value : '';
    };

    // Facebook puede no entregar correo si el usuario no dio ese permiso; en
    // ese caso el formulario sale vacío y lo escribe a mano.
    nakama_social_signup_data( array(
        'email'      => sanitize_email( $read( 'email' ) ),
        'first_name' => sanitize_text_field( $read( 'first_name' ) ),
        'last_name'  => sanitize_text_field( $read( 'last_name' ) ),
    ) );

    return false;
}

// El aviso lo da Mi Cuenta con el diseño del sitio; sin esto Nextend encima
// mostraría el mensaje genérico de WordPress ("User registration is currently
// not allowed"), que aquí sería falso: el registro sí se puede, por formulario.
add_filter( 'nsl_disabled_register_error_message', '__return_false' );

/**
 * A dónde va el cliente nuevo tras cancelar el alta automática.
 *
 * Al formulario de registro de Mi Cuenta con lo que entregó el proveedor ya
 * puesto, para que solo tenga que elegir contraseña. Si venía de otra página
 * (el cotizador, por ejemplo) se conserva para devolverlo ahí al terminar.
 */
add_filter( 'nsl_disabled_register_redirect_url', 'nakama_social_signup_redirect' );
function nakama_social_signup_redirect( $url ) {
    $back = nakama_social_login_back_path();

    // La app móvil abre este flujo dentro de un navegador que solo sabe volver
    // por el esquema nakamaprod://; el formulario web la dejaría atrapada. Se
    // le responde con el error que ya sabe interpretar.
    if ( 0 === strpos( $back, '/app-auth/' ) ) {
        return home_url( '/app-auth/?social_error=1' );
    }

    $data = nakama_social_signup_data();
    $args = array( 'social_signup' => '1' );

    if ( '' !== $data['email'] )      { $args['email'] = $data['email']; }
    if ( '' !== $data['first_name'] ) { $args['first_name'] = $data['first_name']; }
    if ( '' !== $data['last_name'] )  { $args['last_name'] = $data['last_name']; }

    $return = nakama_social_signup_return_path( $back );
    if ( '' !== $return ) {
        $args['return'] = $return;
    }

    // add_query_arg codifica los valores; pasarlos en crudo evita doble escape.
    return add_query_arg( $args, home_url( '/mi-cuenta/' ) );
}

/**
 * El 'back' del bridge guardado por Nextend al iniciar el OAuth.
 *
 * En el callback del proveedor ya no hay parámetros nuestros en la URL, pero
 * Nextend conservó el 'redirect' con el que arrancó (Persistent::set en
 * provider.php) y de ahí se recupera nuestra ruta de retorno.
 */
function nakama_social_login_back_path() {
    if ( ! class_exists( '\NSL\Persistent\Persistent' ) ) {
        return '';
    }

    $redirect = \NSL\Persistent\Persistent::get( 'redirect' );
    if ( ! is_string( $redirect ) || '' === $redirect ) {
        return '';
    }

    $query = wp_parse_url( $redirect, PHP_URL_QUERY );
    if ( ! is_string( $query ) || '' === $query ) {
        return '';
    }

    $params = array();
    parse_str( $query, $params );

    return nakama_safe_internal_path( isset( $params['back'] ) ? (string) $params['back'] : '' );
}

/**
 * Página a la que volver después de registrarse, o cadena vacía.
 *
 * Cuando el intento salió de Mi Cuenta no hay nada que conservar: ahí es donde
 * va a caer. Y si esa vuelta ya traía su propio 'return' (el caso de quien
 * llegó desde el cotizador), se hereda ese en vez de anidar una ruta dentro de
 * otra.
 */
function nakama_social_signup_return_path( $back ) {
    if ( '' === $back ) {
        return '';
    }

    $path = (string) wp_parse_url( $back, PHP_URL_PATH );
    if ( '/mi-cuenta/' !== untrailingslashit( $path ) . '/' ) {
        return $back;
    }

    $query = wp_parse_url( $back, PHP_URL_QUERY );
    if ( ! is_string( $query ) || '' === $query ) {
        return '';
    }

    $params = array();
    parse_str( $query, $params );

    return nakama_safe_internal_path( isset( $params['return'] ) ? (string) $params['return'] : '' );
}

/**
 * Rol 'customer' para las altas de Nextend.
 *
 * Con el filtro de arriba el login social ya no registra a nadie, así que esto
 * solo entra si alguien vuelve a habilitar el alta automática desde los ajustes
 * del plugin. Se conserva porque Nextend registra con el rol por defecto de
 * WordPress ('subscriber'), y WooCommerce no trataría a ese usuario como
 * cliente. A un usuario existente vinculado por correo no se le toca el rol.
 */
add_action( 'nsl_register_new_user', 'nakama_social_new_user_role', 10, 2 );
function nakama_social_new_user_role( $user_id, $provider = null ) {
    $user = ( $user_id instanceof WP_User ) ? $user_id : get_user_by( 'id', (int) $user_id );
    if ( ! $user instanceof WP_User ) {
        return;
    }

    $user->set_role( 'customer' );

    // Mismo prellenado que el registro por formulario (arriba).
    if ( $user->first_name ) { update_user_meta( $user->ID, 'billing_first_name', $user->first_name ); }
    if ( $user->last_name )  { update_user_meta( $user->ID, 'billing_last_name', $user->last_name ); }
    if ( $user->user_email ) { update_user_meta( $user->ID, 'billing_email', $user->user_email ); }
}

/** Whether an order is an original quote request created by Nakama. */
function nakama_is_quote_request( $order ) {
    if ( ! $order instanceof WC_Abstract_Order ) {
        return false;
    }

    // A derived/converted order is never an original request, even if bad
    // external code accidentally copied the dedicated marker.
    if (
        '' !== (string) $order->get_meta( '_nakama_quote_source_order' )
        || '' !== (string) $order->get_meta( '_nakama_quote_folio_ref' )
    ) {
        return false;
    }

    if ( 'yes' === (string) $order->get_meta( '_nakama_quote_request' ) ) {
        return true;
    }

    // Strict compatibility for requests created before the dedicated marker.
    // Folio alone is insufficient because it is copied to derived orders.
    $folio = (string) $order->get_meta( '_nakama_quote_folio' );
    if (
        ! preg_match( '/^NK-\d{1,10}$/', $folio )
    ) {
        return false;
    }

    $fees = $order->get_items( 'fee' );
    if ( 1 !== count( $fees ) ) {
        return false;
    }

    $fee = reset( $fees );
    return is_object( $fee )
        && method_exists( $fee, 'get_name' )
        && 1 === preg_match( '/^Cotización ' . preg_quote( $folio, '/' ) . '(?: — .+)?$/u', (string) $fee->get_name() );
}

/**
 * Return the server-side payment decision for an original quote request.
 *
 * @return array{eligible:bool,code:string}
 */
function nakama_quote_payment_eligibility( $order ) {
    if ( ! $order instanceof WC_Abstract_Order ) {
        return array( 'eligible' => false, 'code' => 'invalid_order' );
    }

    if ( ! nakama_is_quote_request( $order ) ) {
        return array( 'eligible' => false, 'code' => 'not_quote' );
    }

    $status = $order->get_status();
    $is_standard_payable = in_array( $status, array( 'pending', 'failed' ), true )
        && $order->needs_payment();
    // Las solicitudes nacen "En espera" mientras el taller les asigna
    // precio. WooCommerce no considera ese estado needs_payment(), aunque una
    // cotización original ya valorizada y sin método de pago todavía debe
    // poder entrar al checkout normal.
    $is_priced_on_hold_quote = 'on-hold' === $status
        && ! $order->is_paid()
        && '' === trim( (string) $order->get_payment_method() );

    if ( ! $is_standard_payable && ! $is_priced_on_hold_quote ) {
        return array( 'eligible' => false, 'code' => 'not_payable_status' );
    }

    $raw_total = $order->get_total();
    $total     = is_numeric( $raw_total ) ? (float) $raw_total : NAN;
    if ( ! is_finite( $total ) || $total <= 0 ) {
        return array( 'eligible' => false, 'code' => 'invalid_price' );
    }

    $currency = strtoupper( trim( (string) $order->get_currency() ) );
    if ( ! in_array( $currency, array( 'MXN', 'USD' ), true ) ) {
        return array( 'eligible' => false, 'code' => 'unsupported_currency' );
    }

    return array( 'eligible' => true, 'code' => 'eligible' );
}

function nakama_graphql_resolve_order( $source ) {
    $order = $source instanceof WC_Abstract_Order ? $source : false;
    if ( ! $order ) {
        $order_id = 0;
        if ( is_object( $source ) && method_exists( $source, 'get_id' ) ) {
            $order_id = (int) $source->get_id();
        } elseif ( is_object( $source ) && isset( $source->databaseId ) ) {
            $order_id = (int) $source->databaseId;
        } elseif ( is_object( $source ) && isset( $source->ID ) ) {
            $order_id = (int) $source->ID;
        } elseif ( is_array( $source ) && isset( $source['databaseId'] ) ) {
            $order_id = (int) $source['databaseId'];
        }
        $order = $order_id ? wc_get_order( $order_id ) : false;
    }

    return $order;
}

/** Resolve quote-payment eligibility without exposing provenance metadata. */
function nakama_graphql_order_quote_payment_eligible( $source ) {
    $eligibility = nakama_quote_payment_eligibility( nakama_graphql_resolve_order( $source ) );
    return true === $eligibility['eligible'];
}

/** Return the existing WooCommerce payment URL for the owner of a converted quote. */
function nakama_graphql_order_quote_checkout_payment_url( $source ) {
    $order = nakama_graphql_resolve_order( $source );
    if ( ! nakama_can_resume_quote_checkout_order( $order, get_current_user_id() ) ) {
        return null;
    }

    foreach ( $order->get_items( 'line_item' ) as $item ) {
        if ( (int) $item->get_meta( '_nakama_quote_source_order' ) > 0 ) {
            return $order->get_checkout_payment_url();
        }
    }

    return null;
}

add_action( 'graphql_register_types', function () {
    if ( ! function_exists( 'register_graphql_field' ) ) {
        return;
    }

    register_graphql_field( 'Order', 'nakamaQuotePaymentEligible', array(
        'type'        => array( 'non_null' => 'Boolean' ),
        'description' => 'Whether this original Nakama quote request can enter the custom payment checkout.',
        'resolve'     => 'nakama_graphql_order_quote_payment_eligible',
    ) );
    register_graphql_field( 'Order', 'nakamaQuoteCheckoutPaymentUrl', array(
        'type'        => 'String',
        'description' => 'Payment URL for an existing unpaid checkout order containing a converted quote.',
        'resolve'     => 'nakama_graphql_order_quote_checkout_payment_url',
    ) );
} );

function nakama_create_quote_order( WP_REST_Request $request ) {
    if ( ! function_exists( 'wc_create_order' ) ) {
        return new WP_Error( 'no_wc', 'WooCommerce no está activo', array( 'status' => 500 ) );
    }

    $params = $request->get_json_params();
    $folio  = sanitize_text_field( $params['folio'] ?? '' );
    $name   = sanitize_text_field( $params['name'] ?? '' );
    $email  = sanitize_email( $params['email'] ?? '' );
    $phone  = sanitize_text_field( $params['phone'] ?? '' );
    $summary = sanitize_textarea_field( $params['summary'] ?? '' );
    $details = sanitize_textarea_field( $params['details'] ?? '' );

    // El folio debe tener el formato NK-<numero> y haber sido emitido por
    // /next-folio (no mayor que el contador actual) — frena órdenes basura.
    if ( ! preg_match( '/^NK-(\d{1,10})$/', $folio, $m ) ) {
        return new WP_Error( 'bad_folio', 'Folio inválido', array( 'status' => 400 ) );
    }
    $counter = (int) get_option( 'nakama_quote_folio_counter', 0 );
    $is_issued_folio = ( (int) $m[1] ) <= $counter;

    if ( empty( $name ) ) {
        return new WP_Error( 'bad_name', 'Falta el nombre del cliente', array( 'status' => 400 ) );
    }

    // Idempotente por folio: si ya existe un pedido con este folio, devolverlo
    // (evita duplicados si el cliente reintenta el envío). meta_query es el
    // formato que soporta el almacenamiento HPOS de WooCommerce; en el
    // almacenamiento clásico el chequeo es best-effort.
    $existing = wc_get_orders( array(
        'limit'      => 1,
        'meta_query' => array(
            array(
                'key'   => '_nakama_quote_folio',
                'value' => $folio,
            ),
        ),
    ) );
    if ( ! empty( $existing ) ) {
        $order = $existing[0];
        return rest_ensure_response( array(
            'success' => true,
            'orderId' => $order->get_id(),
            'folio'   => $folio,
            'duplicated' => true,
        ) );
    }

    $user_id = get_current_user_id(); // 0 si es invitado; JWT lo autentica si viene.

    // Sin sesión pero con email de un cliente registrado: asociar el pedido a
    // esa cuenta para que la cotización aparezca en su Mi Cuenta (los pedidos
    // de invitado no son visibles ahí aunque el email coincida).
    if ( ! $user_id && $email ) {
        $user = get_user_by( 'email', $email );
        if ( $user ) {
            $user_id = (int) $user->ID;
        }
    }

    $order = wc_create_order( array( 'customer_id' => $user_id ) );
    if ( is_wp_error( $order ) ) {
        return new WP_Error( 'order_failed', 'No se pudo crear el pedido', array( 'status' => 500 ) );
    }

    // Concepto de la cotización con precio 0: el taller lo edita después
    // para asignar el precio real.
    $fee = new WC_Order_Item_Fee();
    $fee->set_name( 'Cotización ' . $folio . ( $summary ? ' — ' . $summary : '' ) );
    $fee->set_amount( 0 );
    $fee->set_total( 0 );
    $order->add_item( $fee );

    // Datos del cliente.
    $name_parts = explode( ' ', $name, 2 );
    $order->set_billing_first_name( $name_parts[0] );
    if ( ! empty( $name_parts[1] ) ) {
        $order->set_billing_last_name( $name_parts[1] );
    }
    if ( $email ) {
        $order->set_billing_email( $email );
    }
    if ( $phone ) {
        $order->set_billing_phone( $phone );
    }

    // Moneda base SIEMPRE: el precio que asigna el taller es en MXN; la
    // conversión a USD (si aplica) ocurre al pagar por el checkout normal.
    $order->set_currency( get_option( 'woocommerce_currency', 'MXN' ) );

    $order->update_meta_data( '_nakama_quote_folio', $folio );
    $order->update_meta_data( '_nakama_quote_request', 'yes' );
    $models = array();
    if ( isset( $params['garment_models'] ) && is_array( $params['garment_models'] ) ) {
        foreach ( array_slice( $params['garment_models'], 0, 50 ) as $model ) {
            if ( is_string( $model ) && strlen( $model ) <= 100 ) {
                $model = sanitize_text_field( $model );
                if ( '' !== $model ) {
                    $models[] = $model;
                }
            }
        }
        $order->update_meta_data( '_nakama_quote_garment_models', array_values( array_unique( $models ) ) );
    }
    if ( ! $is_issued_folio ) {
        // Folio generado con el fallback aleatorio del frontend: se acepta
        // pero se marca para revisión.
        $order->update_meta_data( '_nakama_quote_folio_unverified', 'yes' );
    }

    $note = "Solicitud de cotización {$folio} generada desde el cotizador web.";
    if ( $summary ) {
        $note .= "\nProducto: {$summary}";
    }
    if ( $details ) {
        $note .= "\nDetalles: {$details}";
    }
    $note .= "\nCliente: {$name}" . ( $phone ? " | Tel: {$phone}" : '' ) . ( $email ? " | Email: {$email}" : '' );
    $note .= "\n\nPara cobrar: asigna el precio en el concepto, recalcula totales y cambia el estado a 'Pendiente de pago'. El cliente podrá pagar desde Mi Cuenta.";
    $order->add_order_note( $note );

    $order->calculate_totals();
    // 'on-hold' = En espera: visible para el cliente en Mi Cuenta, sin permitir
    // pago hasta que el taller asigne precio y lo pase a 'pending'.
    $order->set_status( 'on-hold', 'Cotización en revisión: pendiente de asignar precio.' );
    $order->save();
    do_action( 'nakama_quote_request_submitted', $order, $folio );

    $response = rest_ensure_response( array(
        'success' => true,
        'orderId' => $order->get_id(),
        'folio'   => $folio,
    ) );
    $response->header( 'Access-Control-Allow-Origin', '*' );
    $response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    return $response;
}

/**
 * POST /nakama/v1/quote-pdf — guarda el PDF de la cotización (generado en el
 * navegador) en el servidor y lo vincula al pedido de cotización por su folio.
 * Multipart: campo `folio` (NK-xxxx) + archivo `file` (PDF).
 *
 * Endpoint público (como /quote-order, mismo instante del flujo). Se acota el
 * abuso con: folio válido + pedido existente, estado on-hold, escritura única
 * (no reemplaza un PDF ya guardado), ventana < 1 h desde la creación, tamaño
 * máximo, verificación de PDF real y nombre de archivo controlado por servidor.
 */
function nakama_quote_pdf_upload( WP_REST_Request $request ) {
    $folio = trim( (string) $request->get_param( 'folio' ) );
    if ( ! preg_match( '/^NK-\d{1,10}$/', $folio ) ) {
        return new WP_Error( 'bad_folio', 'Folio inválido.', array( 'status' => 400 ) );
    }

    // Localizar el pedido de cotización por su folio (mismo patrón idempotente).
    $orders = wc_get_orders( array(
        'limit'      => 1,
        'meta_query' => array(
            array(
                'key'   => '_nakama_quote_folio',
                'value' => $folio,
            ),
        ),
    ) );
    if ( empty( $orders ) ) {
        return new WP_Error( 'not_found', 'No existe una cotización con ese folio.', array( 'status' => 404 ) );
    }
    $order = $orders[0];

    // Anti-abuso: solo cotizaciones recién creadas, en espera y sin PDF previo.
    if ( 'on-hold' !== $order->get_status() ) {
        return new WP_Error( 'bad_status', 'La cotización ya no admite adjuntar el PDF.', array( 'status' => 409 ) );
    }
    if ( '' !== (string) $order->get_meta( '_nakama_quote_pdf_url' ) ) {
        return new WP_Error( 'already_uploaded', 'La cotización ya tiene un PDF adjunto.', array( 'status' => 409 ) );
    }
    $created = $order->get_date_created();
    if ( $created && ( time() - $created->getTimestamp() ) > HOUR_IN_SECONDS ) {
        return new WP_Error( 'too_late', 'La ventana para adjuntar el PDF ha expirado.', array( 'status' => 410 ) );
    }

    // Archivo.
    $files = $request->get_file_params();
    if ( empty( $files['file'] ) || ! isset( $files['file']['tmp_name'] ) ) {
        return new WP_Error( 'no_file', 'No se recibió ningún archivo.', array( 'status' => 400 ) );
    }
    $file = $files['file'];

    if ( (int) $file['size'] > 10 * MB_IN_BYTES ) {
        return new WP_Error( 'too_big', 'El PDF supera el tamaño máximo (10 MB).', array( 'status' => 413 ) );
    }

    // Verificar que sea un PDF real: extensión/tipo + magic bytes + finfo.
    $check = wp_check_filetype( $file['name'] );
    $is_pdf = ( 'pdf' === strtolower( (string) $check['ext'] ) && 'application/pdf' === $check['type'] );
    if ( $is_pdf ) {
        $fh = fopen( $file['tmp_name'], 'rb' );
        $magic = $fh ? fread( $fh, 5 ) : '';
        if ( $fh ) {
            fclose( $fh );
        }
        if ( '%PDF-' !== $magic ) {
            $is_pdf = false;
        }
    }
    if ( $is_pdf && function_exists( 'finfo_open' ) ) {
        $finfo = finfo_open( FILEINFO_MIME_TYPE );
        if ( $finfo ) {
            $mime = finfo_file( $finfo, $file['tmp_name'] );
            finfo_close( $finfo );
            if ( 'application/pdf' !== $mime ) {
                $is_pdf = false;
            }
        }
    }
    if ( ! $is_pdf ) {
        return new WP_Error( 'not_pdf', 'El archivo debe ser un PDF.', array( 'status' => 400 ) );
    }

    // Nombre controlado por el servidor (neutraliza el filename del cliente).
    $file['name'] = 'cotizacion-' . strtolower( $folio ) . '.pdf';

    require_once ABSPATH . 'wp-admin/includes/file.php';
    $overrides = array( 'test_form' => false, 'mimes' => array( 'pdf' => 'application/pdf' ) );
    $uploaded  = wp_handle_upload( $file, $overrides );
    if ( isset( $uploaded['error'] ) ) {
        return new WP_Error( 'upload_error', $uploaded['error'], array( 'status' => 500 ) );
    }

    $order->update_meta_data( '_nakama_quote_pdf_url', esc_url_raw( $uploaded['url'] ) );
    $order->save();
    $order->add_order_note( 'PDF de cotización adjuntado automáticamente desde el cotizador web.' );

    $response = rest_ensure_response( array(
        'success' => true,
        'pdf_url' => $uploaded['url'],
    ) );
    $response->header( 'Access-Control-Allow-Origin', '*' );
    $response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    return $response;
}

// El folio de cotización reemplaza al número de pedido interno (NK-1001 en
// lugar de #4382) en Mi Cuenta, el admin y los correos de WooCommerce.
// Guardas defensivas: algunos plugins aplican estos filtros con menos
// argumentos o con un objeto inesperado y sin ellas se produce un fatal
// (p. ej. al cambiar el estado del pedido en el admin).
add_filter( 'woocommerce_order_number', function ( $number, $order = null ) {
    if ( ! $order instanceof WC_Abstract_Order ) {
        return $number;
    }
    $folio = $order->get_meta( '_nakama_quote_folio' );
    return $folio ? $folio : $number;
}, 10, 2 );

// Mostrar SIEMPRE el código de moneda junto al total del pedido (admin,
// Mi Cuenta y correos): MXN y USD comparten el símbolo "$" y no se
// distinguía con qué moneda se pagó.
add_filter( 'woocommerce_get_formatted_order_total', function ( $formatted, $order = null ) {
    if ( ! $order instanceof WC_Abstract_Order || ! is_string( $formatted ) ) {
        return $formatted;
    }
    $currency = $order->get_currency();
    if ( $currency && false === strpos( $formatted, $currency ) ) {
        $formatted .= ' ' . $currency;
    }
    return $formatted;
}, 10, 2 );

// Compatibilidad con el almacenamiento de pedidos HPOS de WooCommerce.
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

// ------------------------------------------------------------------
// Enlace "Pagar" en los CORREOS -> /mi-cuenta/
// El correo de cotización (factura al asignar precio) traía el enlace
// directo a order-pay, que no pide dirección de envío ni paqueterías.
// En Mi Cuenta el cliente paga por el flujo correcto (pay-quote via
// checkout normal). Solo aplica DENTRO de los correos: la flag se
// enciende en el header del email y se apaga en el footer, así los
// botones de pago del sitio (order-pay web) no cambian.
// ------------------------------------------------------------------
$GLOBALS['nakama_in_email'] = false;
add_action( 'woocommerce_email_header', function () {
    $GLOBALS['nakama_in_email'] = true;
}, 1 );
add_action( 'woocommerce_email_footer', function () {
    $GLOBALS['nakama_in_email'] = false;
}, 999 );
function nakama_quote_email_payment_url( $url, $order = null ) {
    $eligibility = nakama_quote_payment_eligibility( $order );
    if ( ! empty( $GLOBALS['nakama_in_email'] ) && $eligibility['eligible'] ) {
        return home_url( '/mi-cuenta/' );
    }
    return $url;
}
add_filter( 'woocommerce_get_checkout_payment_url', 'nakama_quote_email_payment_url', 10, 2 );

function nakama_sso_set_cookie() {
    $user_id = get_current_user_id();
    if ( ! $user_id ) {
        return new WP_Error( 'no_user', 'Sesión no válida', array( 'status' => 401 ) );
    }

    // Sembrar la sesión de WordPress del MISMO usuario del token.
    wp_set_current_user( $user_id );
    wp_set_auth_cookie( $user_id, true, is_ssl() );

    $response = rest_ensure_response( array(
        'success' => true,
        'adminUrl' => admin_url(),
    ) );
    // Nada de caché: la respuesta siembra cookies de sesión.
    $response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    $response->header( 'Cache-Control', 'no-store' );
    return $response;
}

/**
 * Tipo de cambio MXN->USD con el margen del snippet "ImperioDev Currency
 * Global V15.7". Además del transient corto, conserva el último valor válido
 * para poder operar cuando el proveedor externo tenga una caída temporal.
 */
function nakama_get_usd_rate_details() {
    $base = get_option( 'woocommerce_currency', 'MXN' );

    // Mismo transient que el snippet v15.7 (compatibilidad con v15.6 por si acaso).
    $usd_rate = get_transient( 'id_rate_v15_7_USD' );
    if ( false === $usd_rate ) {
        $usd_rate = get_transient( 'id_rate_v15_6_USD' );
    }
    if ( is_numeric( $usd_rate ) && (float) $usd_rate > 0 ) {
        return array(
            'rate'       => (float) $usd_rate,
            'source'     => 'transient',
            'updated_at' => time(),
        );
    }

    // Si el caché expiró, calcular EXACTAMENTE como el snippet para que
    // checkout y app nunca diverjan.
    if ( false === $usd_rate ) {
        $api_key = defined( 'NAKAMA_EXCHANGE_RATE_API_KEY' ) ? trim( (string) NAKAMA_EXCHANGE_RATE_API_KEY ) : '';
        $base_code = rawurlencode( $base );
        $rate_url = '' === $api_key
            ? "https://open.er-api.com/v6/latest/{$base_code}"
            : "https://v6.exchangerate-api.com/v6/" . rawurlencode( $api_key ) . "/pair/{$base_code}/USD";
        $response_api = wp_remote_get( $rate_url, array( 'timeout' => 10 ) );
        if ( ! is_wp_error( $response_api ) ) {
            $data = json_decode( wp_remote_retrieve_body( $response_api ), true );
            $rate = (float) ( $data['conversion_rate'] ?? $data['rates']['USD'] ?? 0 );
            if ( 'MXN' === $base && $rate > 0 ) {
                $pesos_por_dolar = max( 1.0, ( 1 / $rate ) - 2 );
                $rate            = 1 / $pesos_por_dolar;
            }
            if ( $rate > 0 ) {
                set_transient( 'id_rate_v15_7_USD', $rate, 6 * HOUR_IN_SECONDS );
                $updated_at = time();
                update_option( 'nakama_last_valid_usd_rate_v1', array(
                    'rate'       => $rate,
                    'updated_at' => $updated_at,
                ), false );
                return array(
                    'rate'       => $rate,
                    'source'     => 'live',
                    'updated_at' => $updated_at,
                );
            }
        }
    }

    $last_valid = get_option( 'nakama_last_valid_usd_rate_v1', array() );
    if (
        is_array( $last_valid )
        && isset( $last_valid['rate'] )
        && is_numeric( $last_valid['rate'] )
        && (float) $last_valid['rate'] > 0
    ) {
        return array(
            'rate'       => (float) $last_valid['rate'],
            'source'     => 'stale',
            'updated_at' => isset( $last_valid['updated_at'] ) ? (int) $last_valid['updated_at'] : 0,
        );
    }

    return false;
}

/** Actualiza solamente los datos editables del usuario autenticado. */
function nakama_update_account_profile( WP_REST_Request $request ) {
    $user_id = get_current_user_id();
    if ( ! $user_id ) {
        return new WP_Error( 'nakama_account_unauthorized', 'Tu sesión ya no es válida.', array( 'status' => 401 ) );
    }
    if ( ! class_exists( 'WC_Customer' ) ) {
        return new WP_Error( 'nakama_account_unavailable', 'La cuenta no está disponible temporalmente.', array( 'status' => 503 ) );
    }

    $params = $request->get_json_params();
    $params = is_array( $params ) ? $params : array();
    $user_update = array( 'ID' => $user_id );
    $has_change = false;

    if ( array_key_exists( 'firstName', $params ) ) {
        $first_name = sanitize_text_field( wp_unslash( (string) $params['firstName'] ) );
        if ( '' === $first_name ) {
            return new WP_Error( 'nakama_account_first_name', 'El nombre es obligatorio.', array( 'status' => 400 ) );
        }
        $user_update['first_name'] = $first_name;
        $has_change = true;
    }
    if ( array_key_exists( 'lastName', $params ) ) {
        $user_update['last_name'] = sanitize_text_field( wp_unslash( (string) $params['lastName'] ) );
        $has_change = true;
    }

    $billing_phone = null;
    if ( array_key_exists( 'billingPhone', $params ) ) {
        $billing_phone = sanitize_text_field( wp_unslash( (string) $params['billingPhone'] ) );
        $has_change = true;
    }

    $shipping = null;
    if ( array_key_exists( 'shipping', $params ) ) {
        if ( ! is_array( $params['shipping'] ) ) {
            return new WP_Error( 'nakama_account_shipping', 'La dirección no es válida.', array( 'status' => 400 ) );
        }
        $shipping = array();
        foreach ( array( 'address1', 'address2', 'city', 'state', 'postcode', 'country' ) as $key ) {
            $shipping[ $key ] = sanitize_text_field( wp_unslash( (string) ( $params['shipping'][ $key ] ?? '' ) ) );
        }
        foreach ( array( 'address1', 'city', 'state', 'postcode', 'country' ) as $required ) {
            if ( '' === $shipping[ $required ] ) {
                return new WP_Error( 'nakama_account_shipping_required', 'Completa todos los datos obligatorios de la dirección.', array( 'status' => 400 ) );
            }
        }
        $shipping['country'] = strtoupper( $shipping['country'] );
        if ( 2 !== strlen( $shipping['country'] ) ) {
            return new WP_Error( 'nakama_account_country', 'Usa el código de país de dos letras.', array( 'status' => 400 ) );
        }
        $has_change = true;
    }

    if ( ! $has_change ) {
        return new WP_Error( 'nakama_account_empty', 'No se recibieron cambios para guardar.', array( 'status' => 400 ) );
    }

    if ( count( $user_update ) > 1 ) {
        $updated = wp_update_user( $user_update );
        if ( is_wp_error( $updated ) ) {
            return new WP_Error( 'nakama_account_user_update', 'No se pudieron guardar los datos personales.', array( 'status' => 400 ) );
        }
    }

    try {
        $customer = new WC_Customer( $user_id );
        if ( null !== $billing_phone ) {
            $customer->set_billing_phone( $billing_phone );
        }
        if ( is_array( $shipping ) ) {
            $customer->set_shipping_address_1( $shipping['address1'] );
            $customer->set_shipping_address_2( $shipping['address2'] );
            $customer->set_shipping_city( $shipping['city'] );
            $customer->set_shipping_state( $shipping['state'] );
            $customer->set_shipping_postcode( $shipping['postcode'] );
            $customer->set_shipping_country( $shipping['country'] );
        }
        $customer->save();
    } catch ( Throwable $error ) {
        return new WP_Error( 'nakama_account_customer_update', 'No se pudieron guardar los datos de la cuenta.', array( 'status' => 500 ) );
    }

    $user = get_userdata( $user_id );
    $fresh_customer = new WC_Customer( $user_id );
    $response = rest_ensure_response( array(
        'success' => true,
        'profile' => array(
            'firstName'    => (string) $user->first_name,
            'lastName'     => (string) $user->last_name,
            'billingPhone' => (string) $fresh_customer->get_billing_phone(),
            'shipping'     => array(
                'address1' => (string) $fresh_customer->get_shipping_address_1(),
                'address2' => (string) $fresh_customer->get_shipping_address_2(),
                'city'     => (string) $fresh_customer->get_shipping_city(),
                'state'    => (string) $fresh_customer->get_shipping_state(),
                'postcode' => (string) $fresh_customer->get_shipping_postcode(),
                'country'  => (string) $fresh_customer->get_shipping_country(),
            ),
        ),
    ) );
    $response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    $response->header( 'Cache-Control', 'no-store' );
    return $response;
}

/** Elimina la sesión nativa de WordPress de este navegador. */
function nakama_logout_session() {
    wp_clear_auth_cookie();
    wp_set_current_user( 0 );
    $response = rest_ensure_response( array( 'success' => true ) );
    $response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    $response->header( 'Cache-Control', 'no-store' );
    return $response;
}

// Una cookie antigua puede fallar el nonce antes de llegar al endpoint que la
// borra. Solo para /logout permitimos continuar: la operación no concede acceso.
add_filter( 'rest_authentication_errors', function ( $result ) {
    if ( is_wp_error( $result ) && method_exists( $result, 'get_error_code' ) &&
        'rest_cookie_invalid_nonce' === $result->get_error_code() &&
        isset( $_SERVER['REQUEST_URI'] ) && false !== strpos( $_SERVER['REQUEST_URI'], '/nakama/v1/logout' ) ) {
        return null;
    }
    return $result;
}, 100 );

function nakama_get_usd_rate() {
    $details = nakama_get_usd_rate_details();
    return false === $details ? false : (float) $details['rate'];
}

function nakama_currency_info() {
    $base         = get_option( 'woocommerce_currency', 'MXN' );
    $rate_details = nakama_get_usd_rate_details();

    $response = rest_ensure_response( array(
        'baseCurrency' => $base,
        'usdRate'      => ( false === $rate_details ) ? null : (float) $rate_details['rate'],
        'rateSource'   => ( false === $rate_details ) ? 'unavailable' : $rate_details['source'],
        'rateUpdatedAt'=> ( false === $rate_details ) ? null : (int) $rate_details['updated_at'],
    ) );
    $response->header( 'Access-Control-Allow-Origin', '*' );
    $response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    $response->header( 'Cache-Control', 'no-cache, must-revalidate, max-age=0' );
    return $response;
}

add_action( 'wp_footer', function () {
    if ( function_exists( 'is_checkout' ) && is_checkout() ) {
        echo '<p style="text-align:center;font-size:0.8em;"><a href="https://www.exchangerate-api.com">Rates By Exchange Rate API</a></p>';
    }
} );

function nakama_check_coupon_logic( WP_REST_Request $request ) {
    $code = strtoupper( preg_replace( '/\s+/', '', sanitize_text_field( $request->get_param( 'code' ) ) ) );
    
    if ( empty( $code ) ) {
        return new WP_Error( 'no_code', 'Código vacío', array( 'status' => 400 ) );
    }

    $nakama_result = apply_filters(
        'nakama_resolve_manual_discount_code',
        array(
            'handled' => false,
            'valid'   => false,
        ),
        $code
    );
    if ( ! is_array( $nakama_result ) ) {
        $nakama_result = array();
    }

    if ( ! empty( $nakama_result['handled'] ) ) {
        if ( empty( $nakama_result['valid'] ) ) {
            return nakama_promotional_code_response( array(
                'valid'   => false,
                'message' => isset( $nakama_result['message'] )
                    ? sanitize_text_field( $nakama_result['message'] )
                    : 'El código no está disponible.',
            ) );
        }

        $native_collision = new WC_Coupon( $code );
        if ( $native_collision->get_id() ) {
            return nakama_promotional_code_response( array(
                'valid'   => false,
                'message' => 'Este código es ambiguo. Contacta a soporte para confirmar la promoción.',
            ) );
        }

        return nakama_promotional_code_response( array(
            'valid'           => true,
            'kind'            => 'nakama_manual',
            'code'            => isset( $nakama_result['code'] )
                ? sanitize_text_field( $nakama_result['code'] )
                : $code,
            'selection_key'   => isset( $nakama_result['selection_key'] )
                ? sanitize_text_field( $nakama_result['selection_key'] )
                : '',
            'allow_modifiers' => ! empty( $nakama_result['allow_modifiers'] ),
            'message'         => isset( $nakama_result['message'] )
                ? sanitize_text_field( $nakama_result['message'] )
                : 'Código reconocido. Podrás comparar las promociones disponibles en el checkout.',
        ) );
    }

    $coupon = new WC_Coupon( $code );
    
    if ( ! $coupon->get_id() ) {
        return nakama_promotional_code_response( array( 'valid' => false, 'message' => 'Cupón no existe' ) );
    }

    if ( ! $coupon->is_valid() ) {
        // Obtenemos por qué no es válido, sin embargo $coupon->is_valid() a veces requiere un cart real.
        // Haremos una validación base.
        $usage_count = $coupon->get_usage_count();
        $usage_limit = $coupon->get_usage_limit();
        if ( $usage_limit > 0 && $usage_count >= $usage_limit ) {
            return nakama_promotional_code_response( array( 'valid' => false, 'message' => 'Límite de uso alcanzado' ) );
        }
    }

    $discount_type = $coupon->get_discount_type();
    $amount = $coupon->get_amount();

    return nakama_promotional_code_response( array(
        'valid' => true,
        'kind' => 'native_coupon',
        'code' => $code,
        'type' => $discount_type,
        'amount' => (float)$amount,
        'free_shipping' => $coupon->get_free_shipping(),
        'minimum_amount' => $coupon->get_minimum_amount()
    ) );
}

function nakama_promotional_code_response( $data ) {
    $response_obj = rest_ensure_response( $data );
    $response_obj->header( 'Access-Control-Allow-Origin', '*' );
    $response_obj->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
    $response_obj->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
    return $response_obj;
}

/**
 * Resolve the single promotion slot after the headless cart has been rebuilt.
 * Nakama and affiliate ownership stay behind neutral filter contracts.
 *
 * @param array $query Raw bridge query parameters.
 * @param bool  $debug Whether bridge debug output is enabled.
 * @return array{type:string,success:bool,message:string}
 */
function nakama_checkout_bridge_apply_promotion( $query, $debug = false ) {
    $nakama_code = isset( $query['nakama_code'] )
        ? sanitize_text_field( wp_unslash( $query['nakama_code'] ) )
        : '';
    if ( '' !== $nakama_code ) {
        if ( WC()->cart && method_exists( WC()->cart, 'remove_coupons' ) ) {
            WC()->cart->remove_coupons();
        }

        $result = apply_filters(
            'nakama_checkout_bridge_nakama_result',
            array(
                'handled' => false,
                'success' => false,
                'message' => 'El código Nakama ya no está disponible.',
            ),
            $nakama_code
        );
        if ( ! is_array( $result ) ) {
            $result = array();
        }

        $success = ! empty( $result['handled'] ) && ! empty( $result['success'] );
        $message = isset( $result['message'] )
            ? sanitize_text_field( $result['message'] )
            : 'El código Nakama ya no está disponible.';
        if ( ! $success ) {
            wc_add_notice( $message, 'error' );
        }
        if ( $debug ) {
            echo 'Aplicando código Nakama: ' . ( $success ? 'OK' : 'FAIL' ) . '<br>';
        }

        return array(
            'type'    => 'nakama',
            'success' => $success,
            'message' => $message,
        );
    }

    $affiliate_code = isset( $query['affiliate_code'] )
        ? sanitize_text_field( wp_unslash( $query['affiliate_code'] ) )
        : '';
    $affiliate_source = isset( $query['affiliate_source'] )
        && 'referral' === sanitize_text_field( wp_unslash( $query['affiliate_source'] ) )
        ? 'referral'
        : 'manual';

    if ( '' !== $affiliate_code ) {
        if ( WC()->cart && method_exists( WC()->cart, 'remove_coupons' ) ) {
            WC()->cart->remove_coupons();
        }

        $result = apply_filters(
            'nakama_checkout_bridge_affiliate_result',
            array(
                'handled' => false,
                'success' => false,
                'message' => 'El código de afiliado ya no está disponible.',
            ),
            $affiliate_code,
            $affiliate_source
        );
        if ( ! is_array( $result ) ) {
            $result = array();
        }

        $success = ! empty( $result['handled'] ) && ! empty( $result['success'] );
        $message = isset( $result['message'] )
            ? sanitize_text_field( $result['message'] )
            : 'El código de afiliado ya no está disponible.';
        if ( ! $success ) {
            wc_add_notice( $message, 'error' );
        }
        if ( $debug ) {
            echo 'Aplicando código de afiliado: ' . ( $success ? 'OK' : 'FAIL' ) . '<br>';
        }

        return array(
            'type'    => 'affiliate',
            'success' => $success,
            'message' => $message,
        );
    }

    $coupon_code = isset( $query['coupon'] )
        ? sanitize_text_field( wp_unslash( $query['coupon'] ) )
        : '';
    if ( '' !== $coupon_code ) {
        $applied = WC()->cart->apply_coupon( $coupon_code );
        if ( $debug ) {
            echo 'Aplicando cupón ' . esc_html( $coupon_code ) . ': ' . ( $applied ? 'OK' : 'FAIL' ) . '<br>';
        }
        return array(
            'type'    => 'coupon',
            'success' => (bool) $applied,
            'message' => '',
        );
    }

    if ( WC()->cart && method_exists( WC()->cart, 'remove_coupons' ) ) {
        WC()->cart->remove_coupons();
    }
    do_action( 'nakama_checkout_bridge_clear_promotion' );
    return array( 'type' => 'none', 'success' => true, 'message' => '' );
}

/**
 * BRIDGE: Pasarela de Carrito Headless -> WooCommerce
 * URL: https://nakamabordados.com/?nk_bridge=1&items=ID:QTY,ID:QTY...
 */
add_action( 'template_redirect', 'nakama_cart_bridge_handler' );
function nakama_cart_bridge_handler() {
    if ( ! isset( $_GET['nk_bridge'] ) ) {
        return;
    }

    // Social login: tras el OAuth de Nextend el usuario ya viene autenticado
    // por cookie; este bridge solo emite el JWT del frontend. No necesita
    // WooCommerce ni carrito, así que se atiende antes de esos guards.
    if ( 'social-login' === $_GET['nk_bridge'] ) {
        nakama_social_login_bridge();
        return;
    }

    $debug = isset( $_GET['nk_debug'] );

    if ( ! function_exists( 'WC' ) ) {
        if ( $debug ) echo "Error: WooCommerce no está activo.<br>";
        return;
    }

    // 0. Moneda elegida en el frontend Next: fijarla en la cookie que lee el
    //    snippet "ImperioDev Currency Global V15" (nakama_currency). La cookie
    //    es httpOnly, así que el navegador no puede escribirla con JS; se pasa
    //    por la URL del bridge y se fija aquí (servidor) antes del redirect.
    if ( ! empty( $_GET['currency'] ) ) {
        $currency = strtoupper( sanitize_text_field( $_GET['currency'] ) );
        if ( in_array( $currency, array( 'MXN', 'USD' ), true ) ) {
            setcookie(
                'nakama_currency',
                $currency,
                time() + DAY_IN_SECONDS,
                COOKIEPATH,
                COOKIE_DOMAIN,
                is_ssl(),
                true
            );
            // Disponible de inmediato para los filtros de moneda de ESTA petición.
            $_COOKIE['nakama_currency'] = $currency;
            if ( $debug ) echo "Moneda fijada: $currency<br>";
        }
    }

    // Asegurar que la sesión de WC esté iniciada
    if ( ! WC()->session || ! WC()->session->has_session() ) {
        WC()->session = new WC_Session_Handler();
        WC()->session->init();
    }

    // Asegurar que el carrito esté cargado
    if ( is_null( WC()->cart ) ) {
        WC()->cart = new WC_Cart();
    }

    if ( $debug ) echo "Bridge iniciado. Cart cargado.<br>";

    // MODO PAGO DE COTIZACIÓN: ?nk_bridge=pay-quote&order=<id>&key=<order_key>
    // Lleva la cotización por el CHECKOUT NORMAL (dirección de envío,
    // paqueterías y cupones) en lugar de la página order-pay, que no los pide.
    if ( 'pay-quote' === $_GET['nk_bridge'] ) {
        nakama_pay_quote_via_checkout( $debug );
        return;
    }

    // Referencias "ID:QTY" y "ID:ORDER_KEY" del carrito headless.
    //    Cualquiera de los dos puede faltar (un carrito de solo cotizaciones
    //    es válido), pero no ambos.
    $items_param  = isset( $_GET['items'] )  ? trim( sanitize_text_field( $_GET['items'] ) )  : '';
    $quotes_param = isset( $_GET['quotes'] ) ? trim( sanitize_text_field( $_GET['quotes'] ) ) : '';
    if ( '' === $items_param && '' === $quotes_param ) {
        if ( $debug ) echo "Error: No hay items ni cotizaciones en la URL.<br>";
        return;
    }

    if ( '' !== $quotes_param ) {
        $pending_order = nakama_find_pending_quote_checkout( $quotes_param, $items_param, $currency ?? '' );
        if ( $pending_order ) {
            if ( $debug ) {
                echo 'Checkout existente recuperado: pedido #' . (int) $pending_order->get_id() . '.';
                exit;
            }
            wp_safe_redirect( $pending_order->get_checkout_payment_url() );
            exit;
        }
    }

    WC()->cart->empty_cart();
    if ( $debug ) echo "Carrito limpiado.<br>";

    if ( '' !== $items_param ) {
        $items_raw = explode( ',', $items_param );
        if ( $debug ) echo "Items detectados: " . count($items_raw) . "<br>";

        foreach ( $items_raw as $item_str ) {
            $parts = explode( ':', $item_str );
            if ( count( $parts ) < 2 ) continue;

            $product_id = (int) $parts[0];
            $quantity   = (int) $parts[1];

            if ( $product_id <= 0 || $quantity <= 0 ) continue;

            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                if ( $debug ) echo "Error: Producto ID $product_id no encontrado.<br>";
                continue;
            }

            if ( $product->is_type( 'variation' ) ) {
                $parent_id = $product->get_parent_id();
                $added = WC()->cart->add_to_cart( $parent_id, $quantity, $product_id );
                if ( $debug ) echo "Añadiendo variación $product_id (Parent $parent_id) x $quantity: " . ($added ? 'OK' : 'FAIL') . "<br>";
            } else {
                $added = WC()->cart->add_to_cart( $product_id, $quantity );
                if ( $debug ) echo "Añadiendo producto simple $product_id x $quantity: " . ($added ? 'OK' : 'FAIL') . "<br>";
            }
        }
    }

    // 2.4 Cotizaciones del carrito mixto. Todas deben entrar: continuar solo
    //     con los productos físicos cobraría un pedido distinto al que el
    //     cliente revisó en el carrito headless.
    if ( '' !== $quotes_param ) {
        $quote_batch = nakama_add_quote_batch_to_wc_cart( $quotes_param );
        foreach ( $quote_batch['errors'] as $error ) {
            wc_add_notice( sprintf( 'No se pudo preparar una cotización: %s.', $error ), 'error' );
        }
        if ( $debug ) {
            foreach ( $quote_batch['attempts'] as $attempt ) {
                echo 'Cotización ' . (int) $attempt['order_id'] . ': '
                    . ( true === $attempt['result'] ? 'OK' : esc_html( $attempt['result'] ) ) . '<br>';
            }
        }
        if ( ! $quote_batch['ok'] ) {
            if ( $debug ) {
                echo 'Checkout detenido: al menos una cotización fue rechazada.';
                exit;
            }
            wp_safe_redirect( add_query_arg(
                array( 'quote_error' => 'unavailable' ),
                home_url( '/cart/' )
            ) );
            exit;
        }
    }

    // Todo resultó inválido: un checkout vacío solo confunde.
    if ( WC()->cart->is_empty() ) {
        if ( $debug ) { echo 'Carrito vacío tras validar items y cotizaciones.'; exit; }
        wp_safe_redirect( home_url( '/mi-cuenta/' ) );
        exit;
    }

    // 2.5 Resolver una sola promoción. La intención tipada del frontend se
    //     vuelve a validar y nunca cae en una alternativa de menor prioridad.
    nakama_checkout_bridge_apply_promotion( $_GET, $debug );

    // 3. Redirigir al checkout
    $checkout_url = wc_get_checkout_url();
    
    if ( $debug ) {
        echo "Redirección preparada a: $checkout_url<br>";
        echo "<a href='$checkout_url'>Ir al checkout manualmente (Debug)</a>";
        exit;
    }

    wp_safe_redirect( $checkout_url );
    exit;
}

/**
 * PAGO DE COTIZACIONES POR EL CHECKOUT NORMAL
 * La página order-pay de WooCommerce no pide dirección de envío ni calcula
 * paqueterías/cupones. Para cobrar una cotización con envío real, el pedido
 * de cotización se convierte en un artículo de carrito (producto oculto con
 * el precio asignado) y el cliente pasa por el checkout estándar. Al pagar,
 * el folio NK-x se transfiere al pedido nuevo y la cotización original se
 * cancela con una nota de referencia.
 */

/** Producto oculto reutilizable que representa una cotización en el carrito. */
function nakama_quote_product_id() {
    $id = (int) get_option( 'nakama_quote_product_id' );
    if ( $id && 'publish' === get_post_status( $id ) ) {
        return $id;
    }
    $p = new WC_Product_Simple();
    $p->set_name( 'Cotización Personalizada Nakama' );
    $p->set_status( 'publish' );
    $p->set_catalog_visibility( 'hidden' );
    $p->set_regular_price( '0' );
    $p->set_price( '0' );
    $p->set_virtual( false ); // físico: el checkout debe pedir envío
    $p->set_sold_individually( true );
    // Peso/dimensiones por defecto para que la paquetería cotice; el taller
    // puede ajustarlos editando este producto (queda oculto del catálogo).
    $p->set_weight( '1' );
    $id = $p->save();
    update_option( 'nakama_quote_product_id', $id );
    return $id;
}

// El placeholder guarda sold_individually=true, pero un carrito mixto puede
// llevar VARIAS cotizaciones y todas usan el mismo producto: sin este filtro
// WooCommerce rechazaría la segunda ("solo puedes tener 1"). Cada cotización
// sigue siendo un artículo separado porque su meta produce un cart_item_key
// distinto, y el guard de check_cart_items fuerza cantidad 1 por artículo.
add_filter( 'woocommerce_is_sold_individually', function ( $sold, $product ) {
    if ( $product && (int) get_option( 'nakama_quote_product_id' ) === $product->get_id() ) {
        return false;
    }
    return $sold;
}, 10, 2 );

/**
 * Valida una cotización y la añade al carrito de WC como artículo.
 *
 * El precio de la cotización es el precio FINAL acordado: se guarda junto con
 * su moneda y el hook de precio (prioridad 1000, después del conversor del
 * sitio) lo fija en la moneda que el cliente esté viendo, SIN el margen de
 * productos: 100 USD se ven/pagan como 100 USD.
 *
 * @return true|string true si se añadió; texto con el motivo si no procede.
 */
function nakama_add_quote_to_wc_cart( $order_id, $key ) {
    $order = $order_id ? wc_get_order( $order_id ) : false;
    if ( ! $order || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
        return 'no existe o la llave no coincide';
    }

    $eligibility = nakama_quote_payment_eligibility( $order );
    if ( ! $eligibility['eligible'] ) {
        switch ( $eligibility['code'] ) {
            case 'not_quote':
                return 'no es una solicitud de cotización';
            case 'not_payable_status':
                return 'ya no requiere pago (estado: ' . $order->get_status() . ')';
            case 'unsupported_currency':
                return 'usa una moneda no soportada';
            default:
                return 'aún no tiene precio asignado';
        }
    }

    $total = (float) $order->get_total();

    $added = WC()->cart->add_to_cart(
        nakama_quote_product_id(),
        1,
        0,
        array(),
        array(
            'nakama_quote_order_id' => $order->get_id(),
            'nakama_quote_folio'    => (string) $order->get_meta( '_nakama_quote_folio' ),
            'nakama_quote_price'    => $total,
            'nakama_quote_currency' => $order->get_currency() ? $order->get_currency() : get_option( 'woocommerce_currency', 'MXN' ),
        )
    );

    return $added ? true : 'no se pudo añadir al carrito';
}

function nakama_can_resume_quote_checkout_order( $order, $customer_id ) {
    return $order instanceof WC_Order
        && $customer_id > 0
        && (int) $order->get_customer_id() === $customer_id
        && in_array( $order->get_status(), array( 'pending', 'failed' ), true )
        && $order->needs_payment();
}

/**
 * Resume a previously created order only when it represents the same items.
 * The saved order retains its shipping and discounts and is reviewed before payment.
 */
function nakama_find_pending_quote_checkout( $quotes_param, $items_param, $currency ) {
    $customer_id = get_current_user_id();
    if ( ! $customer_id || '' === $quotes_param ) {
        return false;
    }

    $requested_lines = array();
    foreach ( explode( ',', $quotes_param ) as $entry ) {
        $parts = explode( ':', trim( $entry ), 2 );
        $quote_id = absint( $parts[0] );
        $quote_key = trim( $parts[1] ?? '' );
        $source = $quote_id ? wc_get_order( $quote_id ) : false;
        if (
            '' === $quote_key
            || ! $source
            || ! hash_equals( $source->get_order_key(), $quote_key )
            || 'cancelled' !== $source->get_status()
            || '' === (string) $source->get_meta( '_nakama_quote_folio_ref' )
        ) {
            return false;
        }
        $requested_lines[ "quote:$quote_id" ] = 1;
    }

    if ( '' !== $items_param ) {
        foreach ( explode( ',', $items_param ) as $entry ) {
            $parts = explode( ':', trim( $entry ), 2 );
            $product_id = (int) $parts[0];
            $quantity = (int) ( $parts[1] ?? 0 );
            if ( $product_id <= 0 || $quantity <= 0 ) {
                return false;
            }
            $key = "product:$product_id";
            $requested_lines[ $key ] = ( $requested_lines[ $key ] ?? 0 ) + $quantity;
        }
    }

    $pending_orders = wc_get_orders( array(
        'customer_id' => $customer_id,
        'status'      => array( 'wc-pending', 'wc-failed' ),
        'limit'       => -1,
    ) );
    $matching_order = false;
    ksort( $requested_lines );
    foreach ( $pending_orders as $order ) {
        if (
            ! nakama_can_resume_quote_checkout_order( $order, $customer_id )
            || ( '' !== $currency && $currency !== $order->get_currency() )
        ) {
            continue;
        }
        $order_lines = array();
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $quote_id = (int) $item->get_meta( '_nakama_quote_source_order' );
            $product_id = $item->get_variation_id() ?: $item->get_product_id();
            $key = $quote_id ? "quote:$quote_id" : "product:$product_id";
            $order_lines[ $key ] = ( $order_lines[ $key ] ?? 0 ) + (int) $item->get_quantity();
        }
        ksort( $order_lines );
        if ( $order_lines === $requested_lines ) {
            if ( $matching_order ) {
                return false;
            }
            $matching_order = $order;
        }
    }

    return $matching_order;
}

/**
 * Añade todas las cotizaciones solicitadas o rechaza el lote completo.
 *
 * El carrito de WooCommerce ya fue reconstruido con los productos físicos al
 * llegar aquí. Si una sola cotización falla, se vacía para impedir que el
 * cliente continúe y pague únicamente esos productos.
 *
 * @return array{ok:bool,attempts:array<int,array{order_id:int,result:true|string}>,errors:string[]}
 */
function nakama_add_quote_batch_to_wc_cart( $quotes_param ) {
    $attempts   = array();
    $errors     = array();
    $seen_quotes = array();

    foreach ( explode( ',', (string) $quotes_param ) as $quote_str ) {
        $quote_str = trim( $quote_str );
        if ( '' === $quote_str ) {
            continue;
        }

        $parts = explode( ':', $quote_str, 2 );
        $quote_id  = isset( $parts[0] ) ? absint( $parts[0] ) : 0;
        $quote_key = isset( $parts[1] ) ? trim( $parts[1] ) : '';

        if ( $quote_id <= 0 || '' === $quote_key ) {
            $message    = 'la referencia está incompleta';
            $attempts[] = array( 'order_id' => $quote_id, 'result' => $message );
            $errors[]   = $message;
            continue;
        }
        if ( isset( $seen_quotes[ $quote_id ] ) ) {
            continue;
        }
        $seen_quotes[ $quote_id ] = true;

        $result     = nakama_add_quote_to_wc_cart( $quote_id, $quote_key );
        $attempts[] = array( 'order_id' => $quote_id, 'result' => $result );
        if ( true !== $result ) {
            $errors[] = $result;
        }
    }

    if ( ! empty( $errors ) ) {
        WC()->cart->empty_cart();
    }

    return array(
        'ok'       => empty( $errors ),
        'attempts' => $attempts,
        'errors'   => $errors,
    );
}

/**
 * Build the direct-payment cart only after the quote was accepted and added.
 * Rejections therefore cannot clear the customer's existing WooCommerce cart.
 *
 * @return true|string
 */
function nakama_prepare_quote_only_cart( $order_id, $key ) {
    $result = nakama_add_quote_to_wc_cart( $order_id, $key );
    if ( true !== $result ) {
        return $result;
    }

    $kept_target = false;
    foreach ( WC()->cart->get_cart() as $cart_key => $cart_item ) {
        $is_target = isset( $cart_item['nakama_quote_order_id'] )
            && (int) $cart_item['nakama_quote_order_id'] === (int) $order_id;
        if ( $is_target && ! $kept_target ) {
            $kept_target = true;
            WC()->cart->set_quantity( $cart_key, 1, false );
            continue;
        }
        WC()->cart->remove_cart_item( $cart_key );
    }

    return true;
}

/** Valida el pedido de cotización y manda al cliente al checkout normal. */
function nakama_pay_quote_via_checkout( $debug = false ) {
    $order_id = absint( $_GET['order'] ?? 0 );
    $key      = sanitize_text_field( $_GET['key'] ?? '' );

    // Camino rápido "Pagar ahora": SOLO esta cotización. El carrito anterior
    // se toca únicamente después de que la referencia fue aceptada y añadida.
    $result = nakama_prepare_quote_only_cart( $order_id, $key );

    if ( true !== $result ) {
        if ( $debug ) { echo 'Cotización rechazada: ' . esc_html( $result ); exit; }
        // Llave inválida -> home (posible enlace manipulado); el resto son
        // estados legítimos del pedido y el cliente los entiende en Mi Cuenta.
        $dest = ( 'no existe o la llave no coincide' === $result ) ? '/' : '/mi-cuenta/';
        wp_safe_redirect( home_url( $dest ) );
        exit;
    }

    if ( class_exists( 'Nakama_Sales_Carts', false ) ) {
        Nakama_Sales_Carts::reset_session();
    }

    if ( $debug ) {
        echo 'Cotización al carrito: OK<br>';
        echo "<a href='" . esc_url( wc_get_checkout_url() ) . "'>Ir al checkout</a>";
        exit;
    }

    wp_safe_redirect( wc_get_checkout_url() );
    exit;
}

/**
 * BRIDGE: Social login (Nextend) -> JWT del frontend
 * URL: https://nakamabordados.com/index.php?nk_bridge=social-login&back=/mi-cuenta/
 *
 * Tras el OAuth, Nextend deja al usuario autenticado con cookie de WordPress,
 * pero el frontend estático trabaja con el JWT de WPGraphQL. La REST API con
 * cookie exigiría un nonce que el frontend todavía no tiene, así que la
 * conversión se hace aquí, en contexto web normal, y el token viaja de vuelta
 * en el FRAGMENT de la URL (no llega a los logs del servidor ni al Referer).
 */
function nakama_social_login_bridge() {
    // La respuesta depende de la cookie de sesión: nunca debe cachearse.
    nocache_headers();
    header( 'X-LiteSpeed-Cache-Control: no-cache' );

    $back = nakama_safe_internal_path( isset( $_GET['back'] ) ? (string) wp_unslash( $_GET['back'] ) : '' );
    if ( '' === $back ) {
        $back = '/';
    }

    $token = null;
    $user  = wp_get_current_user();
    if ( $user && $user->ID && class_exists( '\WPGraphQL\JWT_Authentication\Auth' ) ) {
        // get_token() valida que el usuario sea el de la sesión actual, que es
        // justo el caso aquí. Devuelve el token, null o WP_Error (por ejemplo
        // si falta GRAPHQL_JWT_AUTH_SECRET_KEY).
        $issued = \WPGraphQL\JWT_Authentication\Auth::get_token( $user );
        if ( ! is_wp_error( $issued ) && is_string( $issued ) && '' !== $issued ) {
            $token = $issued;
        }
    }

    if ( null === $token ) {
        $sep = ( false === strpos( $back, '?' ) ) ? '?' : '&';
        wp_safe_redirect( home_url( $back . $sep . 'social_error=1' ) );
        exit;
    }

    wp_safe_redirect( home_url( $back ) . '#nk_jwt=' . rawurlencode( $token ) );
    exit;
}

// Precio y nombre del artículo de cotización en el carrito.
// Prioridad 1000: corre DESPUÉS del conversor de moneda del sitio (999) y
// fija el precio FINAL en la moneda que el cliente está viendo, exento del
// margen de productos. Conversión cruzada con el tipo de cambio REAL
// (pesos_reales = 1/rate + 2): cotización de 100 USD -> 100 USD en vista USD
// y 1,747 MXN en vista MXN; cotización en MXN -> división inversa.
add_action( 'woocommerce_before_calculate_totals', function ( $cart ) {
    foreach ( $cart->get_cart() as $cart_item ) {
        if ( ! isset( $cart_item['nakama_quote_price'] ) ) {
            continue;
        }

        $price          = (float) $cart_item['nakama_quote_price'];
        $quote_currency = ! empty( $cart_item['nakama_quote_currency'] )
            ? $cart_item['nakama_quote_currency']
            : get_option( 'woocommerce_currency', 'MXN' );
        // Moneda activa (el conversor del sitio filtra woocommerce_currency).
        $display_currency = get_woocommerce_currency();

        if ( $display_currency !== $quote_currency ) {
            $rate = nakama_get_usd_rate();
            if ( $rate && $rate > 0 ) {
                $pesos_reales = ( 1 / $rate ) + 2;
                if ( 'USD' === $quote_currency ) {
                    $price = round( $price * $pesos_reales, 2 ); // USD -> MXN
                } elseif ( 'USD' === $display_currency ) {
                    $price = round( $price / $pesos_reales, 2 ); // MXN -> USD
                }
            }
            // Sin tipo de cambio disponible: se deja el precio tal cual
            // (caso raro; el transient se renueva solo).
        }

        $cart_item['data']->set_price( $price );
        if ( ! empty( $cart_item['nakama_quote_folio'] ) ) {
            $cart_item['data']->set_name( 'Cotización ' . $cart_item['nakama_quote_folio'] );
        }
    }
}, 1000 );

// Referencia de cada cotización EN SU LINE ITEM: con varias en el mismo
// pedido, una meta a nivel pedido se sobrescribiría entre sí (le pasaba al
// folio, al source y al PDF). El item conserva la suya pase lo que pase.
function nakama_populate_quote_order_line_item( $item, $values ) {
    if ( ! isset( $values['nakama_quote_order_id'] ) ) {
        return true;
    }

    $src_id = (int) $values['nakama_quote_order_id'];
    $src_quote = $src_id ? wc_get_order( $src_id ) : false;
    $eligibility = nakama_quote_payment_eligibility( $src_quote );
    if ( ! $eligibility['eligible'] ) {
        return false;
    }

    $item->add_meta_data( '_nakama_quote_source_order', $src_id, true );
    $folio = (string) $src_quote->get_meta( '_nakama_quote_folio' );
    if ( '' !== $folio ) {
        $item->add_meta_data( 'Folio', $folio, true );
    }

    // PDF is optional and copied only from the revalidated source.
    $pdf = (string) $src_quote->get_meta( '_nakama_quote_pdf_url' );
    if ( '' !== $pdf ) {
        $item->add_meta_data( '_nakama_quote_pdf_url', $pdf, true );
    }

    return true;
}
add_action( 'woocommerce_checkout_create_order_line_item', function ( $item, $cart_item_key, $values, $order ) {
    if ( ! nakama_populate_quote_order_line_item( $item, $values ) ) {
        throw new Exception( 'La cotización ya no está disponible para pago. Actualiza el carrito e inténtalo de nuevo.' );
    }
}, 10, 4 );

// Meta a nivel pedido SOLO cuando hay exactamente una cotización: así el
// pedido nuevo toma el folio como número (filtro woocommerce_order_number) y
// Producción encuentra el PDF donde siempre. Con varias, el pedido conserva
// su número nativo y cada línea lleva su folio — no hay un único NK-x que
// pueda representarlas a todas.
add_action( 'woocommerce_checkout_create_order', function ( $order ) {
    $quote_items = array();
    foreach ( $order->get_items( 'line_item' ) as $item ) {
        if ( $item->get_meta( '_nakama_quote_source_order' ) ) {
            $quote_items[] = $item;
        }
    }
    if ( 1 !== count( $quote_items ) ) {
        return;
    }
    $item = $quote_items[0];
    $order->update_meta_data( '_nakama_quote_source_order', (int) $item->get_meta( '_nakama_quote_source_order' ) );
    $folio = $item->get_meta( 'Folio' );
    if ( $folio ) {
        $order->update_meta_data( '_nakama_quote_folio', $folio );
    }
    $pdf = $item->get_meta( '_nakama_quote_pdf_url' );
    if ( $pdf ) {
        $order->update_meta_data( '_nakama_quote_pdf_url', $pdf );
    }
}, 20 );

// Al crear el pedido de pago, se libera el folio y se cierra la cotización
// original para que no pueda generar otro pedido. El pago se registra en el
// pedido nuevo. Se recorren las líneas para cubrir varias cotizaciones.
function nakama_finalize_quote_sources( $order_id, $order ) {
    $src_ids = array();
    foreach ( $order->get_items( 'line_item' ) as $item ) {
        $sid = (int) $item->get_meta( '_nakama_quote_source_order' );
        if ( $sid ) {
            $src_ids[ $sid ] = true;
        }
    }

    foreach ( array_keys( $src_ids ) as $src_id ) {
        $src = wc_get_order( $src_id );
        if ( ! $src ) {
            continue;
        }
        if ( '' !== (string) $src->get_meta( '_nakama_quote_folio_ref' ) || $src->has_status( 'cancelled' ) ) {
            $src->add_order_note( sprintf( 'El pedido #%d volvió a referenciar esta cotización; ya estaba procesada, sin cambios.', $order_id ) );
            $src->save();
            continue;
        }
        $eligibility = nakama_quote_payment_eligibility( $src );
        if ( ! $eligibility['eligible'] ) {
            $src->add_order_note( sprintf( 'El pedido #%d referenció esta fuente, pero no era una cotización elegible (%s). Sin cambios.', $order_id, $eligibility['code'] ) );
            $src->save();
            continue;
        }
        $folio = $src->get_meta( '_nakama_quote_folio' );
        // Liberar el folio del original para que el número NK-x identifique al nuevo.
        $src->delete_meta_data( '_nakama_quote_folio' );
        $src->update_meta_data( '_nakama_quote_folio_ref', $folio );
        $src->add_order_note( sprintf( 'Cotización %s incluida en el pedido #%d (checkout normal con envío). Consulta el estado de ese pedido para confirmar el pago.', $folio, $order_id ) );
        $src->update_status( 'cancelled', 'Reemplazada por el pedido de pago con envío.' );
        $src->save();
    }
}
add_action( 'woocommerce_checkout_order_processed', function ( $order_id, $posted_data, $order ) {
    nakama_finalize_quote_sources( $order_id, $order );
}, 10, 3 );

// Entre que la cotización entró al carrito y el cliente paga puede pasar de
// todo: pagarla en otra pestaña con "Pagar ahora", o que el taller la cierre.
// WooCommerce ejecuta esto en el carrito y justo antes de crear el pedido: la
// cotización que ya no proceda sale con aviso, y ninguna lleva cantidad > 1.
function nakama_revalidate_quote_cart() {
    if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
        return;
    }
    foreach ( WC()->cart->get_cart() as $cart_key => $cart_item ) {
        if ( empty( $cart_item['nakama_quote_order_id'] ) ) {
            continue;
        }
        if ( (int) $cart_item['quantity'] > 1 ) {
            WC()->cart->set_quantity( $cart_key, 1, false );
        }
        $src = wc_get_order( (int) $cart_item['nakama_quote_order_id'] );
        $eligibility = nakama_quote_payment_eligibility( $src );
        if ( ! $eligibility['eligible'] ) {
            WC()->cart->remove_cart_item( $cart_key );
            $folio = ! empty( $cart_item['nakama_quote_folio'] ) ? $cart_item['nakama_quote_folio'] : '';
            wc_add_notice( sprintf( 'La cotización %s ya no está pendiente de pago; se quitó del carrito.', $folio ), 'notice' );
        }
    }
}
add_action( 'woocommerce_check_cart_items', 'nakama_revalidate_quote_cart' );

function nakama_validate_quote_checkout( $data, $errors ) {
    nakama_revalidate_quote_cart();
    if (
        function_exists( 'WC' )
        && WC()->cart
        && WC()->cart->is_empty()
        && is_object( $errors )
        && method_exists( $errors, 'add' )
    ) {
        $errors->add( 'nakama_quote_invalid', 'La cotización ya no está disponible para pago. Actualiza el carrito e inténtalo de nuevo.' );
    }
}
add_action( 'woocommerce_after_checkout_validation', 'nakama_validate_quote_checkout', 10, 2 );

// Nota: el envío gratis, el descuento por transferencia y los cupones se
// gestionan desde otro plugin; este plugin no interviene en esas promos.

// Webhook para sincronizar Base de datos al actualizar/crear producto
add_action( 'save_post_product', 'nakama_trigger_db_sync', 10, 3 );
function nakama_trigger_db_sync( $post_id, $post, $update ) {
    if ( $post->post_status !== 'publish' ) {
        return;
    }
    
    // Cambiar localhost por la URL de tu Next.js cuando esté en producción
    $nextjs_sync_url = 'http://localhost:3000/api/sync-db';
    
    // Usamos wp_remote_post en background timeout pequeño para no alentar WP
    wp_remote_post( $nextjs_sync_url, array(
        'timeout'   => 1,
        'blocking'  => false,
        'body'      => json_encode( array( 'product_id' => $post_id, 'action' => 'update' ) ),
        'headers'   => array( 'Content-Type' => 'application/json' )
    ) );
}
