<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Preserve the customer's marketing choice for later payment callbacks. */
function nakama_meta_capture_checkout_consent( $order ) {
    if ( ! $order instanceof WC_Order ) {
        return;
    }

    if ( 'accepted' === ( $_COOKIE['nakama_marketing_consent'] ?? '' ) ) {
        $tracking = array();
        foreach ( array( 'fbp', 'fbc' ) as $key ) {
            $cookie = $_COOKIE[ '_' . $key ] ?? '';
            if ( is_string( $cookie ) && preg_match( '/^fb\.\d+\.\d+\.[a-zA-Z0-9._-]{1,220}$/D', $cookie ) ) {
                $tracking[ $key ] = $cookie;
            }
        }

        $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if ( is_string( $agent ) && '' !== $agent ) {
            $tracking['client_user_agent'] = sanitize_text_field( wp_unslash( $agent ) );
        }
        $ip = WC_Geolocation::get_ip_address();
        if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            $tracking['client_ip_address'] = $ip;
        }

        $order->update_meta_data( '_nakama_meta_checkout', $tracking );
    } else {
        $order->delete_meta_data( '_nakama_meta_checkout' );
    }

    if ( $order->get_id() ) {
        $order->save_meta_data();
    }
}
add_action( 'woocommerce_checkout_create_order', 'nakama_meta_capture_checkout_consent' );
add_action( 'woocommerce_store_api_checkout_order_processed', 'nakama_meta_capture_checkout_consent' );
add_action( 'woocommerce_before_pay_action', 'nakama_meta_capture_checkout_consent' );

function nakama_meta_queue_purchase( $order_id, $order ) {
    if ( ! $order instanceof WC_Order
        || ! is_array( $order->get_meta( '_nakama_meta_checkout' ) )
        || $order->get_meta( '_nakama_meta_purchase_time' )
        || ! function_exists( 'as_enqueue_async_action' )
    ) {
        return;
    }

    $order->update_meta_data( '_nakama_meta_purchase_time', time() );
    $order->save_meta_data();

    $args = array( $order_id, 0 );
    if ( ! as_enqueue_async_action( 'nakama_meta_send_purchase', $args, 'nakama-meta', true )
        && ! as_has_scheduled_action( 'nakama_meta_send_purchase', $args, 'nakama-meta' )
    ) {
        $order->delete_meta_data( '_nakama_meta_purchase_time' );
        $order->save_meta_data();
    }
}
add_action( 'woocommerce_order_status_processing', 'nakama_meta_queue_purchase', 10, 2 );

/** Send from WordPress after the status change, independently of the confirmation page. */
function nakama_meta_send_purchase( $order_id, $attempt ) {
    $order = wc_get_order( $order_id );
    if ( ! $order instanceof WC_Order || $order->get_meta( '_nakama_meta_purchase_sent' ) ) {
        return;
    }

    $user_data  = $order->get_meta( '_nakama_meta_checkout' );
    $event_time = (int) $order->get_meta( '_nakama_meta_purchase_time' );
    $test_code  = defined( 'NAKAMA_META_CAPI_TEST_EVENT_CODE' ) ? trim( (string) NAKAMA_META_CAPI_TEST_EVENT_CODE ) : '';
    $is_live    = in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'nakamabordados.com', 'www.nakamabordados.com' ), true )
        && 'production' === wp_get_environment_type();
    if ( ! is_array( $user_data ) || ! $event_time || ( ! $is_live && '' === $test_code ) ) {
        return;
    }

    $token = defined( 'NAKAMA_META_CAPI_ACCESS_TOKEN' ) ? trim( (string) NAKAMA_META_CAPI_ACCESS_TOKEN ) : '';
    $pixel = defined( 'NAKAMA_META_PIXEL_ID' ) ? trim( (string) NAKAMA_META_PIXEL_ID ) : '300714283117069';
    if ( '' === $token || ! ctype_digit( $pixel ) ) {
        wc_get_logger()->warning( 'Falta configurar la API de conversiones de Meta.', array( 'source' => 'nakama-meta' ) );
        return;
    }

    $user_data['client_user_agent'] = $user_data['client_user_agent'] ?? $order->get_customer_user_agent();
    if ( '' === $user_data['client_user_agent'] ) {
        return;
    }
    $ip = $order->get_customer_ip_address();
    if ( empty( $user_data['client_ip_address'] ) && filter_var( $ip, FILTER_VALIDATE_IP ) ) {
        $user_data['client_ip_address'] = $ip;
    }

    $order_number = (string) $order->get_order_number();
    $custom_data  = array(
        'value'    => (float) $order->get_total(),
        'currency' => strtoupper( $order->get_currency() ),
        'order_id' => $order_number,
    );
    $quote_product_id = (int) get_option( 'nakama_quote_product_id' );
    $content_ids      = array();
    foreach ( $order->get_items( 'line_item' ) as $item ) {
        if ( ! $item instanceof WC_Order_Item_Product || $quote_product_id === $item->get_product_id() ) {
            continue;
        }
        $product_id = $item->get_variation_id() ?: $item->get_product_id();
        if ( $product_id > 0 ) {
            $content_ids[] = (string) $product_id;
        }
    }
    if ( $content_ids ) {
        $custom_data['content_type'] = 'product';
        $custom_data['content_ids']  = array_values( array_unique( $content_ids ) );
    }

    $payload = array( 'data' => array( array(
        'event_name'       => 'Purchase',
        'event_id'         => 'nakama-purchase-' . $order_number,
        'event_time'       => $event_time,
        'event_source_url' => strtok( wc_get_checkout_url(), '?#' ),
        'action_source'    => 'website',
        'user_data'        => $user_data,
        'custom_data'      => $custom_data,
    ) ) );
    if ( '' !== $test_code ) {
        $payload['test_event_code'] = $test_code;
    }

    $response = wp_remote_post( 'https://graph.facebook.com/v25.0/' . $pixel . '/events', array(
        'timeout'     => 10,
        'redirection' => 0,
        'headers'     => array(
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
        ),
        'body'        => wp_json_encode( $payload ),
    ) );
    $failed = is_wp_error( $response );
    $status = $failed ? 0 : (int) wp_remote_retrieve_response_code( $response );
    $result = $failed ? array() : json_decode( wp_remote_retrieve_body( $response ), true );
    if ( $status >= 200 && $status < 300 && ! empty( $result['events_received'] ) ) {
        $order->update_meta_data( '_nakama_meta_purchase_sent', time() );
        $order->save_meta_data();
        return;
    }

    $delays = array( 60, 300, 1800 );
    if ( isset( $delays[ $attempt ] ) && ( $failed || 429 === $status || $status >= 500 || ! empty( $result['error']['is_transient'] ) ) ) {
        as_schedule_single_action( time() + $delays[ $attempt ], 'nakama_meta_send_purchase', array( $order_id, $attempt + 1 ), 'nakama-meta', true );
        return;
    }

    wc_get_logger()->warning( 'Meta no aceptó el evento Purchase.', array( 'source' => 'nakama-meta', 'order_id' => $order_id, 'http_status' => $status ) );
}
add_action( 'nakama_meta_send_purchase', 'nakama_meta_send_purchase', 10, 2 );
