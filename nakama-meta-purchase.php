<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function nakama_meta_pixel_id() {
    return defined( 'NAKAMA_META_PIXEL_ID' ) ? trim( (string) NAKAMA_META_PIXEL_ID ) : '300714283117069';
}

function nakama_meta_provider_matches_pixel( $provider ) {
    $method = is_callable( array( $provider, 'get_active_pixel_id' ) ) ? 'get_active_pixel_id' : 'get_pixel_id';
    return is_callable( array( $provider, $method ) ) && nakama_meta_pixel_id() === (string) $provider::$method();
}

/** Read the secret on the server, using a connected Meta plugin when possible. */
function nakama_meta_capi_token() {
    $token = defined( 'NAKAMA_META_CAPI_ACCESS_TOKEN' ) ? NAKAMA_META_CAPI_ACCESS_TOKEN : getenv( 'NAKAMA_META_CAPI_ACCESS_TOKEN' );
    if ( '' !== trim( (string) $token ) ) {
        return trim( (string) $token );
    }

    if ( function_exists( 'PixelYourSite\\Facebook' ) ) {
        $facebook = \PixelYourSite\Facebook();
        if ( $facebook->enabled() && $facebook->isServerApiEnabled() ) {
            $tokens = $facebook->getApiToken();
            $token  = trim( (string) ( $tokens[ nakama_meta_pixel_id() ] ?? '' ) );
            if ( '' !== $token ) {
                return $token;
            }
        }
    }

    foreach ( array( 'WC_Facebookcommerce_Pixel', 'FacebookPixelPlugin\\Core\\FacebookWordpressOptions' ) as $provider ) {
        $method = is_callable( array( $provider, 'get_active_access_token' ) ) ? 'get_active_access_token' : 'get_access_token';
        if ( nakama_meta_provider_matches_pixel( $provider ) && is_callable( array( $provider, $method ) ) ) {
            $token = trim( (string) $provider::$method() );
            if ( '' !== $token ) {
                return $token;
            }
        }
    }
    return '';
}

function nakama_meta_test_code() {
    return defined( 'NAKAMA_META_CAPI_TEST_EVENT_CODE' ) ? trim( (string) NAKAMA_META_CAPI_TEST_EVENT_CODE ) : '';
}

function nakama_meta_is_production() {
    return in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'nakamabordados.com', 'www.nakamabordados.com' ), true )
        && 'production' === wp_get_environment_type();
}

/** Disable only the native web Purchase callbacks for Nakama's dataset. */
function nakama_meta_replace_provider_purchase_hooks() {
    global $wp_filter;
    if ( ! nakama_meta_is_production() && '' === nakama_meta_test_code() ) {
        return;
    }

    if ( function_exists( 'PixelYourSite\\Facebook' ) && ( ! is_admin() || wp_doing_ajax() ) ) {
        $facebook = \PixelYourSite\Facebook();
        if ( $facebook->enabled() && array_map( 'strval', array_values( $facebook->getPixelIDs() ) ) === array( nakama_meta_pixel_id() ) ) {
            // Runtime only. Keep the stored settings and the other platform events intact.
            $facebook->setOption( 'woo_purchase_enabled', false );
        }
    }

    if ( nakama_meta_provider_matches_pixel( 'FacebookPixelPlugin\\Core\\FacebookWordpressOptions' ) ) {
        $method = array( 'FacebookPixelPlugin\\Integration\\FacebookWordpressWooCommerce', 'trackPurchaseEvent' );
        remove_action( 'woocommerce_thankyou', $method, 40 );
        remove_action( 'woocommerce_payment_complete', $method, 40 );
    }

    if ( ! nakama_meta_provider_matches_pixel( 'WC_Facebookcommerce_Pixel' ) ) {
        return;
    }

    foreach ( array( 'woocommerce_new_order', 'woocommerce_process_shop_order_meta', 'woocommerce_checkout_update_order_meta', 'woocommerce_thankyou' ) as $hook ) {
        foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $priority => $callbacks ) {
            foreach ( $callbacks as $handler ) {
                $callback = $handler['function'];
                if ( ! is_array( $callback ) || 'inject_purchase_event' !== $callback[1] || ! is_a( $callback[0], 'WC_Facebookcommerce_EventsTracker' ) ) {
                    continue;
                }
                remove_action( $hook, $callback, $priority );
                if ( class_exists( 'WooCommerce\\Facebook\\Events\\POS\\POS_Integration_Registry' ) ) {
                    add_action( $hook, static function ( $order_id, ...$args ) use ( $callback ) {
                        $order = ( $args[0] ?? null ) instanceof WC_Order ? $args[0] : wc_get_order( $order_id );
                        $pos   = new \WooCommerce\Facebook\Events\POS\POS_Integration_Registry();
                        if ( $order && $pos->match( $order ) ) {
                            $callback( $order_id, ...$args );
                        }
                    }, $priority, $handler['accepted_args'] );
                }
            }
        }
    }
}
add_action( 'wp_loaded', 'nakama_meta_replace_provider_purchase_hooks', PHP_INT_MAX );

/** The confirmation may use the browser pixel only when no server job owns the event. */
function nakama_meta_purchase_can_fallback( $order ) {
    $event_time = (int) $order->get_meta( '_nakama_meta_purchase_time' );
    return nakama_meta_is_production()
        && '' === nakama_meta_test_code()
        && '300714283117069' === nakama_meta_pixel_id()
        && 'processing' === $order->get_status()
        && $order->is_paid()
        && ! $order->get_meta( '_nakama_meta_purchase_sent' )
        && $event_time > time() - DAY_IN_SECONDS
        && (bool) $order->get_meta( '_nakama_meta_purchase_failed' );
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
        || ( ! nakama_meta_is_production() && '' === nakama_meta_test_code() )
    ) {
        return;
    }

    $order->update_meta_data( '_nakama_meta_purchase_time', time() );
    if ( '' === nakama_meta_capi_token() || ! ctype_digit( nakama_meta_pixel_id() ) || ! function_exists( 'as_enqueue_async_action' ) ) {
        $order->update_meta_data( '_nakama_meta_purchase_failed', true );
        $order->save_meta_data();
        return;
    }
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
    $test_code  = nakama_meta_test_code();
    if ( ! is_array( $user_data ) || ! $event_time || ( ! nakama_meta_is_production() && '' === $test_code ) ) {
        return;
    }

    $token = nakama_meta_capi_token();
    $pixel = nakama_meta_pixel_id();
    if ( '' === $token || ! ctype_digit( $pixel ) ) {
        $order->update_meta_data( '_nakama_meta_purchase_failed', true );
        $order->save_meta_data();
        wc_get_logger()->warning( 'Falta configurar la API de conversiones de Meta.', array( 'source' => 'nakama-meta' ) );
        return;
    }

    $user_data['client_user_agent'] = $user_data['client_user_agent'] ?? $order->get_customer_user_agent();
    if ( '' === $user_data['client_user_agent'] ) {
        $order->update_meta_data( '_nakama_meta_purchase_failed', true );
        $order->save_meta_data();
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
        $args = array( $order_id, $attempt + 1 );
        if ( as_schedule_single_action( time() + $delays[ $attempt ], 'nakama_meta_send_purchase', $args, 'nakama-meta', true )
            || as_has_scheduled_action( 'nakama_meta_send_purchase', $args, 'nakama-meta' )
        ) {
            return;
        }
    }

    $order->update_meta_data( '_nakama_meta_purchase_failed', true );
    $order->save_meta_data();
    wc_get_logger()->warning( 'Meta no aceptó el evento Purchase.', array( 'source' => 'nakama-meta', 'order_id' => $order_id, 'http_status' => $status ) );
}
add_action( 'nakama_meta_send_purchase', 'nakama_meta_send_purchase', 10, 2 );
