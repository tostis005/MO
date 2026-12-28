<?php
/**
 * Plugin Name: EMDO — Ayuda de pago con Edenred
 * Description: Ayuda desplegable Ticket Restaurant y acabado visual de Club EMDO en carrito y checkout.
 * Version: 1.1.0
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
		$hint = 'See what to do if your card has a limit.';
		$intro = 'Some cards limit each payment. Customers have reported €100, but the limit varies by card and its terms.';
		$steps = array(
			'Sign in to your account and open Club EMDO → My wallet.',
			'If your card allows wallet top-ups, add an amount within your authorised limit (e.g. €100 or less, minimum €10). Wait for the balance to appear before another permitted top-up, until you have enough.',
			'Add your products again and tick “Use Club EMDO balance” (Usar saldo Club EMDO) at checkout. Enter the amount to use. If it covers the total, no card payment is needed.',
		);
		$cart_note = 'A top-up replaces your current cart. Note your products and check your card terms before topping up.';
		$link = 'Go to my wallet';
	} else {
		$title = '¿Pagas con Edenred o Ticket Restaurant?';
		$hint = 'Qué hacer si tu tarjeta tiene límite.';
		$intro = 'Algunas tarjetas tienen un límite por operación. Hay clientes que nos han indicado 100 €, pero puede variar según tu tarjeta y sus condiciones.';
		$steps = array(
			'Inicia sesión y entra en Club EMDO → Mi monedero.',
			'Si tu tarjeta permite recargas, añade saldo dentro del límite autorizado (p. ej., 100 € o menos; mínimo 10 €). Espera a que aparezca el saldo antes de otra recarga permitida, hasta disponer del saldo necesario.',
			'Añade de nuevo tus productos y marca «Usar saldo Club EMDO» al pagar. Indica el importe; si cubre el total, no necesitarás pagar con tarjeta.',
		);
		$cart_note = 'La recarga es un pedido aparte y sustituye tu carrito actual. Anota los productos y consulta las condiciones de tu tarjeta antes de recargar.';
		$link = 'Ir a mi monedero';
	}
	?>
	<details class="emdo-edenred-help">
		<summary><span class="emdo-edenred-help__heading"><strong><?php echo esc_html( $title ); ?></strong><span><?php echo esc_html( $hint ); ?></span></span></summary>
		<div class="emdo-edenred-help__body">
			<p><?php echo esc_html( $intro ); ?></p>
			<ol>
				<?php foreach ( $steps as $step ) : ?>
					<li><?php echo esc_html( $step ); ?></li>
				<?php endforeach; ?>
			</ol>
			<p class="emdo-edenred-help__note"><?php echo esc_html( $cart_note ); ?></p>
			<div class="emdo-edenred-help__actions"><a class="emdo-edenred-help__link" href="<?php echo esc_url( $wallet_url ); ?>"><?php echo esc_html( $link ); ?></a></div>
		</div>
	</details>
	<?php
}

function emdo_edenred_help_styles(): void {
	// Reward styling is independent of the prepaid switch; do not change the
	// shop/product reward badges, checkout fields, shipping or payment styles.
	if ( ! function_exists( 'is_cart' ) || ! function_exists( 'is_checkout' )
		|| ( ! is_cart() && ! is_checkout() ) || is_order_received_page() || is_checkout_pay_page() ) { return; }
	?>
	<style id="emdo-edenred-help-css" data-version="1.1.0">
		/* The dark Woo totals use !important colors, including text-fill-color.
		   Explicitly isolate only the two light components from those rules. */
		html body :is(.cart_totals,#order_review#order_review) :is(.mdo-reward-preview--cart,.emdo-edenred-help),
		html body :is(.cart_totals,#order_review#order_review) :is(.mdo-reward-preview--cart,.emdo-edenred-help) :is(div,summary,span,strong,p,ol,li,a,bdi,small,svg) {
			color:#244634!important;-webkit-text-fill-color:#244634!important;
			text-transform:none!important;letter-spacing:normal!important;text-align:left!important;
			opacity:1!important;
		}
		html body :is(.cart_totals,#order_review#order_review) :is(.mdo-reward-preview--cart,.emdo-edenred-help) {
			box-sizing:border-box!important;width:100%!important;max-width:100%!important;min-width:0!important;
			border-radius:10px!important;font-size:13px!important;line-height:1.45!important;
			float:none!important;white-space:normal!important;
		}
		/* wpautop adds BR tags to inline elements inside the cart shortcode. */
		html body :is(.cart_totals,#order_review#order_review) :is(.mdo-reward-preview--cart,.emdo-edenred-help) > br,
		html body :is(.cart_totals,#order_review#order_review) :is(.mdo-reward-heading,.emdo-edenred-help > summary) br {
			display:none!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart {
			display:flex!important;flex-direction:column!important;align-items:stretch!important;gap:6px!important;
			padding:12px!important;margin:0 0 10px!important;background:#f0f5ed!important;
			border:1px solid #d7e5d1!important;
		}
		html body.woocommerce-checkout #order_review#order_review .mdo-reward-preview--cart {margin:0!important}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart .mdo-reward-heading {
			display:flex!important;align-items:center!important;gap:8px!important;margin:0!important;padding:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart .mdo-reward-icon {
			width:18px!important;height:18px!important;flex:0 0 18px!important;margin:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart .mdo-reward-order-heading {
			display:flex!important;flex:1 1 auto!important;flex-wrap:wrap!important;align-items:center!important;
			justify-content:space-between!important;gap:3px 8px!important;min-width:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart .mdo-reward-order-label {
			display:block!important;flex:1 1 100px!important;font-size:13px!important;font-weight:650!important;
			line-height:1.35!important;margin:0!important;padding:0!important;white-space:normal!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart .mdo-reward-order-amount {
			display:block!important;flex:0 0 auto!important;font-size:22px!important;font-weight:750!important;
			line-height:1.2!important;margin:0!important;padding:0!important;white-space:nowrap!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart .mdo-reward-order-amount :is(.woocommerce-Price-amount,bdi,.woocommerce-Price-currencySymbol) {
			display:inline!important;float:none!important;font-size:inherit!important;font-weight:inherit!important;
			line-height:inherit!important;white-space:nowrap!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart p {
			margin:0!important;padding:0!important;font-size:13px!important;line-height:1.4!important;font-weight:400!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart .mdo-reward-order-note {
			color:#42624b!important;-webkit-text-fill-color:#42624b!important;font-size:12px!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .mdo-reward-preview--cart a {
			display:inline!important;align-self:flex-start!important;min-height:0!important;
			font-size:13px!important;font-weight:650!important;line-height:1.35!important;text-decoration:underline!important;
			margin:0!important;padding:0!important;white-space:normal!important;
		}
		/* Compact, native keyboard/touch disclosure. */
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help {
			margin:10px 0!important;padding:0!important;background:#faf7ef!important;border:1px solid #dedacb!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help > summary {
			display:grid!important;grid-template-columns:minmax(0,1fr) 10px!important;align-items:center!important;
			gap:10px!important;margin:0!important;padding:10px 12px!important;min-height:44px!important;
			box-sizing:border-box!important;list-style:none!important;cursor:pointer;border:0!important;
			border-radius:10px!important;background:transparent!important;
		}
		.emdo-edenred-help > summary::-webkit-details-marker {display:none}
		.emdo-edenred-help > summary::marker {content:""}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help > summary::after {
			content:""!important;display:block!important;width:8px!important;height:8px!important;
			margin:0 1px 3px 0!important;border:0!important;border-right:2px solid #244634!important;
			border-bottom:2px solid #244634!important;transform:rotate(45deg)!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help[open] > summary::after {transform:rotate(225deg)!important;margin-top:5px!important}
		.emdo-edenred-help > summary:focus-visible,.emdo-edenred-help__link:focus-visible {outline:2px solid #28513c!important;outline-offset:2px!important}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__heading {
			display:flex!important;flex-direction:column!important;gap:2px!important;min-width:0!important;
			margin:0!important;padding:0!important;white-space:normal!important;overflow-wrap:break-word!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__heading > strong {
			display:block!important;font-size:14px!important;font-weight:700!important;line-height:1.3!important;margin:0!important;padding:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__heading > span {
			display:block!important;font-size:12px!important;line-height:1.35!important;font-weight:400!important;
			color:#465b4d!important;-webkit-text-fill-color:#465b4d!important;margin:0!important;padding:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help:not([open]) > .emdo-edenred-help__body {display:none!important}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help[open] > .emdo-edenred-help__body {
			display:block!important;border-top:1px solid #dedacb!important;padding:10px 12px 12px!important;margin:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__body :is(p,li,a) {
			font-size:13px!important;font-weight:400!important;line-height:1.45!important;white-space:normal!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__body p {
			margin:0 0 9px!important;padding:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__body ol {
			display:block!important;margin:0 0 10px!important;padding:0 0 0 20px!important;list-style:decimal outside!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__body li {
			display:list-item!important;list-style:decimal outside!important;margin:0 0 7px!important;padding:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__body li::marker {
			content:normal!important;font-weight:700!important;color:#244634!important;-webkit-text-fill-color:#244634!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__body p.emdo-edenred-help__note {
			margin:0 0 8px!important;padding:8px!important;border-left:3px solid #9e7839!important;
			background:#f4eddd!important;border-radius:4px!important;
			color:#4b3d23!important;-webkit-text-fill-color:#4b3d23!important;font-size:12px!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help__actions {
			margin:0!important;padding:0!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help a.emdo-edenred-help__link {
			display:inline-flex!important;align-items:center!important;justify-content:center!important;min-height:44px!important;
			max-width:100%!important;box-sizing:border-box!important;padding:8px 12px!important;margin:0!important;
			background:#28513c!important;border:1px solid #28513c!important;border-radius:7px!important;
			color:#fff!important;-webkit-text-fill-color:#fff!important;font-weight:650!important;text-decoration:none!important;
		}
		html body :is(.cart_totals,#order_review#order_review) .emdo-edenred-help a.emdo-edenred-help__link:hover {background:#1e3b2c!important;border-color:#1e3b2c!important}
	</style>
	<?php
}
// Before the cart CTA, and just after the existing Club balance controls at checkout.
// The classic checkout hook sits outside the AJAX payment fragment.
add_action( 'woocommerce_proceed_to_checkout', 'emdo_edenred_help_render', 8 );
add_action( 'woocommerce_review_order_before_payment', 'emdo_edenred_help_render', 10 );
add_action( 'wp_head', 'emdo_edenred_help_styles', PHP_INT_MAX );
