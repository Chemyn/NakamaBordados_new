<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Nakama_Checkout_Restock {
    private const META = '_nakama_restock_notice_accepted_at';
    private const FIELD = 'nakama_restock_receipt';
    private const ACTION = 'nakama_restock_accept';
    private const VERSION = '1';
    private const ASSET_VERSION = '1.0.1';
    private const STYLE_ATTRIBUTES = array( 'pa_estilo', 'estilo', 'pa_style', 'style' );

    public static function init() {
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
        add_action( 'woocommerce_checkout_before_order_review', array( __CLASS__, 'render' ) );
        add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'refresh_context' ) );
        add_action( 'wc_ajax_' . self::ACTION, array( __CLASS__, 'accept' ) );
        add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate' ), 10, 2 );
        add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_order' ) );
        add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'show_order' ) );
    }

    public static function enqueue() {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url() ) {
            return;
        }
        $handle = 'nakama-checkout-restock';
        wp_enqueue_style( $handle, plugins_url( 'nakama-checkout-restock.css', __FILE__ ), array(), self::ASSET_VERSION );
        wp_enqueue_script( $handle, plugins_url( 'nakama-checkout-restock.js', __FILE__ ), array( 'wc-checkout' ), self::ASSET_VERSION, true );
    }

    private static function is_affected_style( $style ) {
        return is_string( $style ) && 1 === preg_match( '/\b(?:hoodies?|sudaderas?)\b/iu', $style );
    }

    private static function product_is_affected( $product, $selection = array() ) {
        if ( ! $product ) {
            return false;
        }
        foreach ( self::STYLE_ATTRIBUTES as $attribute ) {
            $style = $selection[ 'attribute_' . $attribute ] ?? '';
            if ( is_string( $style ) && '' !== trim( $style ) ) {
                return self::is_affected_style( $style );
            }
        }
        foreach ( self::STYLE_ATTRIBUTES as $attribute ) {
            $style = $product->get_attribute( $attribute );
            if ( '' !== trim( $style ) ) {
                // Un padre puede ofrecer varios estilos. Solo basta ese dato
                // si todos sus estilos requieren el aviso.
                $styles = explode( '|', $style );
                return count( $styles ) === count( array_filter( $styles, array( __CLASS__, 'is_affected_style' ) ) );
            }
        }
        $parent = $product->get_parent_id();
        return $parent ? self::product_is_affected( wc_get_product( $parent ) ) : self::is_affected_style( $product->get_name() );
    }

    private static function quote_is_affected( $order ) {
        if ( ! $order ) {
            return false;
        }
        $models = $order->get_meta( '_nakama_quote_garment_models' );
        if ( is_array( $models ) ) {
            return (bool) array_filter( $models, array( __CLASS__, 'is_affected_style' ) );
        }
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            if ( self::product_is_affected( $item->get_product() ) ) {
                return true;
            }
        }
        foreach ( $order->get_items( 'fee' ) as $fee ) {
            if ( preg_match( '/Prendas Textiles \(([^,()]+),/u', $fee->get_name(), $match )
                && self::is_affected_style( $match[1] ) ) {
                return true;
            }
        }
        return false;
    }

    private static function cart_token() {
        $woocommerce = WC();
        if ( ! $woocommerce->session || ! $woocommerce->cart ) {
            return '';
        }
        $affected = array();
        foreach ( $woocommerce->cart->get_cart() as $key => $item ) {
            $quote_id = (int) ( $item['nakama_quote_order_id'] ?? 0 );
            $needs_notice = $quote_id
                ? self::quote_is_affected( wc_get_order( $quote_id ) )
                : self::product_is_affected( $item['data'] ?? null, $item['variation'] ?? array() );
            if ( $needs_notice ) {
                $affected[ $key ] = (int) $item['quantity'];
            }
        }
        if ( ! $affected ) {
            return '';
        }
        ksort( $affected );
        return hash_hmac( 'sha256', wp_json_encode( array( self::VERSION, $woocommerce->session->get_customer_id(), $affected ) ), wp_salt( 'nonce' ) );
    }

    private static function context() {
        return '<span id="nk-restock-context" hidden data-cart="' . esc_attr( self::cart_token() ) . '"></span>';
    }

    public static function refresh_context( $fragments ) {
        $fragments['#nk-restock-context'] = self::context();
        return $fragments;
    }

    public static function render() {
        echo self::context(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- context() escapes the cart token.
        ?>
        <div id="nk-restock-notice" class="nk-restock-notice"
            data-endpoint="<?php echo esc_url( WC_AJAX::get_endpoint( self::ACTION ) ); ?>"
            data-nonce="<?php echo esc_attr( wp_create_nonce( self::ACTION ) ); ?>">
            <input type="hidden" name="<?php echo esc_attr( self::FIELD ); ?>" value="">
            <button type="button" class="nk-restock-reopen" hidden>Ver aviso de resurtido</button>
            <dialog class="nk-restock-dialog" aria-labelledby="nk-restock-title" aria-describedby="nk-restock-copy">
                <h2 id="nk-restock-title" tabindex="-1"><span aria-hidden="true">📢</span> Aviso importante</h2>
                <div id="nk-restock-copy">
                    <p>Algunas de nuestras hoodies y sudaderas se están agotando y nuestro proveedor aún no nos confirma fecha de resurtido.</p>
                    <p>Por lo tanto, si tu pedido es para una fecha específica, es recomendable elegir otra prenda que no sea hoodie ni sudadera.</p>
                    <p>Si te interesa alguna de estas prendas y no tienes prisa, realiza tu pedido y se fabricará una vez que tengamos el resurtido de las prendas. También puedes escribirnos para elegir otra opción, como otro color de prenda en Hoodie y Sudadera. 😊</p>
                    <p>¡Gracias por tu comprensión! 💛</p>
                </div>
                <p class="nk-restock-error" role="alert" hidden></p>
                <div class="nk-restock-actions">
                    <button type="button" class="nk-restock-accept">Entiendo, continuar con mi pedido</button>
                    <button type="button" class="nk-restock-change">Cambiar prendas</button>
                </div>
            </dialog>
        </div>
        <?php
    }

    private static function receipt( $token, $time ) {
        $signature = hash_hmac( 'sha256', 'restock:' . $token . ':' . $time, wp_salt( 'nonce' ) );
        return $time . '.' . $signature;
    }

    private static function posted_string( $field ) {
        return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';
    }

    public static function accept() {
        if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => 'Actualiza el checkout para volver a ver el aviso.' ), 403 );
        }
        $token = self::cart_token();
        if ( '' === $token || ! hash_equals( $token, self::posted_string( 'cart' ) ) ) {
            wp_send_json_error( array( 'message' => 'El carrito cambió. Actualizamos el aviso para que puedas revisarlo.' ), 409 );
        }
        wp_send_json_success( array( 'receipt' => self::receipt( $token, time() ) ) );
    }

    private static function accepted_at( $token ) {
        $receipt = self::posted_string( self::FIELD );
        if ( '' === $token || ! preg_match( '/^(\d{1,12})\.[a-f0-9]{64}$/D', $receipt, $match ) ) {
            return 0;
        }
        $time = (int) $match[1];
        return hash_equals( self::receipt( $token, $time ), $receipt ) ? $time : 0;
    }

    public static function validate( $data, $errors ) {
        $token = self::cart_token();
        if ( '' !== $token && ! self::accepted_at( $token ) ) {
            $errors->add( 'nakama_restock_required', 'Acepta el aviso de resurtido para continuar con tu pedido.', array( 'id' => self::FIELD ) );
        }
    }

    public static function save_order( $order ) {
        $time = self::accepted_at( self::cart_token() );
        if ( $time ) {
            $order->update_meta_data( self::META, $time );
        } else {
            $order->delete_meta_data( self::META );
        }
    }

    public static function show_order( $order ) {
        $time = (int) $order->get_meta( self::META );
        if ( $time ) {
            $formatted = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
            echo '<p><strong>Aviso de resurtido aceptado</strong><br>' . esc_html( $formatted ) . '</p>';
        }
    }
}

Nakama_Checkout_Restock::init();
