<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Nakama_Sales_Carts {
    const POST_TYPE = 'nk_sale_cart';
    const META = '_nakama_sale_cart';
    const SOURCE = '_nakama_sale_cart_id';
    const SESSION = 'nakama_sale_cart_id';
    const LIFETIME = 7 * DAY_IN_SECONDS;

    public static function register() {
        register_post_type( self::POST_TYPE, array(
            'public'             => false,
            'publicly_queryable' => false,
            'show_ui'            => false,
            'show_in_rest'       => false,
            'supports'           => array(),
        ) );
    }

    public static function register_routes() {
        register_rest_route( 'nakama/v1', '/sales-cart/open', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'open' ),
            'permission_callback' => 'is_user_logged_in',
        ) );
    }

    public static function record( $id ) {
        $post = get_post( $id );
        if ( ! $post || self::POST_TYPE !== $post->post_type || 'private' !== $post->post_status ) {
            return null;
        }
        $record = get_post_meta( $id, self::META, true );
        return is_array( $record ) ? $record : null;
    }

    private static function signature( $id ) {
        return hash_hmac( 'sha256', 'nakama-sales-cart:' . $id, wp_salt( 'auth' ) );
    }

    public static function url( $id ) {
        return home_url( '/carrito-de-venta/' ) . '#enlace=' . $id . '.' . self::signature( $id );
    }

    public static function available( $record, $customer_id ) {
        return $record && (int) $record['customer'] === $customer_id
            && empty( $record['revoked'] ) && (int) $record['expires'] > time();
    }

    public static function active_id() {
        return function_exists( 'WC' ) && WC()->session ? (int) WC()->session->get( self::SESSION ) : 0;
    }

    public static function quote( $id, $customer_id ) {
        $order = $id ? wc_get_order( $id ) : false;
        return $order instanceof WC_Order && (int) $order->get_customer_id() === $customer_id ? $order : null;
    }

    public static function copyable_order( $order ) {
        if ( ! $order instanceof WC_Order || ! $order->get_customer_id() ) {
            return false;
        }
        if ( nakama_is_quote_request( $order ) ) {
            return nakama_quote_payment_eligibility( $order )['eligible'];
        }
        return ! $order->has_status( array( 'pending', 'failed', 'on-hold', 'checkout-draft' ) );
    }

    public static function order_for_cart( $id, $customer_id ) {
        $order = self::quote( (int) get_post_meta( $id, '_nakama_sale_cart_order', true ), $customer_id );
        if ( $order && $id === (int) $order->get_meta( self::SOURCE ) ) {
            return $order;
        }
        // Recover the link if checkout saved the order before updating the record.
        $record = self::record( $id );
        $created = $record ? (int) $record['expires'] - self::LIFETIME : time();
        foreach ( wc_get_orders( array( 'customer_id' => $customer_id, 'date_created' => '>=' . $created, 'limit' => -1 ) ) as $candidate ) {
            if ( $id === (int) $candidate->get_meta( self::SOURCE ) && $customer_id === (int) $candidate->get_customer_id() ) {
                return $candidate;
            }
        }
        return null;
    }

    public static function lock( $id ) {
        global $wpdb;
        $name = 'nk-sale-' . md5( $wpdb->prefix . ':' . $id );
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) {
            throw new RuntimeException( 'Esta compra se está preparando en otra sesión. Inténtalo de nuevo.' );
        }
        register_shutdown_function( static function () use ( $wpdb, $name ) {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
        } );
    }

    private static function order_response( $order ) {
        if ( $order->has_status( array( 'pending', 'failed' ) ) && $order->needs_payment() ) {
            return self::response( $order->get_checkout_payment_url() );
        }
        return new WP_Error( 'sales_cart_used', 'Este carrito ya generó un pedido. Consulta su estado en Mi cuenta.', array( 'status' => 409 ) );
    }

    private static function response( $url ) {
        $response = rest_ensure_response( array( 'checkoutUrl' => $url ) );
        $response->header( 'Cache-Control', 'private, no-store' );
        return $response;
    }

    public static function open( WP_REST_Request $request ) {
        $token = $request->get_param( 'token' );
        $customer_id = get_current_user_id();
        $record = null;
        if ( is_string( $token ) && preg_match( '/^([1-9][0-9]{0,17})\.([a-f0-9]{64})$/D', $token, $matches ) ) {
            $id = (int) $matches[1];
            if ( hash_equals( self::signature( $id ), $matches[2] ) ) {
                $record = self::record( $id );
            }
        }
        if ( ! self::available( $record, $customer_id ) ) {
            return new WP_Error( 'sales_cart_unavailable', 'El enlace caducó, fue revocado o corresponde a otra cuenta.', array( 'status' => 404 ) );
        }
        if ( ! function_exists( 'wc_load_cart' ) ) {
            return new WP_Error( 'sales_cart_checkout', 'El checkout no está disponible en este momento.', array( 'status' => 503 ) );
        }

        try {
            self::lock( $id );
            if ( ! self::available( self::record( $id ), $customer_id ) ) {
                throw new RuntimeException( 'Este enlace ya no está disponible.' );
            }
            $order = self::order_for_cart( $id, $customer_id );
            if ( $order ) {
                return self::order_response( $order );
            }
            self::load_cart( $id, $record, $customer_id );
            return self::response( wc_get_checkout_url() );
        } catch ( RuntimeException $error ) {
            return new WP_Error( 'sales_cart_checkout', $error->getMessage(), array( 'status' => 409 ) );
        }
    }

    private static function load_cart( $id, $record, $customer_id ) {
        wc_load_cart();
        $cart = WC()->cart;
        $session = WC()->session;
        if ( ! $cart || ! $session ) {
            throw new RuntimeException( 'No pudimos iniciar tu sesión de pago.' );
        }
        $old_items = $cart->get_cart();
        $old_coupons = $cart->get_applied_coupons();
        $old_notices = wc_get_notices();
        $old_sale = self::active_id();
        $session->set( self::SESSION, $id );
        $cart->set_cart_contents( array() );
        $cart->set_applied_coupons( array() );
        try {
            foreach ( $record['products'] as $product_id => $quantity ) {
                $product = wc_get_product( $product_id );
                if ( ! $product ) {
                    throw new RuntimeException( 'Un producto ya no está disponible. Solicita un carrito actualizado.' );
                }
                $parent = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product_id;
                $variation = $product->is_type( 'variation' ) ? $product_id : 0;
                if ( ! $cart->add_to_cart( $parent, $quantity, $variation ) ) {
                    throw new RuntimeException( 'Un producto o variante ya no está disponible en la cantidad solicitada.' );
                }
            }
            foreach ( $record['quotes'] as $quote_id ) {
                $quote = self::quote( $quote_id, $customer_id );
                if ( ! $quote || true !== nakama_add_quote_to_wc_cart( $quote_id, $quote->get_order_key() ) ) {
                    throw new RuntimeException( 'Una cotización ya no está disponible. Solicita un carrito actualizado.' );
                }
            }
            if ( ! self::matches( $cart->get_cart(), $record ) ) {
                throw new RuntimeException( 'No pudimos preparar todos los artículos del carrito.' );
            }
            nakama_checkout_bridge_apply_promotion( array(), false );
            $cart->calculate_totals();
            $session->set( 'order_awaiting_payment', 0 );
            $session->set_customer_session_cookie( true );
        } catch ( Throwable $error ) {
            $cart->set_cart_contents( $old_items );
            $cart->set_applied_coupons( $old_coupons );
            $session->set( self::SESSION, $old_sale );
            $cart->calculate_totals();
            wc_set_notices( $old_notices );
            throw $error instanceof RuntimeException
                ? $error
                : new RuntimeException( 'No pudimos cargar la compra. Tu carrito anterior se conservó.' );
        }
    }

    public static function matches( $lines, $record ) {
        $products = array();
        $quotes = array();
        foreach ( $lines as $line ) {
            $quantity = (int) $line['quantity'];
            if ( ! empty( $line['nakama_quote_order_id'] ) ) {
                $id = (int) $line['nakama_quote_order_id'];
                $quotes[$id] = ( $quotes[$id] ?? 0 ) + $quantity;
            } else {
                $id = (int) ( $line['variation_id'] ?: $line['product_id'] );
                $products[$id] = ( $products[$id] ?? 0 ) + $quantity;
            }
        }
        return $products == $record['products'] && $quotes == array_fill_keys( $record['quotes'], 1 );
    }

    public static function validate_checkout( $data, $errors ) {
        $id = self::active_id();
        $posted_id = absint( $_POST['nk_sales_checkout_id'] ?? 0 );
        if ( ! $id && ! $posted_id ) {
            return;
        }
        $record = self::record( $id );
        if ( $posted_id !== $id || ! self::available( $record, get_current_user_id() )
            || ! self::matches( WC()->cart->get_cart(), $record ) ) {
            $errors->add( 'sales_cart_invalid', 'Este carrito cambió o dejó de estar disponible. Abre de nuevo el enlace que te compartieron.' );
        }
    }

    public static function checkout_field() {
        $id = self::active_id();
        if ( $id ) {
            printf( '<input type="hidden" name="nk_sales_checkout_id" value="%d">', $id );
        }
    }

    public static function guard_store_api_checkout() {
        if ( self::active_id() ) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'nakama_sales_checkout', 'Abre el enlace de venta para completar este pedido en el checkout de Nakama.', 409
            );
        }
    }

    private static function lock_quote_sources( $cart_items ) {
        $ids = array_unique( array_filter( array_map( 'intval', array_column( $cart_items, 'nakama_quote_order_id' ) ) ) );
        sort( $ids, SORT_NUMERIC );
        foreach ( $ids as $id ) {
            self::lock( 'quote-' . $id );
            if ( ! nakama_quote_payment_eligibility( wc_get_order( $id ) )['eligible'] ) {
                throw new RuntimeException( 'Una de las cotizaciones ya no está disponible para este pedido.' );
            }
        }
    }

    public static function mark_order( $order ) {
        $id = self::active_id();
        $cart_items = WC()->cart->get_cart();
        self::lock_quote_sources( $cart_items );
        if ( ! $id ) {
            return;
        }
        self::lock( $id );
        $customer_id = get_current_user_id();
        $record = self::record( $id );
        if ( ! self::available( $record, $customer_id ) || $customer_id !== (int) $order->get_customer_id()
            || ! self::matches( $cart_items, $record ) ) {
            throw new RuntimeException( 'Este carrito cambió o dejó de estar disponible.' );
        }
        $existing = self::order_for_cart( $id, $customer_id );
        if ( $existing && $existing->get_id() !== $order->get_id() ) {
            throw new RuntimeException( 'Esta compra ya tiene un pedido. Abre el enlace de nuevo para retomar el pago.' );
        }
        $order->update_meta_data( self::SOURCE, $id );
    }

    public static function link_order( $order_id, $data, $order ) {
        $id = (int) $order->get_meta( self::SOURCE );
        if ( $id ) {
            update_post_meta( $id, '_nakama_sale_cart_order', $order_id );
        }
    }

    public static function keep_personal_cart( $enabled ) {
        return $enabled && ! self::active_id();
    }

    public static function reset_session() {
        if ( self::active_id() ) {
            WC()->session->set( self::SESSION, 0 );
        }
    }

    public static function guard_cart_update( $passed ) {
        if ( ! self::active_id() ) {
            return $passed;
        }
        wc_add_notice( 'Los artículos de este carrito fueron preparados por Nakama. Solicita un enlace nuevo para cambiarlos.', 'error' );
        return false;
    }
}

add_action( 'init', array( 'Nakama_Sales_Carts', 'register' ) );
add_action( 'rest_api_init', array( 'Nakama_Sales_Carts', 'register_routes' ) );
add_action( 'woocommerce_checkout_before_customer_details', array( 'Nakama_Sales_Carts', 'checkout_field' ) );
add_action( 'woocommerce_after_checkout_validation', array( 'Nakama_Sales_Carts', 'validate_checkout' ), 20, 2 );
add_action( 'woocommerce_checkout_create_order', array( 'Nakama_Sales_Carts', 'mark_order' ), 5 );
add_action( 'woocommerce_checkout_order_processed', array( 'Nakama_Sales_Carts', 'link_order' ), 5, 3 );
add_action( 'woocommerce_store_api_checkout_update_order_meta', array( 'Nakama_Sales_Carts', 'guard_store_api_checkout' ) );
add_filter( 'woocommerce_persistent_cart_enabled', array( 'Nakama_Sales_Carts', 'keep_personal_cart' ) );
add_action( 'woocommerce_cart_emptied', array( 'Nakama_Sales_Carts', 'reset_session' ), 20 );
add_filter( 'woocommerce_update_cart_validation', array( 'Nakama_Sales_Carts', 'guard_cart_update' ) );
