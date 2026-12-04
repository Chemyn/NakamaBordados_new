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
function home_url(): string { return $GLOBALS['home']; }
function wp_parse_url(string $url, int $component): string { return parse_url($url, $component); }
function wp_get_environment_type(): string { return 'production'; }
function is_admin(): bool { return $GLOBALS['isAdmin'] ?? false; }
function wp_doing_ajax(): bool { return false; }
function wc_get_checkout_url(): string { return home_url() . '/finalizar-compra/?key=not-for-meta'; }
function sanitize_text_field(string $value): string { return trim($value); }
function wp_unslash(string $value): string { return $value; }
function get_option(string $name): int { return $name === 'nakama_quote_product_id' ? 108021 : 0; }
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
class WC_Order_Item_Product {
    public function __construct(private int $product, private int $variation = 0) {}
    public function get_product_id(): int { return $this->product; }
    public function get_variation_id(): int { return $this->variation; }
}
class WC_Order {
    private array $meta = [];
    public string $status = 'processing';
    public function __construct(private int $id) {}
    public function get_id(): int { return $this->id; }
    public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
    public function update_meta_data(string $key, mixed $value): void { $this->meta[$key] = $value; }
    public function delete_meta_data(string $key): void { unset($this->meta[$key]); }
    public function save_meta_data(): void {}
    public function get_status(): string { return $this->status; }
    public function is_paid(): bool { return $this->status === 'processing'; }
    public function get_order_number(): string { return 'NK-' . $this->id; }
    public function get_total(): string { return '610.41'; }
    public function get_currency(): string { return 'MXN'; }
    public function get_customer_user_agent(): string { return 'test-browser'; }
    public function get_customer_ip_address(): string { return ''; }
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
$jobs = $requests = $replies = $warnings = [];
$_SERVER['HTTP_USER_AGENT'] = 'checkout-browser';
$_COOKIE = ['nakama_marketing_consent' => 'accepted', '_fbp' => 'fb.1.1770000000000.12345'];

fire_hook('woocommerce_checkout_create_order', $orders[115]);
fire_hook('woocommerce_order_status_on-hold', 115, $orders[115]);
expect_same([], $jobs, 'A pending transfer must never queue Purchase.');

// The webhook has no access to the customer's browser or its cookies.
$_COOKIE = [];
fire_hook('woocommerce_order_status_processing', 115, $orders[115]);
fire_hook('woocommerce_order_status_processing', 115, $orders[115]);
fire_hook('woocommerce_order_status_completed', 115, $orders[115]);
expect_same([['nakama_meta_send_purchase', [115, 0], 'nakama-meta', true]], $jobs, 'Queue only once when entering Processing.');
expect_same([], $requests, 'The status hook does not block on Meta.');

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
expect_same('https://nakamabordados.com/finalizar-compra/', $event['event_source_url'], 'Do not send the order key to Meta.');
expect_same(['100', '20'], $event['custom_data']['content_ids'], 'Use variation IDs and omit the quote placeholder.');
expect_same(610.41, $event['custom_data']['value'], 'Use the actual order total.');
expect_same('Bearer stub-token', $requests[0][2], 'Only the server request receives the access token.');
expect_same(false, nakama_meta_purchase_can_fallback($orders[115]), 'Successful server events never fall back to the browser.');

$_COOKIE = ['nakama_marketing_consent' => 'accepted'];
fire_hook('woocommerce_store_api_checkout_order_processed', $orders[116]);
$_COOKIE = [];
fire_hook('woocommerce_before_pay_action', $orders[116]);
fire_hook('woocommerce_order_status_processing', 116, $orders[116]);
expect_same(2, count($jobs), 'A customer without marketing consent no longer has an eligible event.');

$_COOKIE = ['nakama_marketing_consent' => 'accepted'];
fire_hook('woocommerce_before_pay_action', $orders[116]);
$rejectNextJob = true;
fire_hook('woocommerce_order_status_processing', 116, $orders[116]);
expect_same('', $orders[116]->get_meta('_nakama_meta_purchase_time'), 'A failed enqueue leaves the order eligible on the next transition.');
fire_hook('woocommerce_order_status_processing', 116, $orders[116]);
expect_same(['nakama_meta_send_purchase', [116, 0], 'nakama-meta', true], $jobs[2], 'A later transition can recover the failed enqueue.');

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

// Even if a token appears valid locally, Meta can reject it after the transition.
$replies = [['status' => 401, 'body' => '{"error":{"code":190}}']];
fire_hook('nakama_meta_send_purchase', 116, 0);
expect_same(true, nakama_meta_purchase_can_fallback($orders[116]), 'An invalid token enables the fallback for a recently processed order.');
expect_same('Bearer woo-test-token', $requests[2][2], 'Send with the re-used token, without exposing it to the browser.');
$orders[116]->status = 'on-hold';
expect_same(false, nakama_meta_purchase_can_fallback($orders[116]), 'Fallback must be off while the order is pending.');

WC_Facebookcommerce_Pixel::$token = '';
FakeMetaWordPressOptions::$token = '';
$legacy = new WC_Order(117);
expect_same(false, nakama_meta_purchase_can_fallback($legacy), 'Do not re-report orders from before the rollout.');
fire_hook('woocommerce_checkout_create_order', $legacy);
fire_hook('woocommerce_order_status_processing', 117, $legacy);
expect_same(3, count($jobs), 'A missing token does not enqueue a request that cannot be sent.');
expect_same(true, nakama_meta_purchase_can_fallback($legacy), 'A newly processed order stays measurable without a token.');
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

echo "Nakama Meta Purchase tests passed.\n";
}
