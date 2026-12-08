<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('MB_IN_BYTES', 1048576);
define('COOKIEPATH', '/');
define('COOKIE_DOMAIN', '');

$actions = [];
$filters = [];
$registeredRestRoutes = [];
$registeredGraphqlFields = [];
$testWooEndpoint = '';
$firedActions = [];
$testNativeCoupons = [
    'RECUPERA20' => ['id' => 20, 'valid' => true, 'type' => 'percent', 'amount' => 20.0],
    'COLLIDE15' => ['id' => 21, 'valid' => true, 'type' => 'percent', 'amount' => 15.0],
];
function is_admin(): bool { return false; }

function add_action(...$args): void {
    global $actions;
    $actions[$args[0]][] = $args[1];
}
function add_filter(...$args): void {
    global $filters;
    $filters[$args[0]][] = $args[1];
}
function do_action(string $hook, mixed ...$args): void {
    global $firedActions;
    $firedActions[$hook][] = $args;
}
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
    global $filters;
    foreach ($filters[$hook] ?? [] as $callback) {
        $value = $callback($value, ...$args);
    }
    return $value;
}
function register_rest_route(string $namespace, string $route, array $args): void {
    global $registeredRestRoutes;
    $registeredRestRoutes[$namespace . $route] = $args;
}
function register_graphql_field(string $typeName, string $fieldName, array $config): void {
    global $registeredGraphqlFields;
    $registeredGraphqlFields[$typeName][$fieldName] = $config;
}

function sanitize_text_field(mixed $value): string { return trim((string) $value); }
function sanitize_textarea_field(mixed $value): string { return trim((string) $value); }
function sanitize_email(mixed $value): string { return trim((string) $value); }
function absint(mixed $value): int { return abs((int) $value); }
function get_option(string $key, mixed $default = false): mixed {
    global $testOptions;
    if (array_key_exists($key, $testOptions)) return $testOptions[$key];
    return match ($key) {
        'nakama_quote_folio_counter' => 9999,
        'woocommerce_currency' => 'MXN',
        'nakama_quote_product_id' => 777,
        default => $default,
    };
}
function update_option(string $key, mixed $value, bool $autoload = true): bool {
    global $testOptions;
    $testOptions[$key] = $value;
    return true;
}
function get_transient(string $key): mixed {
    global $testTransients;
    return $testTransients[$key] ?? false;
}
function set_transient(string $key, mixed $value, int $expiration): bool {
    global $testTransients;
    $testTransients[$key] = $value;
    return true;
}
function wp_remote_get(string $url, array $args = []): mixed {
    global $testRemoteResponse;
    return $testRemoteResponse;
}
function wp_remote_retrieve_body(mixed $response): string {
    return is_array($response) ? (string) ($response['body'] ?? '') : '';
}
function get_post_status(int $id): string { return 'publish'; }
function wc_get_orders(array $args): array {
    global $testPendingOrders, $testQuoteLookup;
    if (($args['meta_query'][0]['key'] ?? '') === '_nakama_quote_folio') {
        return $testQuoteLookup ?? [];
    }
    return isset($args['customer_id']) ? $testPendingOrders : [];
}
function get_current_user_id(): int {
    global $testCurrentUserId;
    return $testCurrentUserId;
}
function get_user_by(string $field, mixed $value): mixed { return false; }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function rest_ensure_response(mixed $value): FakeResponse { return new FakeResponse($value); }
function wp_unslash(mixed $value): mixed { return $value; }
function wp_update_user(array $data): int|WP_Error {
    global $testUserUpdate, $testUser;
    $testUserUpdate = $data;
    if (isset($data['first_name'])) $testUser->first_name = $data['first_name'];
    if (isset($data['last_name'])) $testUser->last_name = $data['last_name'];
    return (int) $data['ID'];
}
function get_userdata(int $id): object {
    global $testUser;
    return $testUser;
}
function wp_clear_auth_cookie(): void {
    global $testClearedAuthCookie;
    $testClearedAuthCookie = true;
}
function wp_set_current_user(int $id): void {
    global $testCurrentUserId;
    $testCurrentUserId = $id;
}
function home_url(string $path = ''): string { return 'https://example.test' . $path; }
function wp_parse_url(string $url, int $component): mixed { return parse_url($url, $component); }
function esc_url(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_html(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function wp_strip_all_tags(mixed $value): string { return strip_tags((string) $value); }
function add_query_arg(array $args, string $url): string {
    return $url . '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986);
}
function wc_add_notice(string $message, string $type = 'success'): void {
    global $testNotices;
    $testNotices[] = ['message' => $message, 'type' => $type];
}
function is_wc_endpoint_url(string $endpoint = ''): bool {
    global $testWooEndpoint;
    return $endpoint === $testWooEndpoint;
}
function wc_get_order(int $id): mixed {
    global $ordersById;
    return $ordersById[$id] ?? false;
}

class WP_REST_Request {
    public function __construct(private array $params = [], private string $method = 'GET') {}
    public function get_json_params(): array { return $this->params; }
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    public function get_method(): string { return $this->method; }
}
class WP_User {}
class WC_Abstract_Order {}
class WC_Order extends WC_Abstract_Order {}
class WP_Error {}

final class WC_Coupon {
    private array $coupon;

    public function __construct(string $code) {
        global $testNativeCoupons;
        $this->coupon = $testNativeCoupons[strtoupper(trim($code))] ?? [];
    }

    public function get_id(): int { return (int) ($this->coupon['id'] ?? 0); }
    public function is_valid(): bool { return (bool) ($this->coupon['valid'] ?? false); }
    public function get_usage_count(): int { return 0; }
    public function get_usage_limit(): int { return 0; }
    public function get_discount_type(): string { return (string) ($this->coupon['type'] ?? 'fixed_cart'); }
    public function get_amount(): float { return (float) ($this->coupon['amount'] ?? 0); }
    public function get_free_shipping(): bool { return false; }
    public function get_minimum_amount(): string { return ''; }
}

final class WC_Customer {
    public function __construct(private int $id) {}
    private function set(string $key, string $value): void {
        global $testCustomerData;
        $testCustomerData[$key] = $value;
    }
    private function get(string $key): string {
        global $testCustomerData;
        return (string) ($testCustomerData[$key] ?? '');
    }
    public function set_billing_phone(string $value): void { $this->set('billing_phone', $value); }
    public function set_shipping_address_1(string $value): void { $this->set('shipping_address_1', $value); }
    public function set_shipping_address_2(string $value): void { $this->set('shipping_address_2', $value); }
    public function set_shipping_city(string $value): void { $this->set('shipping_city', $value); }
    public function set_shipping_state(string $value): void { $this->set('shipping_state', $value); }
    public function set_shipping_postcode(string $value): void { $this->set('shipping_postcode', $value); }
    public function set_shipping_country(string $value): void { $this->set('shipping_country', $value); }
    public function get_billing_phone(): string { return $this->get('billing_phone'); }
    public function get_shipping_address_1(): string { return $this->get('shipping_address_1'); }
    public function get_shipping_address_2(): string { return $this->get('shipping_address_2'); }
    public function get_shipping_city(): string { return $this->get('shipping_city'); }
    public function get_shipping_state(): string { return $this->get('shipping_state'); }
    public function get_shipping_postcode(): string { return $this->get('shipping_postcode'); }
    public function get_shipping_country(): string { return $this->get('shipping_country'); }
    public function save(): void {}
}

final class WC_Order_Item_Fee {
    public function set_name(string $name): void {}
    public function set_amount(float|int $amount): void {}
    public function set_total(float|int $total): void {}
}

final class FakeResponse {
    public array $headers = [];
    public function __construct(public mixed $data) {}
    public function header(string $key, string $value): void { $this->headers[$key] = $value; }
}

final class FakeFee {
    public function __construct(private string $name) {}

    public function get_name(): string {
        return $this->name;
    }
}

final class FakeOrder extends WC_Order {
    public function __construct(
        private array $meta = [],
        private string $status = 'pending',
        private bool $needsPayment = true,
        private mixed $total = '100.00',
        private string $currency = 'MXN',
        private array $fees = [],
        private string $paymentMethod = '',
        private int $id = 1,
        private string $orderKey = 'wc_order_test',
        private string $orderNumber = '1',
        private string $paymentTitle = 'Método de prueba',
        private string $firstName = 'Cliente',
        private bool $paid = false,
        private int $customerId = 0,
        private array $lineItems = [],
    ) {}

    public function get_meta(string $key): mixed {
        return $this->meta[$key] ?? '';
    }

    public function get_status(): string {
        return $this->status;
    }

    public function needs_payment(): bool {
        return $this->needsPayment;
    }

    public function get_total(): mixed {
        return $this->total;
    }

    public function get_currency(): string {
        return $this->currency;
    }

    public function get_payment_method(): string {
        return $this->paymentMethod;
    }

    public function get_id(): int {
        return $this->id;
    }

    public function get_customer_id(): int { return $this->customerId; }
    public function get_checkout_payment_url(): string { return 'https://example.test/order-pay/' . $this->id; }

    public function get_order_key(): string {
        return $this->orderKey;
    }

    public function is_paid(): bool {
        return $this->paid;
    }

    public function get_order_number(): string { return $this->orderNumber; }
    public function get_payment_method_title(): string { return $this->paymentTitle; }
    public function get_billing_first_name(): string { return $this->firstName; }
    public function get_date_created(): object {
        return new class {
            public function date(string $format): string { return '2026-09-09T12:00:00+00:00'; }
        };
    }

    public function get_items(string $type = ''): array {
        return match ($type) {
            'fee' => $this->fees,
            'line_item' => $this->lineItems,
            default => [],
        };
    }
}

final class FakeCreatedOrder extends WC_Abstract_Order {
    public array $meta = [];

    public function add_item(WC_Order_Item_Fee $fee): void {}
    public function set_billing_first_name(string $value): void {}
    public function set_billing_last_name(string $value): void {}
    public function set_billing_email(string $value): void {}
    public function set_billing_phone(string $value): void {}
    public function set_currency(string $value): void {}
    public function update_meta_data(string $key, mixed $value): void { $this->meta[$key] = $value; }
    public function add_order_note(string $note): void {}
    public function calculate_totals(): void {}
    public function set_status(string $status, string $note = ''): void {}
    public function save(): void {}
    public function get_id(): int { return 501; }
}

$createdOrder = new FakeCreatedOrder();
$testOptions = [];
$testTransients = [];
$testRemoteResponse = new WP_Error();
$testCurrentUserId = 0;
$testClearedAuthCookie = false;
$testUserUpdate = [];
$testUser = (object) ['first_name' => 'Monkey D.', 'last_name' => 'Luffy'];
$testCustomerData = [
    'billing_phone' => '6621234567',
    'shipping_address_1' => '',
    'shipping_address_2' => '',
    'shipping_city' => '',
    'shipping_state' => '',
    'shipping_postcode' => '',
    'shipping_country' => '',
];
function wc_create_order(array $args): FakeCreatedOrder {
    global $createdOrder;
    return $createdOrder;
}

final class FakeCart {
    public int $addCalls = 0;
    public int $removeCouponCalls = 0;
    public array $appliedCoupons = [];
    public array $items = ['existing-product' => ['quantity' => 2]];

    public function add_to_cart(...$args): string {
        $this->addCalls++;
        $this->items['quote-cart-key'] = $args[4] + ['quantity' => 1];
        return 'quote-cart-key';
    }

    public function get_cart(): array { return $this->items; }
    public function is_empty(): bool { return $this->items === []; }
    public function empty_cart(): void { $this->items = []; }
    public function remove_cart_item(string $key): void { unset($this->items[$key]); }
    public function set_quantity(string $key, int $quantity, bool $refresh): void {
        $this->items[$key]['quantity'] = $quantity;
    }
    public function remove_coupons(): void {
        $this->removeCouponCalls++;
        $this->appliedCoupons = [];
    }
    public function apply_coupon(string $code): bool {
        $this->appliedCoupons[] = $code;
        return true;
    }
}

final class FakeWooCommerce {
    public function __construct(public FakeCart $cart) {}
}

final class FakeErrors {
    public array $codes = [];
    public function add(string $code, string $message): void { $this->codes[] = $code; }
}

final class FakeLineItem {
    public array $meta = [];

    public function __construct(private int $productId = 0, private int $variationId = 0, private int $quantity = 1) {}

    public function get_product_id(): int { return $this->productId; }
    public function get_variation_id(): int { return $this->variationId; }
    public function get_quantity(): int { return $this->quantity; }

    public function add_meta_data(string $key, mixed $value, bool $unique): void {
        $this->meta[$key] = $value;
    }

    public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
}

final class FakeCheckoutOrder {
    public function __construct(private array $items) {}
    public function get_items(string $type = ''): array { return $this->items; }
}

final class FakeTransferSource extends WC_Abstract_Order {
    public string $status = 'pending';
    public array $meta = [];

    public function get_meta(string $key): mixed { return $this->meta[$key] ?? ''; }
    public function get_items(string $type = ''): array { return []; }
    public function get_status(): string { return $this->status; }
    public function needs_payment(): bool { return true; }
    public function get_total(): string { return '100.00'; }
    public function get_currency(): string { return 'MXN'; }
    public function has_status(string $status): bool { return $this->status === $status; }
    public function add_order_note(string $note): void {}
    public function save(): void {}
    public function delete_meta_data(string $key): void { unset($this->meta[$key]); }
    public function update_meta_data(string $key, mixed $value): void { $this->meta[$key] = $value; }
    public function update_status(string $status, string $note = ''): void { $this->status = $status; }
}

$fakeCart = new FakeCart();
$testPendingOrders = [];
$fakeWooCommerce = new FakeWooCommerce($fakeCart);
$ordersById = [];
$testNotices = [];
function WC(): FakeWooCommerce {
    global $fakeWooCommerce;
    return $fakeWooCommerce;
}

function assert_same(mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "%s\nExpected: %s\nActual: %s",
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

require dirname(__DIR__) . '/nakama-checkout-tools.php';

$filters['nakama_resolve_manual_discount_code'][] = static function (array $result, string $code): array {
    $code = strtoupper(trim($code));
    if ($code === 'MANUAL15' || $code === 'COLLIDE15' || $code === 'AUTO10') {
        return [
            'handled' => true,
            'valid' => true,
            'kind' => 'nakama_manual',
            'code' => $code,
            'selection_key' => $code === 'MANUAL15'
                ? 'public_code:manual-combo'
                : ($code === 'AUTO10' ? 'public_code:automatic' : 'public_code:collision'),
            'allow_modifiers' => true,
            'message' => 'Código reconocido.',
        ];
    }
    return $result;
};

$manualResponse = nakama_check_coupon_logic(new WP_REST_Request(['code' => ' manual15 ']));
assert_same(
    [
        'valid' => true,
        'kind' => 'nakama_manual',
        'code' => 'MANUAL15',
        'selection_key' => 'public_code:manual-combo',
        'allow_modifiers' => true,
        'message' => 'Código reconocido.',
    ],
    $manualResponse instanceof FakeResponse ? $manualResponse->data : null,
    'The public resolver returns a typed manual Nakama result without an amount.'
);
assert_same(
    'no-store, no-cache, must-revalidate, max-age=0',
    $manualResponse instanceof FakeResponse ? ($manualResponse->headers['Cache-Control'] ?? null) : null,
    'Promotional-code validation responses cannot be reused after an administrator changes a code.'
);
assert_same(
    'no-cache',
    $manualResponse instanceof FakeResponse ? ($manualResponse->headers['X-LiteSpeed-Cache-Control'] ?? null) : null,
    'LiteSpeed cannot cache a promotional-code validation result.'
);

$nativeResponse = nakama_check_coupon_logic(new WP_REST_Request(['code' => ' recupera20 ']));
assert_same('native_coupon', $nativeResponse instanceof FakeResponse ? ($nativeResponse->data['kind'] ?? null) : null, 'Native WooCommerce coupons keep a distinct response kind.');
assert_same('RECUPERA20', $nativeResponse instanceof FakeResponse ? ($nativeResponse->data['code'] ?? null) : null, 'Native coupon responses return the normalized code.');

$automaticResponse = nakama_check_coupon_logic(new WP_REST_Request(['code' => 'AUTO10']));
assert_same(true, $automaticResponse instanceof FakeResponse ? ($automaticResponse->data['valid'] ?? false) : false, 'An active automatic Nakama promotion can also be entered explicitly.');
assert_same('public_code:automatic', $automaticResponse instanceof FakeResponse ? ($automaticResponse->data['selection_key'] ?? null) : null, 'Typed automatic promotions keep their server selection key.');

$collisionResponse = nakama_check_coupon_logic(new WP_REST_Request(['code' => 'COLLIDE15']));
assert_same(false, $collisionResponse instanceof FakeResponse ? ($collisionResponse->data['valid'] ?? true) : true, 'A code shared by Nakama and WooCommerce is rejected as ambiguous.');

$nakamaBridgeCalls = 0;
$affiliateBridgeCalls = 0;
$filters['nakama_checkout_bridge_nakama_result'][] = static function (array $result, string $code) use (&$nakamaBridgeCalls): array {
    $nakamaBridgeCalls++;
    return [
        'handled' => true,
        'success' => strtoupper(trim($code)) === 'MANUAL15',
        'message' => 'El código Nakama ya no está disponible.',
    ];
};

$filters['nakama_checkout_bridge_affiliate_result'][] = static function (array $result, string $code, string $source) use (&$affiliateBridgeCalls): array {
    $affiliateBridgeCalls++;
    return [
        'handled' => true,
        'success' => $code === 'NICO' && $source === 'referral',
        'message' => 'Código de afiliado no válido.',
    ];
};
$nakamaBridgePromotion = nakama_checkout_bridge_apply_promotion([
    'nakama_code' => ' MANUAL15 ',
    'affiliate_code' => 'NICO',
    'affiliate_source' => 'referral',
    'coupon' => 'RECUPERA20',
]);
assert_same('nakama', $nakamaBridgePromotion['type'] ?? null, 'An explicit Nakama code has defensive bridge precedence.');
assert_same(true, $nakamaBridgePromotion['success'] ?? false, 'The bridge delegates Nakama validation through its neutral filter.');
assert_same(1, $nakamaBridgeCalls, 'The Nakama bridge handler runs exactly once.');
assert_same(0, $affiliateBridgeCalls, 'A lower-priority affiliate intent is ignored.');
assert_same([], $fakeCart->appliedCoupons, 'A lower-priority native coupon is ignored.');

$testNotices = [];
$invalidNakamaBridge = nakama_checkout_bridge_apply_promotion([
    'nakama_code' => 'EXPIRED',
    'affiliate_code' => 'NICO',
    'coupon' => 'RECUPERA20',
]);
assert_same(false, $invalidNakamaBridge['success'] ?? true, 'An invalid Nakama code cannot fall back to another supplied promotion.');
assert_same(0, $affiliateBridgeCalls, 'Invalid Nakama input still blocks affiliate fallback.');
assert_same([], $fakeCart->appliedCoupons, 'Invalid Nakama input still blocks coupon fallback.');

$testNotices = [];
$fakeCart->removeCouponCalls = 0;
$fakeCart->appliedCoupons = [];
$bridgePromotion = nakama_checkout_bridge_apply_promotion([
    'affiliate_code' => ' NICO ',
    'affiliate_source' => 'referral',
    'coupon' => 'RECUPERA20',
]);
assert_same('affiliate', $bridgePromotion['type'] ?? null, 'An explicit affiliate code occupies the bridge promotion slot.');
assert_same(true, $bridgePromotion['success'] ?? false, 'The bridge delegates affiliate validation through a neutral filter contract.');
assert_same([], $fakeCart->appliedCoupons, 'A native coupon is ignored when an affiliate code was explicitly supplied.');
assert_same(1, $fakeCart->removeCouponCalls, 'Affiliate checkout clears any native coupons before selecting its promotion.');

$invalidBridgePromotion = nakama_checkout_bridge_apply_promotion([
    'affiliate_code' => 'SUSPENDED',
    'affiliate_source' => 'forged',
    'coupon' => 'RECUPERA20',
]);
assert_same(false, $invalidBridgePromotion['success'] ?? true, 'A rejected affiliate cannot fall back to the supplied native coupon.');
assert_same('error', $testNotices[0]['type'] ?? null, 'An invalid affiliate produces a recoverable WooCommerce notice.');

$fakeCart->appliedCoupons = ['RECUPERA20'];
$firedActions = [];
$emptyBridgePromotion = nakama_checkout_bridge_apply_promotion([]);
assert_same('none', $emptyBridgePromotion['type'] ?? null, 'An empty bridge carries no primary promotion.');
assert_same([], $fakeCart->appliedCoupons, 'An empty bridge clears a stale native coupon.');
assert_same(1, count($firedActions['nakama_checkout_bridge_clear_promotion'] ?? []), 'An empty bridge clears plugin-owned promotion state.');

foreach ($actions['rest_api_init'] ?? [] as $registerRestRoutes) {
    $registerRestRoutes();
}

assert_same(
    'nakama_update_account_profile',
    $registeredRestRoutes['nakama/v1/account/profile']['callback'] ?? null,
    'The authenticated account profile route is registered.'
);

$testCurrentUserId = 42;
$profileResponse = nakama_update_account_profile(new WP_REST_Request([
    'firstName' => '  Nico  ',
    'lastName' => '  Robin  ',
    'billingPhone' => '  662 555 0101  ',
    'email' => 'attacker@example.test',
    'role' => 'administrator',
    'shipping' => [
        'address1' => '  Going Merry 42  ',
        'address2' => '  Muelle 3  ',
        'city' => '  Water 7  ',
        'state' => '  Grand Line  ',
        'postcode' => '  85000  ',
        'country' => '  mx  ',
    ],
]));
assert_same(
    ['ID' => 42, 'first_name' => 'Nico', 'last_name' => 'Robin'],
    $testUserUpdate,
    'Profile updates whitelist names and never accept email or role.'
);
assert_same(
    [
        'firstName' => 'Nico',
        'lastName' => 'Robin',
        'billingPhone' => '662 555 0101',
        'shipping' => [
            'address1' => 'Going Merry 42',
            'address2' => 'Muelle 3',
            'city' => 'Water 7',
            'state' => 'Grand Line',
            'postcode' => '85000',
            'country' => 'MX',
        ],
    ],
    $profileResponse instanceof FakeResponse ? ($profileResponse->data['profile'] ?? null) : null,
    'The profile endpoint returns the canonical saved customer data.'
);

$testClearedAuthCookie = false;
nakama_logout_session();
assert_same(true, $testClearedAuthCookie, 'Signing out clears the WordPress authentication cookie.');
$testCurrentUserId = 0;

$testOptions['woocommerce_bacs_accounts'] = [[
    'account_name' => 'Nakama Bordados',
    'bank_name' => 'Banco de prueba',
    'account_number' => '1234567890',
    'iban' => '',
    'bic' => '',
    'sort_code' => '',
]];
$testOptions['woocommerce_bacs_settings'] = [
    'instructions' => '<strong>Incluye tu número de pedido como referencia.</strong>',
];
$confirmationOrder = new FakeOrder(
    status: 'on-hold',
    needsPayment: true,
    total: '610.41',
    currency: 'MXN',
    paymentMethod: 'bacs',
    id: 115,
    orderKey: 'wc_order_secret',
    orderNumber: '115',
    paymentTitle: 'Transferencia bancaria',
    firstName: 'Samantha'
);
$ordersById[115] = $confirmationOrder;

$returnUrlFilter = $filters['woocommerce_get_return_url'][0] ?? null;
assert_same(
    'https://example.test/pedido-confirmado/order-received/#order=115&key=wc_order_secret',
    is_callable($returnUrlFilter)
        ? $returnUrlFilter('https://example.test/finalizar-compra/order-received/115/', $confirmationOrder)
        : null,
    'Every payment gateway returns to the headless order confirmation page with the Meta conversion marker.'
);

$confirmationResponse = nakama_get_order_confirmation(
    new WP_REST_Request(['order' => 115, 'key' => 'wc_order_secret'])
);
assert_same(
    [
        'orderNumber' => '115',
        'status' => 'on-hold',
        'isPaid' => false,
        'total' => '610.41',
        'currency' => 'MXN',
        'contentIds' => array(),
        'metaPurchaseBrowserFallback' => false,
        'dateCreated' => '2026-09-09T12:00:00+00:00',
        'paymentMethod' => 'bacs',
        'paymentTitle' => 'Transferencia bancaria',
        'firstName' => 'Samantha',
        'transferInstructions' => 'Incluye tu número de pedido como referencia.',
        'bankAccounts' => [[
            'accountName' => 'Nakama Bordados',
            'bankName' => 'Banco de prueba',
            'accountNumber' => '1234567890',
            'iban' => '',
            'bic' => '',
            'sortCode' => '',
        ]],
    ],
    $confirmationResponse instanceof FakeResponse ? $confirmationResponse->data : null,
    'A valid order key exposes only the confirmation details needed by the headless page.'
);
assert_same(
    true,
    nakama_get_order_confirmation(new WP_REST_Request(['order' => 115, 'key' => 'wrong'])) instanceof WP_Error,
    'The confirmation endpoint rejects an invalid order key.'
);
nakama_get_order_confirmation(new WP_REST_Request(['order' => 115, 'key' => 'wc_order_secret'], 'HEAD'));
assert_same(
    [[$confirmationOrder]],
    $firedActions['nakama_order_confirmation_viewed'] ?? [],
    'Only the GET with a valid order key announces a confirmation view.'
);
assert_same(
    'https://example.test/pedido-confirmado/order-received/#order=115&key=wc_order_secret',
    nakama_legacy_confirmation_destination(115, 'wc_order_secret'),
    'A direct visit to the legacy WooCommerce thank-you URL can return to the headless page.'
);
assert_same(
    '',
    nakama_legacy_confirmation_destination(115, 'wrong'),
    'The legacy redirect never forwards an invalid order key.'
);

$testTransients = [];
$testRemoteResponse = ['body' => json_encode(['result' => 'success', 'rates' => ['USD' => 0.05]])];
$liveRate = nakama_get_usd_rate_details();
assert_same('live', $liveRate['source'] ?? null, 'A successful provider response is identified as live.');
assert_same(
    $liveRate['rate'] ?? null,
    $testOptions['nakama_last_valid_usd_rate_v1']['rate'] ?? null,
    'Every successful exchange rate is persisted beyond the short transient cache.'
);

$testTransients = [];
$testRemoteResponse = new WP_Error();
$testOptions['nakama_last_valid_usd_rate_v1'] = ['rate' => 0.057, 'updated_at' => 1700000000];
$staleRate = nakama_get_usd_rate_details();
assert_same(
    ['rate' => 0.057, 'source' => 'stale', 'updated_at' => 1700000000],
    $staleRate,
    'The endpoint keeps serving the last known good rate when the provider is down.'
);

assert_same(
    ['eligible' => false, 'code' => 'invalid_order'],
    nakama_quote_payment_eligibility(false),
    'A missing WooCommerce order fails closed with a stable code.'
);

$order = new FakeOrder(meta: ['_nakama_quote_request' => 'yes']);
assert_same(
    ['eligible' => true, 'code' => 'eligible'],
    nakama_quote_payment_eligibility($order),
    'An explicitly marked pending quote with a positive MXN total is eligible.'
);

$legacyOrder = new FakeOrder(
    meta: ['_nakama_quote_folio' => 'NK-1234'],
    fees: [new FakeFee('Cotización NK-1234 — 20 playeras')]
);
assert_same(
    ['eligible' => true, 'code' => 'eligible'],
    nakama_quote_payment_eligibility($legacyOrder),
    'An unambiguous legacy quote signature remains eligible.'
);

$onHoldOrder = new FakeOrder(
    meta: ['_nakama_quote_request' => 'yes'],
    status: 'on-hold',
    needsPayment: false
);
assert_same(
    ['eligible' => true, 'code' => 'eligible'],
    nakama_quote_payment_eligibility($onHoldOrder),
    'A priced original quote left on hold by the workshop remains payable.'
);

$onHoldBacsOrder = new FakeOrder(
    meta: ['_nakama_quote_request' => 'yes'],
    status: 'on-hold',
    needsPayment: false,
    paymentMethod: 'bacs'
);
assert_same(
    ['eligible' => false, 'code' => 'not_payable_status'],
    nakama_quote_payment_eligibility($onHoldBacsOrder),
    'An on-hold quote with a payment method already selected is not charged again.'
);

$paidOrder = new FakeOrder(
    meta: ['_nakama_quote_request' => 'yes'],
    needsPayment: false
);
assert_same(
    ['eligible' => false, 'code' => 'not_payable_status'],
    nakama_quote_payment_eligibility($paidOrder),
    'WooCommerce must still consider the quote payable.'
);

foreach ([0, -1, '', 'not-a-number', NAN, INF] as $invalidTotal) {
    $invalidPriceOrder = new FakeOrder(
        meta: ['_nakama_quote_request' => 'yes'],
        total: $invalidTotal
    );
    assert_same(
        ['eligible' => false, 'code' => 'invalid_price'],
        nakama_quote_payment_eligibility($invalidPriceOrder),
        'A quote total must be numeric, finite, and greater than zero.'
    );
}

$unsupportedCurrencyOrder = new FakeOrder(
    meta: ['_nakama_quote_request' => 'yes'],
    currency: 'EUR'
);
assert_same(
    ['eligible' => false, 'code' => 'unsupported_currency'],
    nakama_quote_payment_eligibility($unsupportedCurrencyOrder),
    'Only quote currencies supported by the checkout are eligible.'
);

$derivedOrder = new FakeOrder(meta: [
    '_nakama_quote_request' => 'yes',
    '_nakama_quote_folio' => 'NK-1234',
    '_nakama_quote_source_order' => '99',
]);
assert_same(
    ['eligible' => false, 'code' => 'not_quote'],
    nakama_quote_payment_eligibility($derivedOrder),
    'A derived order is denied even if the request marker is copied accidentally.'
);

$ordinaryBacsOrder = new FakeOrder(paymentMethod: 'bacs');
assert_same(
    ['eligible' => false, 'code' => 'not_quote'],
    nakama_quote_payment_eligibility($ordinaryBacsOrder),
    'An ordinary payable BACS order is not a quote request.'
);

$failedUsdBacsQuote = new FakeOrder(
    meta: ['_nakama_quote_request' => 'yes'],
    status: 'failed',
    currency: 'USD',
    paymentMethod: 'bacs'
);
assert_same(
    ['eligible' => true, 'code' => 'eligible'],
    nakama_quote_payment_eligibility($failedUsdBacsQuote),
    'A failed USD quote remains eligible even if its payment method is BACS.'
);

$ambiguousLegacyOrder = new FakeOrder(meta: ['_nakama_quote_folio' => 'NK-1234']);
assert_same(
    ['eligible' => false, 'code' => 'not_quote'],
    nakama_quote_payment_eligibility($ambiguousLegacyOrder),
    'A folio without the strict legacy fee signature fails closed.'
);

$quoteRequest = new WP_REST_Request([
    'folio' => 'NK-1234',
    'name' => 'Monkey D Luffy',
    'email' => 'luffy@example.com',
]);
nakama_create_quote_order($quoteRequest);
assert_same(
    'yes',
    $createdOrder->meta['_nakama_quote_request'] ?? null,
    'Every newly created quote request receives the HPOS-safe provenance marker.'
);
assert_same(
    [[$createdOrder, 'NK-1234']],
    $firedActions['nakama_quote_request_submitted'] ?? [],
    'A valid submission announces its saved order and folio once.'
);
$testQuoteLookup = [$createdOrder];
nakama_create_quote_order($quoteRequest);
nakama_create_quote_order(new WP_REST_Request(['folio' => 'invalid']));
$testQuoteLookup = [];
assert_same(
    [[$createdOrder, 'NK-1234']],
    $firedActions['nakama_quote_request_submitted'],
    'A duplicated folio and an invalid request never announce a new submission.'
);

$ordersById[77] = new FakeOrder(
    paymentMethod: 'bacs',
    id: 77,
    orderKey: 'wc_order_valid'
);
$ordinaryAddResult = nakama_add_quote_to_wc_cart(77, 'wc_order_valid');
assert_same(
    false,
    true === $ordinaryAddResult,
    'A normal BACS order with a valid key is rejected by the cart boundary.'
);
assert_same(
    0,
    $fakeCart->addCalls,
    'Rejecting a normal order does not create a quote placeholder.'
);

$fakeCart->items = ['physical-product' => ['quantity' => 1]];
$failedMixedBatch = function_exists('nakama_add_quote_batch_to_wc_cart')
    ? nakama_add_quote_batch_to_wc_cart('77:wc_order_valid')
    : ['ok' => true];
assert_same(
    false,
    $failedMixedBatch['ok'] ?? true,
    'A mixed checkout is rejected when any requested quote cannot be added.'
);
assert_same(
    [],
    $fakeCart->items,
    'A rejected quote clears the rebuilt WooCommerce cart instead of continuing with products only.'
);

$cartBeforeDirectRejection = $fakeCart->items;
$directResult = nakama_prepare_quote_only_cart(77, 'wc_order_valid');
assert_same(
    false,
    true === $directResult,
    'The direct pay-quote boundary rejects a normal order.'
);
assert_same(
    $cartBeforeDirectRejection,
    $fakeCart->items,
    'A rejected direct pay-quote request leaves the existing WooCommerce cart untouched.'
);

$ordersById[88] = new FakeOrder(
    meta: [
        '_nakama_quote_request' => 'yes',
        '_nakama_quote_folio' => 'NK-8800',
        '_nakama_quote_pdf_url' => 'https://example.test/quote.pdf',
    ],
    id: 88,
    orderKey: 'wc_order_quote'
);
$fakeCart->items = ['existing-product' => ['quantity' => 2]];
$fakeCart->addCalls = 0;
assert_same(
    true,
    nakama_prepare_quote_only_cart(88, 'wc_order_quote'),
    'An eligible direct quote enters the quote-only cart.'
);
assert_same(
    ['quote-cart-key'],
    array_keys($fakeCart->items),
    'A successful direct quote replaces prior cart lines only after it was added.'
);

$eligibleLineItem = new FakeLineItem();
assert_same(
    true,
    nakama_populate_quote_order_line_item($eligibleLineItem, [
        'nakama_quote_order_id' => 88,
        'nakama_quote_folio' => 'NK-forged',
    ]),
    'An eligible source can populate the derived line item.'
);
assert_same(
    [
        '_nakama_quote_source_order' => 88,
        'Folio' => 'NK-8800',
        '_nakama_quote_pdf_url' => 'https://example.test/quote.pdf',
    ],
    $eligibleLineItem->meta,
    'Folio and optional PDF are read from the eligible WooCommerce source, not cart input.'
);

assert_same(
    true,
    nakama_graphql_order_quote_payment_eligible($order),
    'The WPGraphQL resolver exposes the central eligibility decision.'
);
assert_same(
    false,
    nakama_graphql_order_quote_payment_eligible($ordinaryBacsOrder),
    'The WPGraphQL resolver fails closed for an ordinary BACS order.'
);
foreach ($actions['graphql_register_types'] ?? [] as $registerGraphqlTypes) {
    $registerGraphqlTypes();
}
assert_same(
    ['non_null' => 'Boolean'],
    $registeredGraphqlFields['Order']['nakamaQuotePaymentEligible']['type'] ?? null,
    'The WPGraphQL payment eligibility field is a non-null Boolean.'
);

$GLOBALS['nakama_in_email'] = true;
assert_same(
    'https://example.test/mi-cuenta/',
    nakama_quote_email_payment_url('https://example.test/native-pay', $order),
    'Eligible quote email payment links lead to the headless account flow.'
);
assert_same(
    'https://example.test/native-pay',
    nakama_quote_email_payment_url('https://example.test/native-pay', $ordinaryBacsOrder),
    'Ordinary order email payment links remain native.'
);

$fakeCart->items = [
    'ordinary-as-quote' => [
        'quantity' => 1,
        'nakama_quote_order_id' => 77,
        'nakama_quote_folio' => 'NK-forged',
    ],
];
nakama_revalidate_quote_cart();
assert_same(
    [],
    $fakeCart->items,
    'Cart and checkout revalidation remove a normal order stored as a quote item.'
);

$fakeCart->items = [
    'ordinary-at-checkout' => [
        'quantity' => 1,
        'nakama_quote_order_id' => 77,
    ],
];
$checkoutErrors = new FakeErrors();
nakama_validate_quote_checkout([], $checkoutErrors);
assert_same(
    ['nakama_quote_invalid'],
    $checkoutErrors->codes,
    'Pre-checkout validation blocks order creation when every quote source is invalid.'
);

$ordinaryLineItem = new FakeLineItem();
assert_same(
    false,
    nakama_populate_quote_order_line_item($ordinaryLineItem, ['nakama_quote_order_id' => 77]),
    'Checkout refuses to transfer quote metadata from an ordinary order.'
);
assert_same(
    [],
    $ordinaryLineItem->meta,
    'Rejected sources cannot transfer folio or PDF metadata.'
);

$ordinaryTransferSource = new FakeTransferSource();
$ordersById[91] = $ordinaryTransferSource;
$ordinarySourceItem = new FakeLineItem();
$ordinarySourceItem->meta['_nakama_quote_source_order'] = 91;
nakama_finalize_quote_sources(700, new FakeCheckoutOrder([$ordinarySourceItem]));
assert_same(
    'pending',
    $ordinaryTransferSource->status,
    'Final checkout processing never cancels an ordinary source order.'
);
assert_same(
    [],
    $ordinaryTransferSource->meta,
    'Final checkout processing never moves folio metadata on an ordinary order.'
);

$eligibleTransferSource = new FakeTransferSource();
$eligibleTransferSource->meta = [
    '_nakama_quote_request' => 'yes',
    '_nakama_quote_folio' => 'NK-9100',
];
$ordersById[92] = $eligibleTransferSource;
$eligibleSourceItem = new FakeLineItem();
$eligibleSourceItem->meta['_nakama_quote_source_order'] = 92;
nakama_finalize_quote_sources(701, new FakeCheckoutOrder([$eligibleSourceItem]));
assert_same(
    'cancelled',
    $eligibleTransferSource->status,
    'Final checkout processing closes an eligible original quote exactly once.'
);
assert_same(
    'NK-9100',
    $eligibleTransferSource->meta['_nakama_quote_folio_ref'] ?? null,
    'Final checkout processing moves the eligible source folio to its reference metadata.'
);
assert_same(
    false,
    isset($eligibleTransferSource->meta['_nakama_quote_folio']),
    'The converted source no longer owns the folio used by the derived order.'
);

$ordersById[176] = new FakeOrder(
    id: 176,
    meta: ['_nakama_quote_folio_ref' => 'NK-176'],
    status: 'cancelled',
    orderKey: 'wc_order_original',
);
$quoteCheckoutItem = new FakeLineItem(productId: 777);
$quoteCheckoutItem->meta['_nakama_quote_source_order'] = 176;
$checkoutItems = [$quoteCheckoutItem, new FakeLineItem(productId: 900, variationId: 901, quantity: 2)];
$pendingOrder = new FakeOrder(id: 177, customerId: 42, lineItems: $checkoutItems);
$otherCustomerOrder = new FakeOrder(id: 178, customerId: 43, lineItems: $checkoutItems);
$paidOrder = new FakeOrder(id: 179, status: 'processing', needsPayment: false, customerId: 42, lineItems: $checkoutItems);
$ordinaryPendingOrder = new FakeOrder(id: 180, customerId: 42);
$testPendingOrders = [$otherCustomerOrder, $paidOrder, $pendingOrder];
$testCurrentUserId = 42;

assert_same($pendingOrder, nakama_find_pending_quote_checkout('176:wc_order_original', '901:2', 'MXN'), 'Retrying the same mixed cart resumes the order already created for this customer.');
assert_same(false, nakama_find_pending_quote_checkout('176:wc_order_original', '900:2', 'MXN'), 'Changing the variant never resumes an older order.');
assert_same(false, nakama_find_pending_quote_checkout('176:wc_order_original', '901:1', 'MXN'), 'Changing the quantity never resumes an older order.');
assert_same(false, nakama_find_pending_quote_checkout('176:wc_order_original', '901:2', 'USD'), 'Changing the currency never resumes an older order.');
assert_same(false, nakama_find_pending_quote_checkout('176:wrong_key', '901:2', 'MXN'), 'The original quote key is still required.');
assert_same('https://example.test/order-pay/177', nakama_graphql_order_quote_checkout_payment_url($pendingOrder), 'The current customer can resume a pending order from My Account.');
assert_same(null, nakama_graphql_order_quote_checkout_payment_url($otherCustomerOrder), 'A payment URL is never returned to another customer.');
assert_same(null, nakama_graphql_order_quote_checkout_payment_url($paidOrder), 'Paid orders never offer a continuation URL.');
assert_same(null, nakama_graphql_order_quote_checkout_payment_url($ordinaryPendingOrder), 'The quote action is not shown for ordinary pending orders.');
$testCurrentUserId = 0;
assert_same(false, nakama_find_pending_quote_checkout('176:wc_order_original', '901:2', 'MXN'), 'Anonymous requests cannot recover existing pending orders.');

$preparedCart = ['customer' => 42, 'products' => [901 => 2], 'quotes' => [176], 'expires' => time() + 3600];
assert_same(true, Nakama_Sales_Carts::available($preparedCart, 42), 'The assigned customer can open an active sales cart.');
assert_same(false, Nakama_Sales_Carts::available($preparedCart, 43), 'A different account cannot open a sales cart.');
assert_same(false, Nakama_Sales_Carts::available($preparedCart + ['revoked' => time()], 42), 'Revocation stops access immediately.');
assert_same(false, Nakama_Sales_Carts::available(array_replace($preparedCart, ['expires' => time()]), 42), 'An expired link cannot open a cart.');
$preparedLines = [
    ['product_id' => 900, 'variation_id' => 901, 'quantity' => 2],
    ['product_id' => 777, 'variation_id' => 0, 'nakama_quote_order_id' => 176, 'quantity' => 1],
];
assert_same(true, Nakama_Sales_Carts::matches($preparedLines, $preparedCart), 'The exact prepared variant and quote can proceed.');
assert_same(false, Nakama_Sales_Carts::matches([$preparedLines[0]], $preparedCart), 'Checkout must reject a cart that lost a quote.');

echo "PHP quote-payment and sales-cart test suite passed.\n";
