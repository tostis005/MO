<?php
/**
 * Plugin Name: EMDO — Ayuda de pago con Edenred
 * Description: Información desplegable sobre Ticket Restaurant y el monedero Club EMDO.
 * Version: 1.0.0
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Only expose the wallet option while both top-ups and wallet checkout are enabled. */
function emdo_edenred_help_available(): bool {
	return class_exists( 'MDO_Club' )
		&& MDO_Club::enabled( 'prepaid' )
		&& MDO_Club::enabled( 'checkout' )
		&& function_exists( 'WC' )
		&& function_exists( 'wc_get_account_endpoint_url' );
}

function emdo_edenred_help_is_english(): bool {
	if ( function_exists( 'elmercado_request_uses_english' ) ) {
		return elmercado_request_uses_english();
	}
	$path = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	return 1 === preg_match( '#^/en(?:/|$)#i', $path ) || 0 === strpos( strtolower( get_locale() ), 'en' );
}

function emdo_edenred_help_render(): void {
	if ( ! emdo_edenred_help_available() || ! WC()->cart || WC()->cart->is_empty()
		|| is_order_received_page() || is_checkout_pay_page() ) {
		return;
	}
	// A recarga itself is a separate order and must not offer another recarga.
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( ! empty( $item['mdo_club_kind'] ) ) {
			return;
		}
	}
	$english = emdo_edenred_help_is_english();
	$wallet_url = wc_get_account_endpoint_url( 'monedero' );
	if ( ! $wallet_url ) { return; }
	if ( $english ) {
		$title = 'Paying with Edenred or Ticket Restaurant?';
		$hint = 'See what to do if your card has a payment limit.';
		$intro = 'Some Edenred / Ticket Restaurant cards have a limit per payment. Customers have reported a €100 limit, but it may vary depending on your card and its terms.';
		$steps = array(
			'Sign in to your account and open Club EMDO → My wallet.',
			'If your card allows wallet top-ups, add an amount within your authorised limit (for example, €100 or less). The minimum top-up is €10. Wait until each payment is confirmed and the balance appears before topping up again, if needed and permitted, until you have the balance you need.',
			'Return to the shop, add your products again and, at checkout, tick “Use Club EMDO balance” (Usar saldo Club EMDO) and enter the amount to use. If the balance covers the total, you will not need another card payment.',
		);
		$cart_note = 'Important: a top-up is a separate order and replaces your current cart. Keep a list of your products so you can add them again. Check your card terms before topping up.';
		$link = 'Go to my wallet';
	} else {
		$title = '¿Pagas con Edenred o Ticket Restaurant?';
		$hint = 'Consulta cómo pagar si tu tarjeta tiene un límite.';
		$intro = 'Algunas tarjetas Edenred o Ticket Restaurant tienen un límite por operación. Hay clientes que nos han indicado que su límite es de 100 €, aunque puede variar según la tarjeta y sus condiciones.';
		$steps = array(
			'Inicia sesión en tu cuenta y entra en Club EMDO → Mi monedero.',
			'Si tu tarjeta admite recargas de monedero, recarga un importe dentro del límite autorizado (por ejemplo, 100 € o menos). El mínimo de recarga es de 10 €. Espera a que se confirme cada pago y aparezca el saldo antes de volver a recargar, si lo necesitas y está permitido, hasta disponer del saldo necesario.',
			'Vuelve a la tienda, añade de nuevo tus productos y, al finalizar la compra, marca «Usar saldo Club EMDO» e indica el importe que quieres utilizar. Si el saldo cubre el total, no necesitarás pagar de nuevo con tarjeta.',
		);
		$cart_note = 'Importante: la recarga es un pedido independiente y sustituye tu carrito actual. Anota tus productos para volver a añadirlos. Consulta las condiciones de tu tarjeta antes de recargar.';
		$link = 'Ir a mi monedero';
	}
	?>
	<details class="emdo-edenred-help">
		<summary>
			<span class="emdo-edenred-help__heading">
				<strong><?php echo esc_html( $title ); ?></strong>
				<span><?php echo esc_html( $hint ); ?></span>
			</span>
		</summary>
		<div class="emdo-edenred-help__body">
			<p><?php echo esc_html( $intro ); ?></p>
			<ol>
				<?php foreach ( $steps as $step ) : ?>
					<li><?php echo esc_html( $step ); ?></li>
				<?php endforeach; ?>
			</ol>
			<p class="emdo-edenred-help__note"><?php echo esc_html( $cart_note ); ?></p>
			<a class="emdo-edenred-help__link" href="<?php echo esc_url( $wallet_url ); ?>"><?php echo esc_html( $link ); ?></a>
		</div>
	</details>
	<?php
}

function emdo_edenred_help_styles(): void {
	if ( ! emdo_edenred_help_available() || ( ! is_cart() && ! is_checkout() )
		|| is_order_received_page() || is_checkout_pay_page() ) { return; }
	?>
	<style id="emdo-edenred-help-css">
		.emdo-edenred-help {
			box-sizing:border-box;width:100%;max-width:100%;min-width:0;
			margin:12px 0;padding:0;border:1px solid #dedacb;border-radius:10px;
			background:#faf7ef;color:#244634;text-align:left;font-size:14px;line-height:1.5;
			text-transform:none;letter-spacing:normal;
		}
		.emdo-edenred-help > summary {
			display:flex;align-items:center;justify-content:space-between;gap:12px;
			padding:11px 14px;cursor:pointer;list-style:none;border-radius:10px;
			color:#244634;min-height:44px;box-sizing:border-box;
		}
		.emdo-edenred-help > summary::-webkit-details-marker {display:none}
		.emdo-edenred-help > summary::after {
			content:'';display:block;width:8px;height:8px;flex:0 0 8px;
			margin:0 3px 3px 0;border-right:2px solid currentColor;border-bottom:2px solid currentColor;
			transform:rotate(45deg);
		}
		.emdo-edenred-help[open] > summary::after {transform:rotate(225deg);margin-top:5px}
		.emdo-edenred-help > summary:focus-visible,.emdo-edenred-help__link:focus-visible {
			outline:2px solid #28513c;outline-offset:3px;
		}
		.emdo-edenred-help__heading {display:block;min-width:0;overflow-wrap:anywhere}
		.emdo-edenred-help__heading > strong {display:block;font-weight:700;font-size:14px;color:#244634}
		.emdo-edenred-help__heading > span {display:block;font-size:13px;color:#465b4d}
		.emdo-edenred-help__body {border-top:1px solid #dedacb;padding:12px 14px 14px;color:#244634}
		.emdo-edenred-help__body p {margin:0 0 10px;color:inherit;line-height:1.5}
		.emdo-edenred-help__body ol {margin:0 0 12px;padding-left:20px;list-style:decimal outside}
		.emdo-edenred-help__body li {padding:0;margin:0 0 7px;color:inherit;line-height:1.5}
		.emdo-edenred-help__note {border-left:3px solid #9e7839;padding:7px 9px;background:#f4eddd;border-radius:3px}
		.emdo-edenred-help a.emdo-edenred-help__link {
			display:inline-flex;align-items:center;min-height:44px;max-width:100%;box-sizing:border-box;
			font-weight:700;color:#244634;text-decoration:underline;text-underline-offset:3px;
		}
	</style>
	<?php
}

// Before the cart CTA, and just after the existing Club balance controls at checkout.
// The classic checkout hook sits outside the AJAX payment fragment.
add_action( 'woocommerce_proceed_to_checkout', 'emdo_edenred_help_render', 8 );
add_action( 'woocommerce_review_order_before_payment', 'emdo_edenred_help_render', 10 );
add_action( 'wp_head', 'emdo_edenred_help_styles' );
