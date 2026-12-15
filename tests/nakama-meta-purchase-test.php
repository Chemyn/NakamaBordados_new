<?php

declare(strict_types=1);

namespace PixelYourSite {
    function Facebook(): \FakePixelYourSite { return new \FakePixelYourSite(); }
}

namespace {

define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
putenv('NAKAMA_META_CAPI_ACCESS_TOKEN=stub-token');

function add_action(string $hook, string $callback, int $priority = 10, int $argc = 1): void {
    $GLOBALS['metaHooks'][$hook] = [$callback, $argc];
}

function remove_action(string $hook, array $callback, int $priority): void {
    $GLOBALS['removedHooks'][] = [$hook, $callback[1], $priority];
}

function fire_hook(string $hook, mixed ...$args): void {
    if (isset($GLOBALS['metaHooks'][$hook])) {
        [$callback, $argc] = $GLOBALS['metaHooks'][$hook];
        $callback(...array_slice($args, 0, $argc));
    }
}

function as_enqueue_async_action(string $hook, array $args, string $group, bool $unique): int {
    if ($GLOBALS['rejectNextJob'] ?? false) {
        $GLOBALS['rejectNextJob'] = false;
        return 0;
    }
    $GLOBALS['jobs'][] = [$hook, $args, $group, $unique];
    return count($GLOBALS['jobs']);
}

function as_has_scheduled_action(string $hook, array $args, string $group): bool {
    return in_array([$hook, $args, $group, true], $GLOBALS['jobs'], true);
}

function as_schedule_single_action(int $timestamp, string $hook, array $args, string $group, bool $unique): int {
    return as_enqueue_async_action($hook, $args, $group, $unique);
}

function wc_get_order(int $id): WC_Order|false { return $GLOBALS['orders'][$id] ?? false; }
function home_url(string $path = ''): string { return $GLOBALS['home'] . $path; }
function wp_parse_url(string $url, int $component): string { return parse_url($url, $component); }
function wp_get_environment_type(): string { return 'production'; }
function is_admin(): bool { return $GLOBALS['isAdmin'] ?? false; }
function wp_doing_ajax(): bool { return false; }
function sanitize_text_field(string $value): string { return trim($value); }
function wp_unslash(string $value): string { return $value; }
function wp_date(string $format, int $timestamp): string { return gmdate($format, $timestamp); }
function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function wc_strtolower(string $value): string { return mb_strtolower($value, 'UTF-8'); }
function is_email(string $value): bool { return filter_var($value, FILTER_VALIDATE_EMAIL) !== false; }
function WC(): object { return (object) ['countries' => new FakeBillingCountries()]; }
function get_option(string $name): int { return $name === 'nakama_quote_product_id' ? 108021 : 0; }
function nakama_is_quote_request(WC_Order $order): bool {
    return $order->get_meta('_nakama_quote_request') === 'yes'
        && $order->get_meta('_nakama_quote_source_order') === ''
        && $order->get_meta('_nakama_quote_folio_ref') === '';
}
function wp_json_encode(array $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function wp_remote_retrieve_response_code(array $value): int { return $value['status']; }
function wp_remote_retrieve_body(array $value): string { return $value['body']; }
function wc_get_logger(): FakeLogger { return new FakeLogger(); }

function wp_remote_post(string $url, array $args): array|WP_Error {
    $GLOBALS['requests'][] = [$url, json_decode($args['body'], true, flags: JSON_THROW_ON_ERROR), $args['headers']['Authorization']];
    return array_shift($GLOBALS['replies']);
}

class WP_Error {}
class WC_Facebookcommerce_Pixel {
    public static string $pixel = '';
    public static string $token = '';
    public static function get_pixel_id(): string { return self::$pixel; }
    public static function get_access_token(): string { return self::$token; }
}
class WC_Facebookcommerce_EventsTracker {
    public function inject_purchase_event(): void {}
    public function inject_add_to_cart_event(): void {}
}
class FakePixelYourSite {
    public static array $tokens = [];
    public static array $pixels = [];
    public static bool $purchase = true;
    public function enabled(): bool { return true; }
    public function isServerApiEnabled(): bool { return true; }
    public function getApiToken(): array { return self::$tokens; }
    public function getPixelIDs(): array { return self::$pixels; }
    public function setOption(string $key, bool $value): void {
        if ($key === 'woo_purchase_enabled') self::$purchase = $value;
    }
}
class FakeMetaWordPressOptions {
    public static string $pixel = '';
    public static string $token = '';
    public static function get_active_pixel_id(): string { return self::$pixel; }
    public static function get_active_access_token(): string { return self::$token; }
}
class_alias(FakeMetaWordPressOptions::class, 'FacebookPixelPlugin\\Core\\FacebookWordpressOptions');

class FakeLogger {
    public function warning(string $message, array $context): void { $GLOBALS['warnings'][] = [$message, $context]; }
}
class WC_Geolocation {
    public static function get_ip_address(): string { return '192.0.2.10'; }
}
class FakeBillingCountries {
    public function get_countries(): array { return ['MX' => 'Mexico', 'US' => 'United States']; }
    public function get_base_country(): string { return 'MX'; }
    public function get_states(string $country): array {
        return $country === 'MX' ? ['SON' => 'Sonora'] : ['CA' => 'California'];
    }
}
class WC_Order_Item_Product {
    public function __construct(private int $product, private int $variation = 0) {}
    public function get_product_id(): int { return $this->product; }
    public function get_variation_id(): int { return $this->variation; }
}
class WC_Order {
    private array $meta = [];
    public string $status = 'processing';
    public array $billing = [];
    public function __construct(private int $id) {}
    public function get_id(): int { return $this->id; }
    public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
    public function update_meta_data(string $key, mixed $value): void { $this->meta[$key] = $value; }
    public function delete_meta_data(string $key): void { unset($this->meta[$key]); }
    public function save_meta_data(): void {}
    public function get_status(): string { return $this->status; }
    public function is_paid(): bool { return $this->status === 'processing'; }
    public function get_payment_method(): string { return 'bacs'; }
    public function get_order_number(): string { return 'NK-' . $this->id; }
    public function get_total(): string { return '610.41'; }
    public function get_currency(): string { return 'MXN'; }
    public function get_customer_user_agent(): string { return 'test-browser'; }
    public function get_customer_ip_address(): string { return ''; }
    public function get_billing_email(): string { return $this->billing['email'] ?? ''; }
    public function get_billing_phone(): string { return $this->billing['phone'] ?? ''; }
    public function get_billing_first_name(): string { return $this->billing['first_name'] ?? ''; }
    public function get_billing_last_name(): string { return $this->billing['last_name'] ?? ''; }
    public function get_billing_country(): string { return $this->billing['country'] ?? ''; }
    public function get_billing_city(): string { return $this->billing['city'] ?? ''; }
    public function get_billing_state(): string { return $this->billing['state'] ?? ''; }
    public function get_billing_postcode(): string { return $this->billing['postcode'] ?? ''; }
    public function get_items(string $type): array {
        return [new WC_Order_Item_Product(10, 100), new WC_Order_Item_Product(20), new WC_Order_Item_Product(108021)];
    }
}

function expect_same(mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

require dirname(__DIR__) . '/nakama-meta-purchase.php';

$home = 'https://nakamabordados.com';
$orders = [115 => new WC_Order(115), 116 => new WC_Order(116)];
$orders[115]->billing = ['email' => 'legacy@example.net', 'phone' => '6625550123', 'country' => 'MX'];
$jobs = $requests = $replies = $warnings = [];
$_SERVER['HTTP_USER_AGENT'] = 'checkout-browser';
$_COOKIE = ['nakama_marketing_consent' => 'accepted', '_fbp' => 'fb.1.1770000000000.12345'];

fire_hook('woocommerce_checkout_create_order', $orders[115]);
fire_hook('woocommerce_checkout_create_order', $orders[116]);
fire_hook('woocommerce_order_status_on-hold', 115, $orders[115]);
fire_hook('woocommerce_order_status_processing', 116, $orders[116]);
fire_hook('woocommerce_order_status_completed', 116, $orders[116]);
expect_same([], $jobs, 'Order status changes alone never queue Purchase.');

$orders[115]->status = 'on-hold';
$_COOKIE = ['nakama_marketing_consent' => 'accepted'];
fire_hook('nakama_order_confirmation_viewed', $orders[115]);
fire_hook('nakama_order_confirmation_viewed', $orders[115]);
$orders[115]->status = 'processing';
fire_hook('woocommerce_order_status_processing', 115, $orders[115]);
expect_same([['nakama_meta_send_purchase', [115, 0], 'nakama-meta', true]], $jobs, 'The transfer queues one Purchase at its confirmation before payment.');
expect_same([], $requests, 'The confirmation does not block on Meta.');

$home = 'https://pruebas.nakamabordados.com';
fire_hook('nakama_meta_send_purchase', 115, 0);
expect_same([], $requests, 'A staging site must not send to a live dataset by default.');
$home = 'https://nakamabordados.com';

$replies = [new WP_Error(), ['status' => 200, 'body' => '{"events_received":1}']];
fire_hook('nakama_meta_send_purchase', 115, 0);
expect_same(['nakama_meta_send_purchase', [115, 1], 'nakama-meta', true], $jobs[1], 'Transport failure schedules a retry.');
expect_same('', $orders[115]->get_meta('_nakama_meta_purchase_sent'), 'Only Meta acceptance marks the event as sent.');
fire_hook('nakama_meta_send_purchase', 115, 1);
fire_hook('nakama_meta_send_purchase', 115, 1);
expect_same(2, count($requests), 'Worker retries after success make no additional requests.');
$event = $requests[0][1]['data'][0];
expect_same($event, $requests[1][1]['data'][0], 'The retry keeps the original event ID and timestamp.');
expect_same('Purchase', $event['event_name'], 'The Meta standard event must be used.');
expect_same('nakama-purchase-NK-115', $event['event_id'], 'The event ID is stable for each WooCommerce order.');
expect_same('checkout-browser', $event['user_data']['client_user_agent'], 'Use metadata saved at checkout.');
expect_same('fb.1.1770000000000.12345', $event['user_data']['fbp'], 'Pass the consenting buyer’s browser ID.');
expect_same(false, isset($event['user_data']['em']) || isset($event['user_data']['ph']), 'Previous marketing consent does not authorize billing match fields.');
expect_same('https://nakamabordados.com/pedido-confirmado/order-received/', $event['event_source_url'], 'Attribute Purchase to the confirmation without sending the order key.');
expect_same(['100', '20'], $event['custom_data']['content_ids'], 'Use variation IDs and omit the quote placeholder.');
expect_same(610.41, $event['custom_data']['value'], 'Use the actual order total.');
expect_same('Bearer stub-token', $requests[0][2], 'Only the server request receives the access token.');
expect_same(false, nakama_meta_purchase_can_fallback($orders[115]), 'Successful server events never fall back to the browser.');

$_COOKIE = ['nakama_marketing_consent' => 'accepted'];
fire_hook('woocommerce_store_api_checkout_order_processed', $orders[116]);
$_COOKIE = [];
fire_hook('nakama_order_confirmation_viewed', $orders[116]);
expect_same(2, count($jobs), 'Consent at checkout does not override an opted-out confirmation.');

$_COOKIE = ['nakama_marketing_consent' => 'accepted'];
foreach (['failed', 'cancelled', 'refunded', 'checkout-draft'] as $status) {
    $orders[116]->status = $status;
    fire_hook('nakama_order_confirmation_viewed', $orders[116]);
}
expect_same(2, count($jobs), 'A failed, cancelled, refunded or draft order cannot queue Purchase.');
$orders[116]->status = 'processing';
$rejectNextJob = true;
fire_hook('nakama_order_confirmation_viewed', $orders[116]);
expect_same('', $orders[116]->get_meta('_nakama_meta_purchase_time'), 'A failed enqueue leaves the order eligible at the next confirmation view.');
fire_hook('nakama_order_confirmation_viewed', $orders[116]);
expect_same(['nakama_meta_send_purchase', [116, 0], 'nakama-meta', true], $jobs[2], 'Reloading the confirmation can recover the failed enqueue.');

WC_Facebookcommerce_Pixel::$pixel = '300714283117069';
WC_Facebookcommerce_Pixel::$token = 'woo-test-token';
expect_same('stub-token', nakama_meta_capi_token(), 'An explicit server token takes priority.');
putenv('NAKAMA_META_CAPI_ACCESS_TOKEN');
expect_same('woo-test-token', nakama_meta_capi_token(), 'Reuse the WooCommerce credential for the current pixel.');
WC_Facebookcommerce_Pixel::$pixel = '456';
FakeMetaWordPressOptions::$pixel = '300714283117069';
FakeMetaWordPressOptions::$token = 'wp-test-token';
expect_same('wp-test-token', nakama_meta_capi_token(), 'Use the active Meta WordPress credential and ignore mismatched datasets.');

$tracker = new WC_Facebookcommerce_EventsTracker();
$wp_filter['woocommerce_new_order'] = (object) ['callbacks' => [10 => [
    ['function' => [$tracker, 'inject_purchase_event'], 'accepted_args' => 2],
    ['function' => [$tracker, 'inject_add_to_cart_event'], 'accepted_args' => 2],
]]];
$removedHooks = [];
nakama_meta_replace_provider_purchase_hooks();
expect_same([['woocommerce_thankyou', 'trackPurchaseEvent', 40], ['woocommerce_payment_complete', 'trackPurchaseEvent', 40]], $removedHooks, 'Keep native hooks for a different dataset.');
WC_Facebookcommerce_Pixel::$pixel = '300714283117069';
$removedHooks = [];
nakama_meta_replace_provider_purchase_hooks();
expect_same(['woocommerce_new_order', 'inject_purchase_event', 10], $removedHooks[2], 'Remove the native early web Purchase for the current dataset.');
expect_same(3, count($removedHooks), 'Keep unrelated plugin callbacks.');

// Even if a token appears valid locally, Meta can reject it after the confirmation.
$replies = [['status' => 401, 'body' => '{"error":{"code":190}}']];
fire_hook('nakama_meta_send_purchase', 116, 0);
expect_same(true, nakama_meta_purchase_can_fallback($orders[116]), 'An invalid token enables the fallback for a recently processed order.');
expect_same('Bearer woo-test-token', $requests[2][2], 'Send with the re-used token, without exposing it to the browser.');
$orders[116]->status = 'cancelled';
expect_same(false, nakama_meta_purchase_can_fallback($orders[116]), 'A cancelled order cannot fall back to the browser.');

WC_Facebookcommerce_Pixel::$token = '';
FakeMetaWordPressOptions::$token = '';
$legacy = new WC_Order(117);
expect_same(false, nakama_meta_purchase_can_fallback($legacy), 'Do not re-report orders from before the rollout.');
$legacy->status = 'pending';
fire_hook('nakama_order_confirmation_viewed', $legacy);
expect_same(3, count($jobs), 'A missing token does not enqueue a request that cannot be sent.');
expect_same(true, nakama_meta_purchase_can_fallback($legacy), 'A newly viewed transfer confirmation stays measurable without a token.');
$legacy->update_meta_data('_nakama_meta_purchase_time', time() - DAY_IN_SECONDS - 1);
expect_same(false, nakama_meta_purchase_can_fallback($legacy), 'Do not report stale confirmations from a different browser.');

FakePixelYourSite::$tokens = ['456' => 'different-pys-token', '300714283117069' => 'nakama-pys-token'];
expect_same('nakama-pys-token', nakama_meta_capi_token(), 'PixelYourSite must provide the token for the exact dataset.');
FakePixelYourSite::$pixels = ['300714283117069', '456'];
nakama_meta_replace_provider_purchase_hooks();
expect_same(true, FakePixelYourSite::$purchase, 'Keep Purchase tracking for a multi-pixel configuration.');
FakePixelYourSite::$pixels = ['300714283117069'];
$isAdmin = true;
nakama_meta_replace_provider_purchase_hooks();
expect_same(true, FakePixelYourSite::$purchase, 'Do not affect the admin settings when they are saved.');
$isAdmin = false;
nakama_meta_replace_provider_purchase_hooks();
expect_same(false, FakePixelYourSite::$purchase, 'Only the storefront Meta Purchase is replaced.');

$jobs = $requests = [];
$quote = $orders[118] = new WC_Order(118);
$quote->status = 'on-hold';
$quote->update_meta_data('_nakama_quote_request', 'yes');
$_COOKIE = [];
fire_hook('nakama_quote_request_submitted', $quote, 'NK-7654');
expect_same([], $jobs, 'Quote submission requires marketing consent.');

$_COOKIE = ['nakama_marketing_consent' => 'accepted', 'nakama_meta_match_consent' => 'v2', '_fbp' => 'fb.1.1770000000000.12345'];
$quote->billing = ['email' => ' Quote@Example.net ', 'phone' => '662 555 0199', 'first_name' => 'Ana', 'last_name' => 'Ruiz'];
fire_hook('nakama_quote_request_submitted', $quote, 'NK-7654');
fire_hook('nakama_quote_request_submitted', $quote, 'NK-7654');
expect_same([['nakama_meta_send_lead', [118, 0], 'nakama-meta', true]], $jobs, 'A newly submitted quote queues Lead once.');

// The quote may be closed and its folio moved before the worker gets to it.
$quote->update_meta_data('_nakama_quote_folio_ref', 'NK-7654');
$quote->status = 'cancelled';
$_COOKIE = [];
$replies = [new WP_Error(), ['status' => 200, 'body' => '{"events_received":1}']];
fire_hook('nakama_meta_send_lead', 118, 0);
expect_same(['nakama_meta_send_lead', [118, 1], 'nakama-meta', true], $jobs[1], 'Lead is retried independently of Purchase.');
fire_hook('nakama_meta_send_lead', 118, 1);
fire_hook('nakama_meta_send_lead', 118, 1);
expect_same(2, count($requests), 'A successful Lead is never sent again.');
$lead = $requests[0][1]['data'][0];
expect_same($lead, $requests[1][1]['data'][0], 'Lead retries preserve the full event.');
expect_same('Lead', $lead['event_name'], 'The submitted quote uses the standard Meta Lead event.');
expect_same('nakama-lead-NK-7654', $lead['event_id'], 'Lead is identified by its quote folio.');
expect_same('https://nakamabordados.com/cotizador/', $lead['event_source_url'], 'Lead is attributed to the quote form.');
expect_same('fb.1.1770000000000.12345', $lead['user_data']['fbp'], 'Use the browser ID saved with consent at submission.');
expect_same([hash('sha256', 'quote@example.net')], $lead['user_data']['em'] ?? null, 'The v2 consent attaches the quote email to Lead.');
expect_same([hash('sha256', '526625550199')], $lead['user_data']['ph'] ?? null, 'A national quote phone uses the store country code.');
expect_same([hash('sha256', 'ana')], $lead['user_data']['fn'] ?? null, 'The v2 consent attaches the quote first name to Lead.');
expect_same(false, isset($lead['user_data']['country']), 'Lead does not infer a country the customer never gave.');
expect_same(false, isset($quote->get_meta('_nakama_meta_lead_tracking')['em']), 'Keep quote contact details out of the saved tracking snapshot.');

expect_same(false, isset($lead['custom_data']), 'Quote requests send no sales value or catalog IDs.');

$quote->status = 'processing';
$quote->delete_meta_data('_nakama_quote_request');
$quote->update_meta_data('_nakama_meta_checkout', ['client_user_agent' => 'quote-browser']);
$_COOKIE = ['nakama_marketing_consent' => 'accepted'];
fire_hook('nakama_order_confirmation_viewed', $quote);
expect_same(2, count($jobs), 'Viewing an original quote does not queue Purchase, even without the marker.');
$quote->update_meta_data('_nakama_meta_purchase_time', time());
$quote->update_meta_data('_nakama_meta_purchase_failed', true);
fire_hook('nakama_meta_send_purchase', 118, 0);
expect_same(2, count($requests), 'Previously scheduled Purchase cannot send for the source quote.');
expect_same(false, nakama_meta_purchase_can_fallback($quote), 'The original quote cannot use the browser Purchase fallback.');

$checkout = $orders[119] = new WC_Order(119);
$checkout->update_meta_data('_nakama_quote_source_order', 118);
$checkout->update_meta_data('_nakama_quote_request', 'yes');
$_COOKIE = ['nakama_marketing_consent' => 'accepted'];
fire_hook('woocommerce_checkout_create_order', $checkout);
fire_hook('nakama_order_confirmation_viewed', $checkout);
expect_same(['nakama_meta_send_purchase', [119, 0], 'nakama-meta', true], $jobs[2], 'A separate checkout order for the same quote can register Purchase.');
$replies = [['status' => 200, 'body' => '{"events_received":1}']];
fire_hook('nakama_meta_send_purchase', 119, 0);
expect_same('Purchase', $requests[2][1]['data'][0]['event_name'], 'The checkout order still sends Purchase.');
expect_same(['100', '20'], $requests[2][1]['data'][0]['custom_data']['content_ids'], 'The purchase keeps catalog products and excludes the quote placeholder.');

ob_start();
fire_hook('woocommerce_admin_order_data_after_order_details', $orders[115]);
$purchaseDisplay = ob_get_clean();
expect_same(true, str_contains($purchaseDisplay, 'Meta CAPI · Purchase'), 'The order shows its Purchase receipt.');
expect_same(true, str_contains($purchaseDisplay, 'Aceptado por la API de Meta'), 'The admin sees verified API acceptance.');
expect_same(false, str_contains($purchaseDisplay, 'fb.1.1770000000000.12345'), 'The order does not display the browser identifier itself.');

ob_start();
fire_hook('woocommerce_admin_order_data_after_order_details', $quote);
$leadDisplay = ob_get_clean();
expect_same(true, str_contains($leadDisplay, 'Meta CAPI · Lead'), 'The quote shows its Lead receipt.');
expect_same(true, str_contains($leadDisplay, 'Aceptado por la API de Meta'), 'The accepted Lead is visible on the original quote.');

ob_start();
fire_hook('woocommerce_admin_order_data_after_order_details', new WC_Order(120));
$notSentDisplay = ob_get_clean();
expect_same(true, str_contains($notSentDisplay, 'Sin consentimiento de marketing registrado'), 'A missing consent record cannot be mistaken for an accepted event.');

$orders[121] = new WC_Order(121);
$orders[121]->billing = [
    'email' => ' Cliente.Prueba@Example.NET ',
    'phone' => '+52 1 (662) 555-0123',
    'first_name' => ' VALÉRY ',
    'last_name' => 'O’Neil',
    'city' => ' San Luis ',
    'state' => 'SON',
    'postcode' => ' 83000 ',
    'country' => 'MX',
];
$_COOKIE = ['nakama_marketing_consent' => 'accepted', 'nakama_meta_match_consent' => 'v1'];
fire_hook('nakama_order_confirmation_viewed', $orders[121]);
$_COOKIE = [];
$replies = [['status' => 200, 'body' => '{"events_received":1}']];
fire_hook('nakama_meta_send_purchase', 121, 0);
$match = $requests[3][1]['data'][0]['user_data'];
$normalized = [
    'em' => 'cliente.prueba@example.net',
    'ph' => '526625550123',
    'fn' => 'valéry',
    'ln' => 'oneil',
    'ct' => 'sanluis',
    'st' => 'sonora',
    'zp' => '83000',
    'country' => 'mx',
];
foreach ($normalized as $field => $value) {
    expect_same([hash('sha256', $value)], $match[$field] ?? null, "Send the normalized hash for $field.");
}
expect_same(false, isset($match['ge']) || isset($match['db']), 'Send no inferred sensitive fields.');
expect_same(['client_user_agent' => 'checkout-browser', 'client_ip_address' => '192.0.2.10'], $orders[121]->get_meta('_nakama_meta_checkout'), 'Keep billing fields out of the saved tracking snapshot.');

$orders[122] = new WC_Order(122);
$orders[122]->billing = ['email' => 'invalid', 'phone' => '(650) 555-1212', 'state' => 'CA', 'postcode' => '94043-1234', 'country' => 'US'];
$_COOKIE = ['nakama_marketing_consent' => 'accepted', 'nakama_meta_match_consent' => 'v1'];
fire_hook('nakama_order_confirmation_viewed', $orders[122]);
$replies = [['status' => 200, 'body' => '{"events_received":1}']];
fire_hook('nakama_meta_send_purchase', 122, 0);
$usMatch = $requests[4][1]['data'][0]['user_data'];
expect_same(false, isset($usMatch['em']), 'Omit an invalid email.');
expect_same([hash('sha256', '16505551212')], $usMatch['ph'], 'Use the country code for a US national number.');
expect_same([hash('sha256', 'ca')], $usMatch['st'], 'Use the two-letter state code for the US.');
expect_same([hash('sha256', '94043')], $usMatch['zp'], 'Use the first five US ZIP digits.');

$jobs = [];
$oldQuote = $orders[119] = new WC_Order(119);
$oldQuote->status = 'on-hold';
$oldQuote->update_meta_data('_nakama_quote_request', 'yes');
$oldQuote->billing = ['email' => 'old@example.net', 'phone' => '6625550100'];
$_COOKIE = ['nakama_marketing_consent' => 'accepted', 'nakama_meta_match_consent' => 'v1'];
fire_hook('nakama_quote_request_submitted', $oldQuote, 'NK-7655');
$replies = [['status' => 200, 'body' => '{"events_received":1}']];
fire_hook('nakama_meta_send_lead', 119, 0);
$oldLead = array_pop($requests)[1]['data'][0]['user_data'];
expect_same(false, isset($oldLead['em']) || isset($oldLead['ph']), 'The v1 consent does not cover quote contact details.');

echo "Nakama Meta Purchase and Lead tests passed.\n";
}
