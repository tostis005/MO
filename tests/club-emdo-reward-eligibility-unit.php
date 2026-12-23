<?php
/**
 * Club EMDO cashback regression: product totals only and authenticated buyers only.
 * No WordPress database or gateway is needed for these behavioral checks.
 */
declare(strict_types=1);

define('ABSPATH', __DIR__);
define('MDO_CLUB_RELEASE_APPROVED', true);

$options = array('mdo_club_rewards_enabled' => 'yes', 'mdo_club_reward_percent' => '5');
$current_user = 0;
$orders = array();
$users = array(42 => true, 43 => true);
function get_option($key, $default = false) { global $options; return $options[$key] ?? $default; }
function get_current_user_id(): int { global $current_user; return $current_user; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function get_user_by($field, $value) { global $users; return $field === 'id' && isset($users[(int) $value]) ? (object) array('ID' => (int) $value) : false; }
function wc_get_order($id) { global $orders; return $orders[$id] ?? false; }
function WC() { global $preview_wc; return $preview_wc; }
function home_url($path) { return 'https://example.test' . $path; }
function esc_url($url) { return htmlspecialchars($url, ENT_QUOTES, 'UTF-8'); }
function wp_kses_post($html) { return $html; }
function wc_price($amount) { return '<span class="woocommerce-Price-amount amount"><bdi>' . number_format((float) $amount, 2, ',', '.') . '&nbsp;<span class="woocommerce-Price-currencySymbol">€</span></bdi></span>'; }
class WC_Order {
    private array $meta = array();
    public int $saves = 0;
    public function __construct(
        private int $id,
        private int $customer,
        private array $items,
        private bool $paid = true,
        private bool $has_paid_date = true,
        public string $billing_email = ''
    ) {}
    public function get_customer_id(): int { return $this->customer; }
    public function set_customer_id(int $id): void { $this->customer = $id; }
    public function get_id(): int { return $this->id; }
    public function is_paid(): bool { return $this->paid; }
    public function get_date_paid() { return $this->has_paid_date ? '2026-11-11' : false; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value): void { $this->meta[$key] = $value; }
    public function delete_meta_data($key): void { unset($this->meta[$key]); }
    public function save(): void { ++$this->saves; }
    public function get_items($type = ''): array { return $type === '' || $type === 'line_item' ? $this->items : array(); }
}
class RewardItem {
    public function __construct(private int $product, private float $total, private float $tax = 0, private string $kind = '') {}
    public function get_product_id(): int { return $this->product; }
    public function get_total(): float { return $this->total; }
    public function get_total_tax(): float { return $this->tax; }
    public function get_meta($name): string { return $name === '_mdo_club_kind' ? $this->kind : ''; }
}
class MDO_Club_Ledger {
    public static array $credits = array();
    public static function cents($amount): int { return (int) round((float) $amount * 100); }
    public static function money(int $cents): string { return number_format($cents / 100, 2, '.', ''); }
    public static function change(int $user, int $amount, string $event, string $kind, int $order): bool {
        if (isset(self::$credits[$event])) { return true; }
        self::$credits[$event] = compact('user', 'amount', 'kind', 'order');
        return true;
    }
}
require_once dirname(__DIR__) . '/mdo-supplier-sync/includes/class-mdo-club.php';
function check(bool $pass, string $message): void {
    if (!$pass) { throw new RuntimeException($message); }
}
function register_order(WC_Order $order): WC_Order {
    global $orders;
    $orders[$order->get_id()] = $order;
    return $order;
}
function credit_for(int $order_id): int {
    return (int) (MDO_Club_Ledger::$credits['reward:' . $order_id]['amount'] ?? 0);
}
$products = array(new RewardItem(101, 100.0, 10.0)); // Tax-inclusive product base: 110 EUR.
$shipping = 25.0; // Shipping plus its own tax (if any) must never enter the item sum.
$current_user = 42;
$logged = register_order(new WC_Order(101, 42, $products, true, true, 'buyer@example.test'));
MDO_Club::capture_reward_checkout_identity($logged);
check(42 === (int) $logged->get_meta('_mdo_club_checkout_user_id'), 'Logged-in checkout recorded');
$current_user = 0; // Asynchronous payment callbacks have no logged-in user.
MDO_Club::award_reward(101);
check(550 === credit_for(101), '5% cashback of 110 EUR is 5.50 EUR; 25 EUR shipping excluded');
check(42 === MDO_Club_Ledger::$credits['reward:101']['user'], 'Credit belongs only to the checkout account ID');
MDO_Club::award_reward(101);
check(1 === count(MDO_Club_Ledger::$credits), 'Duplicate payment/completed hooks must not credit twice');

$guest = register_order(new WC_Order(102, 0, $products, true, true, 'buyer@example.test'));
MDO_Club::capture_reward_checkout_identity($guest);
MDO_Club::award_reward(102);
check(0 === credit_for(102), 'Guest with same email as registered user receives no credit');
$guest->set_customer_id(42);
MDO_Club::award_reward(102);
check(0 === credit_for(102), 'Linking a guest order to an account afterward must not back-credit');

$unmarked = register_order(new WC_Order(103, 42, $products));
MDO_Club::award_reward(103);
check(0 === credit_for(103), 'Account-associated orders without confirmed logged-in checkout do not qualify');

$current_user = 43;
$mismatch = register_order(new WC_Order(104, 42, $products));
MDO_Club::capture_reward_checkout_identity($mismatch);
check('' === $mismatch->get_meta('_mdo_club_checkout_user_id'), 'Different logged-in account cannot stamp another account order');
MDO_Club::award_reward(104);
check(0 === credit_for(104), 'Identity mismatch has no cashback');

$current_user = 42;
$block = register_order(new WC_Order(105, 42, $products));
MDO_Club::capture_store_api_reward_checkout_identity($block);
check(1 === $block->saves, 'Store API hook persists the checkout identity before payment');
$current_user = 0;
MDO_Club::award_reward(105);
check(550 === credit_for(105), 'Store API registered checkout can be credited asynchronously');

$current_user = 42;
$draft = register_order(new WC_Order(106, 42, $products));
MDO_Club::capture_store_api_reward_checkout_identity($draft);
$current_user = 0;
MDO_Club::capture_store_api_reward_checkout_identity($draft);
check('' === $draft->get_meta('_mdo_club_checkout_user_id'), 'Guest retry clears stale authenticated Store API draft');
MDO_Club::award_reward(106);
check(0 === credit_for(106), 'Reused guest draft does not receive cashback');

$current_user = 42;
$unpaid = register_order(new WC_Order(107, 42, $products, false));
MDO_Club::capture_reward_checkout_identity($unpaid);
MDO_Club::award_reward(107);
check(0 === credit_for(107), 'Unpaid order never receives cashback');

$prepaid = register_order(new WC_Order(108, 42, array(new RewardItem(902, 50.0, 0, 'gift'))));
MDO_Club::capture_reward_checkout_identity($prepaid);
MDO_Club::award_reward(108);
check(0 === credit_for(108), 'Prepaid gift cards are excluded');

$current_user = 0;

// Public storefront estimates must use exactly the same current reward rate.
check(!MDO_Club::rewards_visible(), 'Do not advertise rewards when wallet checkout is off');
$options['mdo_club_checkout_enabled'] = 'yes';
check(MDO_Club::rewards_visible(), 'Show rewards when earning and redemption are active');
check(250 === MDO_Club::preview_cents(4990), '49.90 EUR at 5% estimates 2.50 EUR');
check(550 === MDO_Club::preview_cents(11000), 'Preview matches actual reward on tax-inclusive eligible items');
$options['mdo_club_reward_percent'] = '2';
check(100 === MDO_Club::preview_cents(4990), 'Changes in configured rate are reflected automatically');
$options['mdo_club_reward_percent'] = '0';
check(!MDO_Club::rewards_visible(), 'Zero rate suppresses promotional UI');
$options['mdo_club_reward_percent'] = '5';
$options['mdo_club_rewards_enabled'] = 'no';
check(!MDO_Club::rewards_visible(), 'Disabled reward switch suppresses promotional UI');
check(2 === count(MDO_Club_Ledger::$credits), 'Preview never adds new ledger entries');


$source = file_get_contents(dirname(__DIR__) . '/mdo-supplier-sync/includes/class-mdo-club.php');
check(!str_contains($source, "'desde '") && !str_contains($source, "'Desde '"), 'No from-price labels');
check(str_contains($source, "get_variation_price( 'max', true )"), 'Different-priced variations use the rate until selected');
check(str_contains($source, 'mdo_reward_base_cents') && str_contains($source, 'found_variation.mdoReward'), 'Selected variation retains the exact price estimate');
check(str_contains($source, 'Preguntas frecuentes') && str_contains($source, 'Un monedero para todos nuestros productores'), 'Club landing explains program and shared balance');
check(str_contains($source, 'self::preview_cents( 10000 )'), 'Example follows live rate');

/** Verify the same exact estimate and access requirements in cart and checkout. */
$options['mdo_club_rewards_enabled'] = 'yes';
$options['mdo_club_checkout_enabled'] = 'yes';
$options['mdo_club_reward_percent'] = '1';
$options['mdo_club_product_gift'] = 902;
$options['mdo_club_product_wallet'] = 903;
$preview_wc = (object) array('cart' => new class {
    public array $items = array();
    public function get_cart(): array { return $this->items; }
});
$preview_wc->cart->items = array(
    array('product_id' => 101, 'line_total' => 683.63, 'line_tax' => 68.37),
);
function render_order_reward(bool $checkout): string {
    ob_start();
    if ($checkout) { MDO_Club::checkout_reward_preview(); }
    else { MDO_Club::cart_reward_preview(); }
    return ob_get_clean();
}
$current_user = 0;
$cart_preview = render_order_reward(false);
$checkout_preview = render_order_reward(true);
check(str_contains($cart_preview, 'mdo-reward-preview--cart') && !str_contains($cart_preview, '<tr'), 'Cart reward is independent of responsive table cells');
check(str_contains($checkout_preview, '<tr class="mdo-reward-cart"><td colspan="2">') && str_contains($checkout_preview, '</td></tr>'), 'Checkout reward correctly spans both columns');
foreach (array($cart_preview, $checkout_preview) as $preview) {
    check(str_contains($preview, '7,52&nbsp;') && str_contains($preview, 'sin gastos de envío'), 'Exact tax-inclusive 1% estimate and shipping exclusion');
    check(str_contains($preview, 'Recuerda iniciar sesión'), 'Guests receive explicit login reminder');
}
$current_user = 42;
check(!str_contains(render_order_reward(true), 'Recuerda iniciar sesión'), 'Logged-in customers do not see irrelevant login reminder');
$preview_wc->cart->items[0]['line_total'] = 100;
$preview_wc->cart->items[0]['line_tax'] = 10;
check(str_contains(render_order_reward(true), '1,10&nbsp;'), 'Checkout preview recomputes when line totals change');
$preview_wc->cart->items[0]['product_id'] = 902;
check('' === render_order_reward(false) && '' === render_order_reward(true), 'Gift cards remain ineligible in both views');
$preview_wc->cart->items = array();
check('' === render_order_reward(false) && '' === render_order_reward(true), 'No zero-value reward block');
check(str_contains($source, "woocommerce_proceed_to_checkout', array( __CLASS__, 'cart_reward_preview' ), 5"), 'Cart placement before checkout button');
check(str_contains($source, "woocommerce_review_order_before_order_total', array( __CLASS__, 'checkout_reward_preview' )"), 'Checkout placement in AJAX-refreshed review table');
check(!str_contains($source, "woocommerce_cart_totals_after_order_total', array( __CLASS__, 'cart_reward_preview' )"), 'Remove obsolete cart table hook');
check(2 === count(MDO_Club_Ledger::$credits), 'Rendering both previews must not mutate ledger');

echo "Club EMDO cashback authenticated checkout, shipping exclusions and order preview: OK\n";
