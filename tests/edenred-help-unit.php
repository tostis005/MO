<?php
/** Isolated render regression for the read-only Edenred checkout notice. */
declare(strict_types=1);
define('ABSPATH', __DIR__);
$hooks = [];
$items = [['product_id' => 123, 'quantity' => 1]];
$features = ['checkout' => true, 'prepaid' => true];
$received = $pay = false;
$uri = '/finalizar-compra/';
class MDO_Club {
	public static function enabled($feature): bool { return $GLOBALS['features'][$feature] ?? false; }
}
class Fake_Cart {
	public function is_empty(): bool { return !$GLOBALS['items']; }
	public function get_cart(): array { return $GLOBALS['items']; }
}
function WC() { return (object) ['cart' => new Fake_Cart()]; }
function add_action($name, $callback, $priority=10): void { $GLOBALS['hooks'][$name] = [$callback, $priority]; }
function is_cart(): bool { return true; }
function is_checkout(): bool { return false; }
function is_order_received_page(): bool { return $GLOBALS['received']; }
function is_checkout_pay_page(): bool { return $GLOBALS['pay']; }
function wc_get_account_endpoint_url($name): string { return 'https://example.test/mi-cuenta/' . $name . '/'; }
function wp_unslash($value) { return $value; }
function wp_parse_url($url,$component) { return parse_url($url,$component); }
function get_locale(): string { return 'es_ES'; }
function esc_html($s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function esc_url($s): string { return esc_html($s); }
function assert_notice(bool $result, string $message): void { if (!$result) throw new RuntimeException($message); }
function render_notice(): string {
	ob_start();
	emdo_edenred_help_render();
	return ob_get_clean();
}
require dirname(__DIR__) . '/mu-plugins/emdo-edenred-help-20261228.php';
assert_notice(count($hooks) === 3 && isset($hooks['woocommerce_proceed_to_checkout'], $hooks['woocommerce_review_order_before_payment'], $hooks['wp_head']), 'Only presentation hooks registered');
assert_notice($hooks['woocommerce_proceed_to_checkout'][1] < 10, 'Cart notice comes before checkout button');
$_SERVER['REQUEST_URI'] = $uri;
$markup = render_notice();
assert_notice((bool) preg_match('~<summary>[^\n]*</summary>~', $markup), 'Summary is kept on a single line to prevent wpautop breaks');
assert_notice($hooks['wp_head'][1] === PHP_INT_MAX, 'Scoped styles load after theme and Club styles');
ob_start(); emdo_edenred_help_styles(); $styles=ob_get_clean();
assert_notice(str_contains($styles,'data-version="1.1.0"') && str_contains($styles,'-webkit-text-fill-color') && str_contains($styles,'list-style:decimal outside!important'), 'Styles explicitly fix contrast and numbering');
foreach (['<details class="emdo-edenred-help">','<summary>','Edenred o Ticket Restaurant','100 €','puede variar','dentro del límite autorizado','10 €','Usar saldo Club EMDO','sustituye tu carrito actual','/mi-cuenta/monedero/'] as $needle) {
	assert_notice(str_contains($markup,$needle), 'Missing expected notice content: ' . $needle);
}
assert_notice(!str_contains($markup,'<form') && !str_contains($markup,'<input') && !str_contains($markup,'<script') && !str_contains($markup,'<details open'), 'Native collapsed disclosure; no payment or form side effects');
$_SERVER['REQUEST_URI'] = '/en/checkout/';
assert_notice(str_contains(render_notice(),'Paying with Edenred or Ticket Restaurant?'), 'English route is supported');
$_SERVER['REQUEST_URI'] = $uri;
foreach (['wallet','gift'] as $kind) {
	$items = [['product_id'=>901,'mdo_club_kind'=>$kind]];
	assert_notice(render_notice() === '', 'Hidden for ' . $kind . ' checkout');
}
$items = [];
assert_notice(render_notice() === '', 'Hidden for empty cart');
$items = [['product_id'=>123]];
foreach (['prepaid','checkout'] as $feature) {
	$features[$feature] = false;
	assert_notice(render_notice() === '', 'Hidden when ' . $feature . ' disabled');
	$features[$feature] = true;
}
$received = true;
assert_notice(render_notice() === '', 'Order confirmation unaffected');
$received = false;
$pay = true;
assert_notice(render_notice() === '', 'Existing order payment unaffected');
echo "EMDO_EDENRED_NOTICE_TESTS_OK\n";
