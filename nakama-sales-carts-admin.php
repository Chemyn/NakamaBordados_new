<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Nakama_Sales_Carts_Admin {
    const PAGE = 'nakama-sales-carts';
    const CAPABILITY = 'edit_shop_orders';
    private static $error = '';

    public static function menu() {
        if ( ! function_exists( 'wc_get_order' ) ) {
            return;
        }
        $hook = add_submenu_page( 'woocommerce', 'Carritos de venta', 'Carritos de venta',
            self::CAPABILITY, self::PAGE, array( __CLASS__, 'render' ) );
        if ( $hook ) {
            add_action( 'load-' . $hook, array( __CLASS__, 'submit' ) );
        }
    }

    private static function admin_url( $args = array() ) {
        return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
    }

    public static function order_action( $order ) {
        if ( current_user_can( self::CAPABILITY ) && $order instanceof WC_Order && $order->get_customer_id() ) {
            printf( '<p><a class="button" href="%s">Preparar carrito de venta</a></p>',
                esc_url( self::admin_url( array( 'order' => $order->get_id() ) ) ) );
        }
    }

    public static function assets() {
        if ( ! isset( $_GET['page'] ) || self::PAGE !== $_GET['page'] ) {
            return;
        }
        wp_enqueue_style( 'woocommerce_admin_styles' );
        wp_enqueue_script( 'wc-enhanced-select' );
        wp_add_inline_script( 'wc-enhanced-select', <<<'JS'
jQuery(function ($) {
    const rows = document.querySelector('#nk-sale-products');
    const template = document.querySelector('#nk-sale-product-template');
    document.querySelector('#nk-sale-add-product')?.addEventListener('click', () => {
        rows.append(template.content.cloneNode(true));
        $(document.body).trigger('wc-enhanced-select-init');
    });
    rows?.addEventListener('click', event => {
        if (event.target.matches('[data-remove-product]')) {
            event.target.closest('tr').remove();
        }
    });
    document.querySelector('.nk-sales-links')?.addEventListener('click', async event => {
        const button = event.target.closest('[data-copy-link]');
        if (!button) return;
        const input = button.parentElement.querySelector('input');
        input.select();
        try {
            await navigator.clipboard.writeText(input.value);
            button.textContent = 'Copiado';
        } catch {
            button.textContent = 'Enlace seleccionado';
        }
    });
});
JS
        );
    }

    private static function import( $order ) {
        $items = array( 'products' => array(), 'folios' => array() );
        if ( ! Nakama_Sales_Carts::copyable_order( $order ) ) {
            return $items;
        }
        if ( nakama_is_quote_request( $order ) ) {
            $items['folios'][] = $order->get_meta( '_nakama_quote_folio' );
            return $items;
        }
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            if ( $item->get_meta( '_nakama_quote_source_order' ) ) {
                $items['folios'][] = (string) $item->get_meta( 'Folio' );
                continue;
            }
            $id = $item->get_variation_id() ?: $item->get_product_id();
            if ( $id ) {
                $items['products'][$id] = ( $items['products'][$id] ?? 0 ) + $item->get_quantity();
            }
        }
        return $items;
    }

    private static function form_products( $payload ) {
        $products = array();
        foreach ( (array) ( $payload['product'] ?? array() ) as $index => $value ) {
            $id = absint( $value );
            if ( ! $id ) {
                continue;
            }
            $qty = (int) ( $payload['quantity'][$index] ?? 0 );
            if ( $qty <= 0 ) {
                throw new RuntimeException( 'Indica una cantidad válida para cada producto.' );
            }
            $products[$id] = ( $products[$id] ?? 0 ) + $qty;
        }
        return $products;
    }

    private static function find_quotes( $customer_id, $folios, $source ) {
        if ( ! $folios ) {
            return array( array(), array() );
        }
        $orders = wc_get_orders( array( 'customer_id' => $customer_id, 'limit' => -1 ) );
        $quotes = array();
        $restore = array();
        foreach ( $folios as $folio ) {
            if ( ! preg_match( '/^NK-[0-9]{1,10}$/D', $folio ) ) {
                throw new RuntimeException( 'Escribe folios NK válidos, separados por comas.' );
            }
            $found = null;
            foreach ( $orders as $order ) {
                if ( (int) $order->get_customer_id() !== $customer_id ) {
                    continue;
                }
                if ( $folio === $order->get_meta( '_nakama_quote_folio' ) && nakama_quote_payment_eligibility( $order )['eligible'] ) {
                    $found = $order;
                    break;
                }
                if ( $folio === $order->get_meta( '_nakama_quote_folio_ref' )
                    && self::can_restore( $order, $source, $orders ) ) {
                    $found = $order;
                    $restore[] = array( $order, $folio );
                    break;
                }
            }
            if ( ! $found ) {
                throw new RuntimeException( sprintf( 'La cotización %s no está disponible para este cliente.', $folio ) );
            }
            $quotes[] = (int) $found->get_id();
        }
        return array( $quotes, $restore );
    }

    private static function can_restore( $quote, $source, $orders ) {
        if ( ! $source || ! $source->has_status( 'cancelled' ) || $source->get_date_paid()
            || ! $quote->has_status( 'cancelled' ) || $quote->get_date_paid()
            || (float) $quote->get_total() <= 0 || ! in_array( $quote->get_currency(), array( 'MXN', 'USD' ), true ) ) {
            return false;
        }
        $source_contains_quote = false;
        foreach ( $orders as $order ) {
            foreach ( $order->get_items( 'line_item' ) as $item ) {
                if ( (int) $item->get_meta( '_nakama_quote_source_order' ) === $quote->get_id() ) {
                    if ( ! $order->has_status( 'cancelled' ) || $order->get_date_paid() ) {
                        return false;
                    }
                    $source_contains_quote = $source_contains_quote || $order->get_id() === $source->get_id();
                }
            }
        }
        return $source_contains_quote;
    }

    private static function create( $payload ) {
        $request_id = sanitize_key( $payload['request_id'] ?? '' );
        if ( ! preg_match( '/^[a-f0-9-]{36}$/D', $request_id ) ) {
            throw new RuntimeException( 'Recarga la página e inténtalo de nuevo.' );
        }
        Nakama_Sales_Carts::lock( 'request-' . $request_id );
        $existing = get_page_by_path( $request_id, OBJECT, Nakama_Sales_Carts::POST_TYPE );
        if ( $existing && Nakama_Sales_Carts::record( $existing->ID ) ) {
            return $existing->ID;
        }

        $customer_id = absint( $payload['customer_id'] ?? 0 );
        $source_id = absint( $payload['source_id'] ?? 0 );
        $source = $source_id ? wc_get_order( $source_id ) : false;
        if ( ! $customer_id || ! get_userdata( $customer_id ) ) {
            throw new RuntimeException( 'Selecciona una cuenta de cliente de Nakama.' );
        }
        if ( $source_id && ( ! Nakama_Sales_Carts::copyable_order( $source ) || (int) $source->get_customer_id() !== $customer_id ) ) {
            throw new RuntimeException( 'El pedido de origen debe pertenecer al cliente. Cancela primero el pedido pendiente si vas a reemplazarlo.' );
        }
        $products = self::form_products( $payload );
        foreach ( $products as $id => $qty ) {
            $product = wc_get_product( $id );
            if ( ! $product || ! $product->is_type( array( 'simple', 'variation' ) ) || ! $product->is_purchasable()
                || ! $product->is_in_stock() || ! $product->has_enough_stock( $qty )
                || $id === (int) get_option( 'nakama_quote_product_id' ) ) {
                throw new RuntimeException( 'Selecciona productos o variantes disponibles. Usa el folio para las cotizaciones.' );
            }
        }
        $folios = preg_split( '/[\s,]+/', strtoupper( sanitize_text_field( $payload['folios'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
        $folios = array_unique( array_map( static function ( $folio ) { return ltrim( $folio, '#' ); }, $folios ) );
        list( $quotes, $restore ) = self::find_quotes( $customer_id, $folios, $source );
        if ( ! $products && ! $quotes ) {
            throw new RuntimeException( 'Agrega al menos un producto o una cotización.' );
        }
        sort( $quotes, SORT_NUMERIC );
        foreach ( $quotes as $quote_id ) {
            Nakama_Sales_Carts::lock( 'quote-' . $quote_id );
        }
        // Re-read after locking, before reopening quotes from a cancelled checkout.
        list( $confirmed_quotes, $restore ) = self::find_quotes( $customer_id, $folios, $source_id ? wc_get_order( $source_id ) : false );
        sort( $confirmed_quotes, SORT_NUMERIC );
        if ( $quotes !== $confirmed_quotes ) {
            throw new RuntimeException( 'Una cotización cambió mientras se preparaba el carrito. Revisa los folios e inténtalo de nuevo.' );
        }
        $id = wp_insert_post( array(
            'post_type' => Nakama_Sales_Carts::POST_TYPE,
            'post_status' => 'private',
            'post_name' => $request_id,
            'post_title' => 'Carrito de venta',
            'meta_input' => array( Nakama_Sales_Carts::META => array(
                'customer' => $customer_id, 'origin' => $source_id, 'products' => $products,
                'quotes' => $quotes, 'expires' => time() + Nakama_Sales_Carts::LIFETIME,
            ) ),
        ), true );
        if ( is_wp_error( $id ) || ! $id ) {
            throw new RuntimeException( 'No pudimos guardar el carrito.' );
        }
        try {
            foreach ( $restore as list( $quote, $folio ) ) {
                $quote->update_meta_data( '_nakama_quote_folio', $folio );
                $quote->delete_meta_data( '_nakama_quote_folio_ref' );
                $quote->set_order_key( wc_generate_order_key() );
                $quote->set_status( 'pending' );
                $quote->save();
                $quote->add_order_note( sprintf( 'Cotización recuperada para el carrito de venta #%d después de cancelar el pedido de pago #%d.', $id, $source_id ) );
            }
        } catch ( Throwable $error ) {
            self::revoke( $id );
            throw new RuntimeException( 'No pudimos recuperar una cotización. Revisa el pedido cancelado.' );
        }
        return $id;
    }

    private static function revoke( $id ) {
        $record = Nakama_Sales_Carts::record( $id );
        if ( $record && empty( $record['revoked'] ) ) {
            $record['revoked'] = time();
            update_post_meta( $id, Nakama_Sales_Carts::META, $record );
        }
    }

    public static function submit() {
        if ( ! isset( $_POST['nk_sales_action'] ) ) {
            return;
        }
        if ( ! current_user_can( self::CAPABILITY ) ) {
            wp_die( 'No tienes permisos para administrar carritos de venta.' );
        }
        check_admin_referer( 'nakama_sales_carts' );
        $payload = wp_unslash( $_POST );
        try {
            if ( 'revoke' === $payload['nk_sales_action'] ) {
                $id = absint( $payload['link_id'] ?? 0 );
                Nakama_Sales_Carts::lock( $id );
                self::revoke( $id );
                $next = self::admin_url();
            } else {
                $next = self::admin_url( array( 'created' => self::create( $payload ) ) );
            }
            wp_safe_redirect( $next );
            exit;
        } catch ( RuntimeException $error ) {
            self::$error = $error->getMessage();
        }
    }

    private static function product_row( $id = 0, $qty = 1 ) {
        $product = $id ? wc_get_product( $id ) : false;
        ?>
        <tr>
            <td>
                <select class="wc-product-search" name="product[]" data-action="woocommerce_json_search_products_and_variations"
                    data-placeholder="Busca por nombre o SKU" aria-label="Producto o variante" style="width:100%">
                    <?php if ( $id ) : ?>
                        <option selected value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $product ? $product->get_formatted_name() : 'Producto #' . $id ); ?></option>
                    <?php endif; ?>
                </select>
            </td>
            <td><input type="number" name="quantity[]" min="1" class="small-text" aria-label="Cantidad" value="<?php echo esc_attr( $qty ); ?>"></td>
            <td><button type="button" class="button" data-remove-product>Quitar</button></td>
        </tr>
        <?php
    }

    public static function render() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return;
        }
        $source_id = absint( $_GET['order'] ?? $_POST['source_id'] ?? 0 );
        $source = $source_id ? wc_get_order( $source_id ) : false;
        $submitted = 'create' === ( $_POST['nk_sales_action'] ?? '' );
        $customer_id = $submitted ? absint( $_POST['customer_id'] ?? 0 ) : ( $source ? $source->get_customer_id() : 0 );
        $customer = $customer_id ? get_userdata( $customer_id ) : false;
        $items = self::import( $source );
        $folios = $submitted ? sanitize_text_field( wp_unslash( $_POST['folios'] ?? '' ) ) : implode( ', ', $items['folios'] );
        $rows = $items['products'];
        if ( $submitted ) {
            $rows = array();
            foreach ( (array) ( $_POST['product'] ?? array() ) as $index => $value ) {
                if ( absint( $value ) ) {
                    $rows[absint( $value )] = max( 1, (int) ( $_POST['quantity'][$index] ?? 1 ) );
                }
            }
        }
        ?>
        <div class="wrap">
            <h1>Carritos de venta</h1>
            <p>Prepara una compra para una cuenta de Nakama. El enlace dura siete días y abre el checkout de la tienda.</p>
            <?php if ( self::$error ) : ?>
                <div class="notice notice-error"><p><?php echo esc_html( self::$error ); ?></p></div>
            <?php endif; ?>
            <form method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
                <label for="nk-sale-source">ID interno del pedido de origen</label>
                <input type="number" name="order" id="nk-sale-source" min="1" class="small-text" value="<?php echo esc_attr( $source_id ?: '' ); ?>">
                <button class="button">Cargar pedido</button>
                <?php if ( $source_id ) : ?><a class="button" href="<?php echo esc_url( self::admin_url() ); ?>">Empezar desde cero</a><?php endif; ?>
            </form>
            <?php if ( $source_id && ! Nakama_Sales_Carts::copyable_order( $source ) ) : ?>
                <div class="notice notice-warning inline"><p>El pedido no se puede copiar. Si está pendiente de pago, cancélalo en WooCommerce antes de reemplazarlo.</p></div>
            <?php else : ?>
                <form method="post">
                    <?php wp_nonce_field( 'nakama_sales_carts' ); ?>
                    <input type="hidden" name="nk_sales_action" value="create">
                    <input type="hidden" name="request_id" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
                    <input type="hidden" name="source_id" value="<?php echo esc_attr( $source_id ); ?>">
                    <p>
                        <label for="nk-sale-customer"><strong>Cliente</strong></label><br>
                        <select id="nk-sale-customer" class="wc-customer-search" name="customer_id" style="width: min(100%, 360px)" required data-placeholder="Busca por nombre o correo">
                            <?php if ( $customer ) : ?>
                                <option selected value="<?php echo esc_attr( $customer_id ); ?>"><?php echo esc_html( $customer->display_name . ' (#' . $customer_id . ')'); ?></option>
                            <?php endif; ?>
                        </select>
                    </p>
                    <table class="widefat" style="max-width: 820px">
                        <thead><tr><th>Producto o variante</th><th style="width:100px">Cantidad</th><th style="width:85px">Acción</th></tr></thead>
                        <tbody id="nk-sale-products">
                            <?php foreach ( $rows ?: array( 0 => 1 ) as $product_id => $qty ) { self::product_row( $product_id, $qty ); } ?>
                        </tbody>
                    </table>
                    <template id="nk-sale-product-template"><?php self::product_row(); ?></template>
                    <p><button class="button" id="nk-sale-add-product" type="button">Agregar producto</button></p>
                    <p>
                        <label for="nk-sale-folios"><strong>Cotizaciones del cliente</strong></label><br>
                        <input id="nk-sale-folios" name="folios" class="regular-text" type="text" value="<?php echo esc_attr( $folios ); ?>" placeholder="NK-176, NK-177">
                        <span class="description">Escribe los folios separados por comas.</span>
                    </p>
                    <p><button class="button button-primary">Generar enlace</button></p>
                </form>
            <?php endif; ?>
            <?php self::links(); ?>
        </div>
        <?php
    }

    private static function links() {
        $created = absint( $_GET['created'] ?? 0 );
        $page = max( 1, absint( $_GET['sales_page'] ?? 1 ) );
        $links = new WP_Query( array( 'post_type' => Nakama_Sales_Carts::POST_TYPE, 'post_status' => 'private',
            'posts_per_page' => 30, 'paged' => $page, 'fields' => 'ids' ) );
        $ids = $links->posts;
        ?>
        <div class="nk-sales-links">
            <h2>Enlaces recientes</h2>
            <?php if ( $created && in_array( $created, $ids, true ) ) : ?>
                <div class="notice notice-success inline"><p>Enlace generado. Cópialo para compartirlo con el cliente.</p></div>
            <?php endif; ?>
            <table class="widefat striped">
                <thead><tr><th scope="col">Carrito</th><th scope="col">Cliente</th><th scope="col">Vigencia</th><th scope="col">Estado</th><th scope="col">Enlace</th><th scope="col">Acción</th></tr></thead>
                <tbody>
                <?php foreach ( $ids as $id ) :
                    $record = Nakama_Sales_Carts::record( $id );
                    if ( ! $record ) {
                        continue;
                    }
                    $customer_id = (int) $record['customer'];
                    $customer = get_userdata( $customer_id );
                    $active = Nakama_Sales_Carts::available( $record, $customer_id );
                    $order_id = (int) get_post_meta( $id, '_nakama_sale_cart_order', true );
                    $order = $order_id ? wc_get_order( $order_id ) : false;
                    $status = ! empty( $record['revoked'] ) ? 'Revocado' : ( $active ? 'Disponible' : 'Vencido' );
                    ?>
                    <tr>
                        <td>#<?php echo esc_html( $id ); ?></td>
                        <td><?php echo esc_html( $customer ? $customer->display_name : '#' . $customer_id ); ?></td>
                        <td><?php echo esc_html( wp_date( 'd/m/Y H:i', $record['expires'] ) ); ?></td>
                        <td>
                            <?php echo esc_html( $status ); ?>
                            <?php if ( $order ) : ?>
                                <br><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">
                                    <?php echo esc_html( 'Pedido #' . $order->get_order_number() . ' · ' . wc_get_order_status_name( $order->get_status() ) ); ?>
                                </a>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ( $active && ( ! $order || $order->needs_payment() ) ) : ?>
                                <input readonly class="regular-text" aria-label="Enlace del carrito #<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( Nakama_Sales_Carts::url( $id ) ); ?>">
                                <button type="button" class="button" data-copy-link>Copiar enlace</button>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ( $active ) : ?>
                                <form method="post" action="<?php echo esc_url( self::admin_url() ); ?>">
                                    <?php wp_nonce_field( 'nakama_sales_carts' ); ?>
                                    <input type="hidden" name="nk_sales_action" value="revoke">
                                    <input type="hidden" name="link_id" value="<?php echo esc_attr( $id ); ?>">
                                    <button type="submit" class="button">Revocar enlace</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ( ! $ids ) : ?><tr><td colspan="6">Todavía no hay carritos de venta.</td></tr><?php endif; ?>
                </tbody>
            </table>
            <?php if ( $links->max_num_pages > 1 ) : ?>
                <div class="tablenav bottom">
                    <?php echo wp_kses_post( paginate_links( array(
                        'base' => str_replace( '999999999', '%#%', self::admin_url( array( 'sales_page' => 999999999 ) ) ),
                        'current' => $page, 'total' => $links->max_num_pages,
                    ) ) ); ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}

add_action( 'admin_menu', array( 'Nakama_Sales_Carts_Admin', 'menu' ), 99 );
add_action( 'admin_enqueue_scripts', array( 'Nakama_Sales_Carts_Admin', 'assets' ) );
add_action( 'woocommerce_admin_order_data_after_order_details', array( 'Nakama_Sales_Carts_Admin', 'order_action' ) );
