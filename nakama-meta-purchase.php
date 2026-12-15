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

/** A converted source can have a folio reference instead of its original folio. */
function nakama_meta_is_quote_submission( $order ) {
    return '' === (string) $order->get_meta( '_nakama_quote_source_order' )
        && ( 'yes' === $order->get_meta( '_nakama_quote_request' )
            || '' !== (string) $order->get_meta( '_nakama_quote_folio_ref' )
            || nakama_is_quote_request( $order ) );
}

/** Display the server receipt using the existing order metadata. */
function nakama_meta_render_order_status( $order ) {
    if ( ! $order instanceof WC_Order ) {
        return;
    }

    $is_lead  = nakama_meta_is_quote_submission( $order );
    $event    = $is_lead ? 'Lead' : 'Purchase';
    $prefix   = $is_lead ? '_nakama_meta_lead' : '_nakama_meta_purchase';
    $accepted = (int) $order->get_meta( $prefix . '_sent' );
    $tracking = $order->get_meta( $is_lead ? '_nakama_meta_lead_tracking' : '_nakama_meta_checkout' );

    if ( $accepted ) {
        $status = 'Aceptado por la API de Meta el ' . wp_date( 'd/m/Y H:i:s', $accepted );
    } elseif ( $order->get_meta( $prefix . '_failed' ) ) {
        $status = 'Error de envío';
    } elseif ( $order->get_meta( $prefix . '_time' ) ) {
        $status = 'Sin confirmación de Meta';
    } elseif ( is_array( $tracking ) ) {
        $status = 'Envío aún sin programar';
    } else {
        $status = 'Sin consentimiento de marketing registrado';
    }

    echo '<p><strong>Meta CAPI · ' . esc_html( $event ) . '</strong><br>' . esc_html( $status ) . '</p>';
    if ( is_array( $tracking ) ) {
        $click   = empty( $tracking['fbc'] ) ? 'Sin identificador de clic guardado' : 'Identificador de clic guardado';
        $browser = empty( $tracking['fbp'] ) ? 'sin identificador de navegador' : 'identificador de navegador guardado';
        echo '<p>' . esc_html( $click . ' · ' . $browser ) . '</p>';
    }
}
add_action( 'woocommerce_admin_order_data_after_order_details', 'nakama_meta_render_order_status' );

/** The receipt can represent a paid order or an order submitted with payment pending. */
function nakama_meta_purchase_confirmation_eligible( $order ) {
    if ( ! $order instanceof WC_Order || nakama_meta_is_quote_submission( $order ) ) {
        return false;
    }

    return $order->is_paid()
        || ( in_array( $order->get_status(), array( 'pending', 'on-hold' ), true )
            && '' !== (string) $order->get_payment_method() );
}

/** The confirmation may use the browser pixel only when no server job owns the event. */
function nakama_meta_purchase_can_fallback( $order ) {
    $event_time = (int) $order->get_meta( '_nakama_meta_purchase_time' );
    return nakama_meta_is_production()
        && '' === nakama_meta_test_code()
        && '300714283117069' === nakama_meta_pixel_id()
        && nakama_meta_purchase_confirmation_eligible( $order )
        && ! $order->get_meta( '_nakama_meta_purchase_sent' )
        && $event_time > time() - DAY_IN_SECONDS
        && (bool) $order->get_meta( '_nakama_meta_purchase_failed' );
}

/** v1 covered order billing data only; v2 also covers quote requests. */
function nakama_meta_request_match_consent( $event ) {
    $version = $_COOKIE['nakama_meta_match_consent'] ?? '';
    return 'v2' === $version || ( 'purchase' === $event && 'v1' === $version ) ? 'yes' : 'no';
}

function nakama_meta_request_tracking() {
    if ( 'accepted' !== ( $_COOKIE['nakama_marketing_consent'] ?? '' ) ) {
        return null;
    }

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
    return $tracking;
}

/** Preserve the customer's marketing choice for later payment callbacks. */
function nakama_meta_capture_checkout_consent( $order ) {
    if ( ! $order instanceof WC_Order || nakama_meta_is_quote_submission( $order ) ) {
        return;
    }

    $tracking = nakama_meta_request_tracking();
    if ( null !== $tracking ) {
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

function nakama_meta_queue_purchase_from_confirmation( $order ) {
    if ( ! nakama_meta_purchase_confirmation_eligible( $order )
        || $order->get_meta( '_nakama_meta_purchase_time' )
        || $order->get_meta( '_nakama_meta_purchase_sent' )
        || ( ! nakama_meta_is_production() && '' === nakama_meta_test_code() )
    ) {
        return;
    }

    $tracking = nakama_meta_request_tracking();
    if ( null === $tracking ) {
        return;
    }

    // Preserve checkout attribution if the returning browser omits its click or browser ID.
    $saved = $order->get_meta( '_nakama_meta_checkout' );
    $order->update_meta_data( '_nakama_meta_checkout', array_replace( is_array( $saved ) ? $saved : array(), $tracking ) );
    $order->update_meta_data( '_nakama_meta_purchase_match_consent', nakama_meta_request_match_consent( 'purchase' ) );
    nakama_meta_queue_order_event( $order, 'purchase' );
}
add_action( 'nakama_order_confirmation_viewed', 'nakama_meta_queue_purchase_from_confirmation' );

function nakama_meta_queue_quote_lead( $order, $folio ) {
    if ( ! $order instanceof WC_Order
        || ! nakama_meta_is_quote_submission( $order )
        || $order->get_meta( '_nakama_meta_lead_time' )
        || ( ! nakama_meta_is_production() && '' === nakama_meta_test_code() )
    ) {
        return;
    }

    $tracking = nakama_meta_request_tracking();
    if ( null === $tracking ) {
        return;
    }
    $order->update_meta_data( '_nakama_meta_lead_tracking', $tracking );
    $order->update_meta_data( '_nakama_meta_lead_folio', $folio );
    $order->update_meta_data( '_nakama_meta_lead_match_consent', nakama_meta_request_match_consent( 'lead' ) );
    nakama_meta_queue_order_event( $order, 'lead' );
}
add_action( 'nakama_quote_request_submitted', 'nakama_meta_queue_quote_lead', 10, 2 );

function nakama_meta_queue_order_event( $order, $event ) {
    $meta = '_nakama_meta_' . $event;
    if ( $order->get_meta( $meta . '_time' ) || ( ! nakama_meta_is_production() && '' === nakama_meta_test_code() ) ) {
        return;
    }

    $order->update_meta_data( $meta . '_time', time() );
    if ( ! function_exists( 'as_enqueue_async_action' )
        || ( 'purchase' === $event && ( '' === nakama_meta_capi_token() || ! ctype_digit( nakama_meta_pixel_id() ) ) )
    ) {
        $order->update_meta_data( $meta . '_failed', true );
        $order->save_meta_data();
        return;
    }
    $order->save_meta_data();

    $hook = 'nakama_meta_send_' . $event;
    $args = array( $order->get_id(), 0 );
    if ( ! as_enqueue_async_action( $hook, $args, 'nakama-meta', true )
        && ! as_has_scheduled_action( $hook, $args, 'nakama-meta' )
    ) {
        $order->delete_meta_data( $meta . '_time' );
        $order->save_meta_data();
        wc_get_logger()->warning( 'No se pudo programar el evento de Meta.', array( 'source' => 'nakama-meta', 'event' => $event, 'order_id' => $order->get_id() ) );
    }
}

function nakama_meta_send_purchase( $order_id, $attempt ) {
    nakama_meta_send_order_event( $order_id, $attempt, 'purchase' );
}
add_action( 'nakama_meta_send_purchase', 'nakama_meta_send_purchase', 10, 2 );

function nakama_meta_send_lead( $order_id, $attempt ) {
    nakama_meta_send_order_event( $order_id, $attempt, 'lead' );
}
add_action( 'nakama_meta_send_lead', 'nakama_meta_send_lead', 10, 2 );

/** Send from WordPress independently of the confirmation page. */
function nakama_meta_send_order_event( $order_id, $attempt, $event ) {
    $order = wc_get_order( $order_id );
    $meta = '_nakama_meta_' . $event;
    $is_lead = 'lead' === $event;
    if ( ! $order instanceof WC_Order
        || $is_lead !== nakama_meta_is_quote_submission( $order )
        || $order->get_meta( $meta . '_sent' )
    ) {
        return;
    }

    $user_data  = $order->get_meta( $is_lead ? '_nakama_meta_lead_tracking' : '_nakama_meta_checkout' );
    $event_time = (int) $order->get_meta( $meta . '_time' );
    $test_code  = nakama_meta_test_code();
    if ( ! is_array( $user_data ) || ! $event_time || ( ! nakama_meta_is_production() && '' === $test_code ) ) {
        return;
    }

    $token = nakama_meta_capi_token();
    $pixel = nakama_meta_pixel_id();
    if ( '' === $token || ! ctype_digit( $pixel ) ) {
        $order->update_meta_data( $meta . '_failed', true );
        $order->save_meta_data();
        wc_get_logger()->warning( 'Falta configurar la API de conversiones de Meta.', array( 'source' => 'nakama-meta' ) );
        return;
    }

    $user_data['client_user_agent'] = $user_data['client_user_agent'] ?? $order->get_customer_user_agent();
    if ( '' === $user_data['client_user_agent'] ) {
        $order->update_meta_data( $meta . '_failed', true );
        $order->save_meta_data();
        return;
    }
    $ip = $order->get_customer_ip_address();
    if ( empty( $user_data['client_ip_address'] ) && filter_var( $ip, FILTER_VALIDATE_IP ) ) {
        $user_data['client_ip_address'] = $ip;
    }

    if ( 'yes' === $order->get_meta( $meta . '_match_consent' ) ) {
        $user_data += nakama_meta_order_match_data( $order );
    }

    $event_data = array(
        'event_name'       => $is_lead ? 'Lead' : 'Purchase',
        'event_id'         => $is_lead ? 'nakama-lead-' . $order->get_meta( '_nakama_meta_lead_folio' ) : 'nakama-purchase-' . $order->get_order_number(),
        'event_time'       => $event_time,
        'event_source_url' => home_url( $is_lead ? '/cotizador/' : '/pedido-confirmado/order-received/' ),
        'action_source'    => 'website',
        'user_data'        => $user_data,
    );
    if ( ! $is_lead ) {
        $event_data['custom_data'] = nakama_meta_purchase_custom_data( $order );
    }

    $payload = array( 'data' => array( $event_data ) );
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
        $order->update_meta_data( $meta . '_sent', time() );
        $order->save_meta_data();
        return;
    }

    $delays = array( 60, 300, 1800 );
    if ( isset( $delays[ $attempt ] ) && ( $failed || 429 === $status || $status >= 500 || ! empty( $result['error']['is_transient'] ) ) ) {
        $hook = 'nakama_meta_send_' . $event;
        $args = array( $order_id, $attempt + 1 );
        if ( as_schedule_single_action( time() + $delays[ $attempt ], $hook, $args, 'nakama-meta', true )
            || as_has_scheduled_action( $hook, $args, 'nakama-meta' )
        ) {
            return;
        }
    }

    $order->update_meta_data( $meta . '_failed', true );
    $order->save_meta_data();
    wc_get_logger()->warning( 'Meta no aceptó el evento.', array( 'source' => 'nakama-meta', 'event' => $event_data['event_name'], 'order_id' => $order_id, 'http_status' => $status ) );
}

/** Keep the normalized phone in international form without its plus sign. */
function nakama_meta_normalize_purchase_phone( $phone, $country ) {
    $phone = trim( $phone );
    if ( ! preg_match( '/^\+?[0-9().\s-]+$/D', $phone ) ) {
        return '';
    }

    $digits = preg_replace( '/\D/', '', $phone );
    if ( str_starts_with( $phone, '+' ) || str_starts_with( $digits, '00' ) ) {
        $digits = ltrim( $digits, '0' );
    } else {
        $prefixes = array( 'MX' => '52', 'US' => '1', 'CA' => '1' );
        $prefix   = $prefixes[ $country ] ?? '';
        if ( '' === $prefix ) {
            return '';
        }
        if ( 10 === strlen( $digits ) ) {
            $digits = $prefix . $digits;
        } elseif ( ! str_starts_with( $digits, $prefix ) ) {
            return '';
        }
    }

    // Older Mexican mobile numbers may still contain the retired +52 1 prefix.
    if ( preg_match( '/^521[0-9]{10}$/D', $digits ) ) {
        $digits = '52' . substr( $digits, 3 );
    }
    if ( str_starts_with( $digits, '52' ) && 12 !== strlen( $digits ) ) {
        return '';
    }
    if ( str_starts_with( $digits, '1' ) && 11 !== strlen( $digits ) ) {
        return '';
    }
    return preg_match( '/^[1-9][0-9]{7,14}$/D', $digits ) ? $digits : '';
}

/** Hash billing or quote contact fields for the server payload without storing them on the order. */
function nakama_meta_order_match_data( $order ) {
    $countries = WC()->countries;
    $country   = strtoupper( trim( $order->get_billing_country() ) );
    if ( ! isset( $countries->get_countries()[ $country ] ) ) {
        $country = '';
    }

    $email    = strtolower( trim( $order->get_billing_email() ) );
    $state    = trim( $order->get_billing_state() );
    $states   = $country ? (array) $countries->get_states( $country ) : array();
    $state_id = strtoupper( $state );
    $postcode = trim( $order->get_billing_postcode() );

    $normalize_name = static function ( $text ) {
        return trim( preg_replace( '/[^\p{L}\p{M}\s]/u', '', wc_strtolower( $text ) ) ?? '' );
    };
    $normalize_location = static function ( $text ) {
        return preg_replace( '/[^\p{L}\p{M}\p{N}]/u', '', wc_strtolower( $text ) ) ?? '';
    };

    $normalized = array(
        'em'      => is_email( $email ) ? $email : '',
        // Quote requests carry no billing country: read a national number as the store's.
        'ph'      => nakama_meta_normalize_purchase_phone( $order->get_billing_phone(), $country ?: $countries->get_base_country() ),
        'fn'      => $normalize_name( $order->get_billing_first_name() ),
        'ln'      => $normalize_name( $order->get_billing_last_name() ),
        'ct'      => $normalize_location( $order->get_billing_city() ),
        'st'      => 'US' === $country
            ? ( isset( $states[ $state_id ] ) ? strtolower( $state_id ) : '' )
            : $normalize_location( $states[ $state_id ] ?? $state ),
        'zp'      => 'US' === $country
            ? ( preg_match( '/^[0-9]{5}(?:-?[0-9]{4})?$/D', $postcode ) ? substr( $postcode, 0, 5 ) : '' )
            : preg_replace( '/[^a-z0-9]/', '', strtolower( $postcode ) ),
        'country' => strtolower( $country ),
    );

    $hashed = array();
    foreach ( $normalized as $key => $value ) {
        if ( '' !== $value ) {
            $hashed[ $key ] = array( hash( 'sha256', $value ) );
        }
    }
    return $hashed;
}

function nakama_meta_purchase_custom_data( $order ) {
    $custom_data  = array(
        'value'    => (float) $order->get_total(),
        'currency' => strtoupper( $order->get_currency() ),
        'order_id' => (string) $order->get_order_number(),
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

    return $custom_data;
}
