<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Nakama_Checkout_Restock {
    private const META = '_nakama_restock_notice_accepted_at';
    private const FIELD = 'nakama_restock_accept';
    private const ASSET_VERSION = '1.1.0';
    private const STYLE_ATTRIBUTES = array( 'pa_estilo', 'estilo', 'pa_style', 'style' );

    public static function init() {
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
        add_action( 'woocommerce_checkout_after_terms_and_conditions', array( __CLASS__, 'render' ) );
        add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate' ), 10, 2 );
        add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_order' ) );
        add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'show_order' ) );
    }

    public static function enqueue() {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url() ) {
            return;
        }
        wp_enqueue_style( 'nakama-checkout-restock', plugins_url( 'nakama-checkout-restock.css', __FILE__ ), array(), self::ASSET_VERSION );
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

    private static function cart_needs_notice() {
        $woocommerce = WC();
        if ( ! $woocommerce->cart ) {
            return false;
        }
        foreach ( $woocommerce->cart->get_cart() as $item ) {
            $quote_id = (int) ( $item['nakama_quote_order_id'] ?? 0 );
            $needs_notice = $quote_id
                ? self::quote_is_affected( wc_get_order( $quote_id ) )
                : self::product_is_affected( $item['data'] ?? null, $item['variation'] ?? array() );
            if ( $needs_notice ) {
                return true;
            }
        }
        return false;
    }

    private static function is_checked() {
        // Al actualizar el checkout, WooCommerce reenvía el formulario completo en post_data.
        $posted = isset( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ? wp_unslash( $_POST['post_data'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        parse_str( $posted, $form );
        return '1' === ( $form[ self::FIELD ] ?? '' );
    }

    private static function accepted() {
        return isset( $_POST[ self::FIELD ] ) && '1' === wp_unslash( $_POST[ self::FIELD ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
    }

    public static function render() {
        if ( ! self::cart_needs_notice() ) {
            return;
        }
        ?>
        <p class="form-row validate-required nk-restock-terms" id="nakama_restock_accept_field">
            <label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
                <input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox"
                    name="<?php echo esc_attr( self::FIELD ); ?>" id="<?php echo esc_attr( self::FIELD ); ?>" value="1"
                    aria-describedby="nk-restock-detail"<?php echo self::is_checked() ? ' checked' : ''; ?>>
                <span class="nk-restock-summary">Acepto que mi pedido con hoodies o sudaderas puede esperar a su resurtido.</span>&nbsp;<abbr class="required" title="obligatorio">*</abbr>
            </label>
            <span id="nk-restock-detail" class="nk-restock-detail" role="tooltip">
                <strong class="nk-restock-title"><span aria-hidden="true">📢</span> Aviso importante</strong>
                <span class="nk-restock-copy">Algunas de nuestras hoodies y sudaderas se están agotando y nuestro proveedor aún no nos confirma fecha de resurtido.</span>
                <span class="nk-restock-copy">Por lo tanto, si tu pedido es para una fecha específica, es recomendable elegir otra prenda que no sea hoodie ni sudadera.</span>
                <span class="nk-restock-copy">Si te interesa alguna de estas prendas y no tienes prisa, realiza tu pedido y se fabricará una vez que tengamos el resurtido de las prendas. También puedes escribirnos para elegir otra opción, como otro color de prenda en Hoodie y Sudadera. 😊</span>
                <span class="nk-restock-copy">¡Gracias por tu comprensión! 💛</span>
            </span>
        </p>
        <?php
    }

    public static function validate( $data, $errors ) {
        if ( self::cart_needs_notice() && ! self::accepted() ) {
            $errors->add( 'nakama_restock_required', 'Acepta el aviso de resurtido de hoodies y sudaderas para continuar con tu pedido.', array( 'id' => self::FIELD ) );
        }
    }

    public static function save_order( $order ) {
        if ( self::cart_needs_notice() && self::accepted() ) {
            $order->update_meta_data( self::META, time() );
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
