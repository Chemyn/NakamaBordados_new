<?php
/**
 * Solicitud de reseñas: unos días después de que un pedido pasa a Completado,
 * envía al cliente un correo con un enlace por producto para calificarlo
 * (con fotos) en la ficha del frontend.
 *
 * Ajustes en WooCommerce → Ajustes → Productos → Solicitud de reseñas.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const NAKAMA_REVIEW_REQUEST_HOOK      = 'nakama_review_request_send';
const NAKAMA_REVIEW_REQUEST_SCHEDULED = '_nakama_review_request_scheduled';
const NAKAMA_REVIEW_REQUEST_SENT      = '_nakama_review_request_sent';

function nakama_review_request_enabled() {
    return 'no' !== get_option( 'nakama_review_request_enabled', 'yes' );
}

function nakama_review_request_delay_days() {
    $days = (int) get_option( 'nakama_review_request_delay_days', 7 );
    return $days >= 1 && $days <= 60 ? $days : 7;
}

function nakama_review_request_coupon() {
    return strtoupper( trim( (string) get_option( 'nakama_review_request_coupon', '' ) ) );
}

/** Programa el correo una sola vez por pedido. */
function nakama_review_request_schedule( $order_id ) {
    $order = wc_get_order( $order_id );
    if ( ! $order || ! nakama_review_request_enabled() || $order->get_meta( NAKAMA_REVIEW_REQUEST_SCHEDULED ) ) {
        return false;
    }

    $timestamp = time() + nakama_review_request_delay_days() * DAY_IN_SECONDS;
    $args      = array( (int) $order_id );
    if ( function_exists( 'as_schedule_single_action' ) ) {
        as_schedule_single_action( $timestamp, NAKAMA_REVIEW_REQUEST_HOOK, $args, 'nakama-reviews', true );
    } else {
        wp_schedule_single_event( $timestamp, NAKAMA_REVIEW_REQUEST_HOOK, $args );
    }

    $order->update_meta_data( NAKAMA_REVIEW_REQUEST_SCHEDULED, (string) $timestamp );
    $order->save();
    return true;
}
add_action( 'woocommerce_order_status_completed', 'nakama_review_request_schedule' );

/** URL de la ficha con el formulario de reseña abierto. */
function nakama_review_request_product_url( $slug ) {
    if ( preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
        return home_url( '/producto/' . $slug . '/?resena=1' );
    }
    return home_url( '/product/?id=' . rawurlencode( $slug ) . '&resena=1' );
}

/**
 * Productos del pedido que se pueden reseñar (padre de cada variación, sin
 * repetir y sin tarjetas de regalo).
 *
 * @return array<int, array{name: string, url: string}>
 */
function nakama_review_request_products( $order ) {
    $products = array();
    foreach ( $order->get_items( 'line_item' ) as $item ) {
        $product = $item->get_product();
        if ( ! $product ) {
            continue;
        }
        $parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
        $parent    = $parent_id === $product->get_id() ? $product : wc_get_product( $parent_id );
        if ( ! $parent || isset( $products[ $parent_id ] ) || 'yes' === $parent->get_meta( '_nakama_gift_card' ) ) {
            continue;
        }
        $products[ $parent_id ] = array(
            'name' => $parent->get_name(),
            'url'  => nakama_review_request_product_url( $parent->get_slug() ),
        );
    }
    return array_values( $products );
}

function nakama_review_request_body( $first_name, array $products, $coupon ) {
    $greeting = '' !== $first_name ? sprintf( 'Hola %s,', esc_html( $first_name ) ) : 'Hola,';
    $html     = '<p>' . $greeting . '</p>';
    $html    .= '<p>Gracias por tu pedido en Nakama Bordados. ¿Qué te pareció? Tu opinión ayuda a otros fans a elegir su talla y su diseño.</p>';
    $html    .= '<p>Califica tus prendas en un minuto, y si puedes, sube una foto usándolas:</p><ul>';
    foreach ( $products as $product ) {
        $html .= sprintf(
            '<li style="margin-bottom:8px"><a href="%s" style="font-weight:bold">Calificar %s</a></li>',
            esc_url( $product['url'] ),
            esc_html( $product['name'] )
        );
    }
    $html .= '</ul>';
    if ( '' !== $coupon ) {
        $html .= sprintf(
            '<p>Como agradecimiento, usa el código <strong>%s</strong> en tu próxima compra.</p>',
            esc_html( $coupon )
        );
    }
    $html .= '<p>Si tienes algún problema con tu pedido, responde este correo y te ayudamos.</p>';
    return $html;
}

/** Envía el correo (idempotente). Devuelve true si se envió. */
function nakama_review_request_send( $order_id ) {
    $order = wc_get_order( $order_id );
    if ( ! $order || $order->get_meta( NAKAMA_REVIEW_REQUEST_SENT ) || 'completed' !== $order->get_status() ) {
        return false;
    }

    $email    = (string) $order->get_billing_email();
    $products = nakama_review_request_products( $order );
    if ( '' === $email || ! $products ) {
        return false;
    }

    $subject = '¿Qué te pareció tu pedido de Nakama Bordados?';
    $body    = nakama_review_request_body( (string) $order->get_billing_first_name(), $products, nakama_review_request_coupon() );
    $mailer  = WC()->mailer();
    $message = $mailer->wrap_message( 'Cuéntanos qué te pareció', $body );

    if ( ! $mailer->send( $email, $subject, $message ) ) {
        return false;
    }

    $order->update_meta_data( NAKAMA_REVIEW_REQUEST_SENT, (string) time() );
    $order->add_order_note( 'Se envió al cliente la solicitud de reseña.' );
    $order->save();
    return true;
}
add_action( NAKAMA_REVIEW_REQUEST_HOOK, 'nakama_review_request_send' );

/** Ajustes en WooCommerce → Ajustes → Productos. */
function nakama_review_request_settings_section( $sections ) {
    $sections['nakama_reviews'] = 'Solicitud de reseñas';
    return $sections;
}
add_filter( 'woocommerce_get_sections_products', 'nakama_review_request_settings_section' );

function nakama_review_request_settings( $settings, $current_section ) {
    if ( 'nakama_reviews' !== $current_section ) {
        return $settings;
    }
    return array(
        array(
            'title' => 'Solicitud de reseñas',
            'type'  => 'title',
            'desc'  => 'Correo que invita al cliente a calificar sus prendas (con fotos) después de que su pedido pasa a Completado.',
            'id'    => 'nakama_review_request_options',
        ),
        array(
            'title'   => 'Enviar solicitud',
            'id'      => 'nakama_review_request_enabled',
            'type'    => 'checkbox',
            'default' => 'yes',
        ),
        array(
            'title'             => 'Días después de completar',
            'id'                => 'nakama_review_request_delay_days',
            'type'              => 'number',
            'default'           => '7',
            'custom_attributes' => array( 'min' => 1, 'max' => 60 ),
        ),
        array(
            'title'    => 'Cupón de agradecimiento',
            'id'       => 'nakama_review_request_coupon',
            'type'     => 'text',
            'default'  => '',
            'desc_tip' => 'Opcional. Código de un cupón que ya exista en WooCommerce; se menciona en el correo.',
        ),
        array(
            'type' => 'sectionend',
            'id'   => 'nakama_review_request_options',
        ),
    );
}
add_filter( 'woocommerce_get_settings_products', 'nakama_review_request_settings', 10, 2 );
