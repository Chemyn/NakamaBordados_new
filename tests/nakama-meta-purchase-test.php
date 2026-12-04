<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('NAKAMA_META_CAPI_ACCESS_TOKEN', 'stub-token');

function add_action(string $hook, string $callback, int $priority = 10, int $argc = 1): void {
    $GLOBALS['metaHooks'][$hook] = [$callback, $argc];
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
    $GLOBALS['requests'][] = [$url, json_decode($args['body'], true, flags: JSON_THROW_ON_ERROR)];
    return array_shift($GLOBALS['replies']);
}

class WP_Error {}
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
    public function __construct(private int $id) {}
    public function get_id(): int { return $this->id; }
    public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
    public function update_meta_data(string $key, mixed $value): void { $this->meta[$key] = $value; }
    public function delete_meta_data(string $key): void { unset($this->meta[$key]); }
    public function save_meta_data(): void {}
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

echo "Nakama Meta Purchase tests passed.\n";
