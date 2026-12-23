<?php
/**
 * Club de El Mercado de Origen: configuración, cuenta, recargas y tarjetas regalo.
 * Los flujos monetarios permanecen desactivados hasta su revisión y activación en EMDO.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class MDO_Club {
	private static bool $adding_club = false;
	public static function configured( string $feature ): bool {
		return 'yes' === get_option( 'mdo_club_' . $feature . '_enabled', 'no' );
	}
	public static function enabled( string $feature ): bool {
		// El interruptor de lanzamiento es independiente de lo configurado.
		return defined( 'MDO_CLUB_RELEASE_APPROVED' )
			&& true === MDO_CLUB_RELEASE_APPROVED
			&& self::configured( $feature );
	}
	public static function percent(): float {
		return min( 5, max( 0, (float) get_option( 'mdo_club_reward_percent', '1' ) ) );
	}
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'endpoint' ) );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'product_reward_preview' ), 12 );
		add_action( 'woocommerce_after_shop_loop_item_title', array( __CLASS__, 'catalog_reward_preview' ), 12 );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'variation_reward_data' ), 10, 3 );
		add_action( 'woocommerce_proceed_to_checkout', array( __CLASS__, 'cart_reward_preview' ), 5 );
		add_action( 'woocommerce_review_order_before_order_total', array( __CLASS__, 'checkout_reward_preview' ) );
		add_filter( 'the_content', array( __CLASS__, 'home_reward_preview' ), 999 );
		add_action( 'wp_head', array( __CLASS__, 'reward_preview_styles' ) );
		add_action( 'wp_footer', array( __CLASS__, 'reward_preview_script' ), 99 );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_item' ), 35 );
		add_action( 'woocommerce_account_monedero_endpoint', array( __CLASS__, 'account' ) );
		add_shortcode( 'mdo_club_gift_cards', array( __CLASS__, 'gift_page' ) );
		add_shortcode( 'mdo_club_landing', array( __CLASS__, 'landing' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'handle_forms' ), 25 );
		add_action( 'admin_post_mdo_club_purchase', array( __CLASS__, 'handle_purchase_post' ) );
		add_action( 'admin_post_nopriv_mdo_club_purchase', array( __CLASS__, 'handle_purchase_post' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_cart' ), 20, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'price_topups' ), 20 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_prepaid_cart' ) );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'no_coupons_for_prepaid' ), 20, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'prepaid_gateways' ), 999 );
		// Store the authenticated buyer at checkout, never infer it from billing email later.
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'capture_reward_checkout_identity' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture_store_api_reward_checkout_identity' ), 10, 1 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'line_metadata' ), 10, 4 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'issue_prepaid' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'issue_prepaid' ), 20 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'award_reward' ), 35 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'award_reward' ), 35 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'award_reward' ), 35 );
		add_filter( 'woocommerce_email_enabled_new_order', array( __CLASS__, 'skip_supplier_email' ), 20, 2 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'customer_reward_email' ), 5, 4 );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 25 );
		add_action( 'admin_post_mdo_club_save', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_create_content' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'refund_notice' ), 10, 2 );
	}

	/** Public estimates only: never creates a ledger entry or changes totals. */
	public static function rewards_visible(): bool {
		return self::enabled( 'rewards' ) && self::enabled( 'checkout' ) && self::percent() > 0;
	}
	private static function reward_info_url(): string {
		$page = (int) get_option( 'mdo_club_page' );
		return $page && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : home_url( '/club/' );
	}
	public static function preview_cents( int $eligible_cents ): int {
		return max( 0, (int) round( $eligible_cents * self::percent() / 100 ) );
	}
	private static function reward_product_eligible( $product ): bool {
		return $product instanceof WC_Product && ! self::product_kind( (int) ( $product->get_parent_id() ?: $product->get_id() ) )
			&& ! self::product_kind( (int) $product->get_id() ) && $product->is_in_stock() && $product->is_purchasable()
			&& ( $product->is_type( 'simple' ) || $product->is_type( 'variable' ) || $product->is_type( 'variation' ) );
	}
	/** Only quote a fixed euro amount when all variation prices agree, including tax. */
	private static function reward_product_base( $product ): ?int {
		if ( $product->is_type( 'variable' ) ) {
			if ( wc_tax_enabled() && 'incl' !== get_option( 'woocommerce_tax_display_shop' ) ) { return null; }
			$price = $product->get_variation_price( 'min', true );
			$max = $product->get_variation_price( 'max', true );
			return '' === $price || '' === $max || (float) $price !== (float) $max ? null : MDO_Club_Ledger::cents( $price );
		}
		return MDO_Club_Ledger::cents( wc_get_price_including_tax( $product ) );
	}
	private static function reward_label( ?int $cents ): string {
		if ( null === $cents || $cents <= 0 ) {
			return 'Acumula ' . esc_html( wc_format_localized_decimal( self::percent() ) ) . ' % en tu monedero';
		}
		return 'Acumula ' . wp_kses_post( self::funds_html( $cents ) ) . ' en tu monedero';
	}
	private static function reward_icon(): string {
		return '<svg class="mdo-reward-icon" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="15" rx="3"/><path d="M3 8V5a2 2 0 0 1 2-2h12M21 11h-5a2 2 0 0 0 0 4h5"/><path d="M16 13h.01"/></svg>';
	}
	public static function product_reward_preview(): void {
		if ( ! self::rewards_visible() ) { return; }
		global $product;
		if ( ! self::reward_product_eligible( $product ) ) { return; }
		$base = self::reward_product_base( $product );
		$variable = $product->is_type( 'variable' );
		$cents = null === $base ? null : self::preview_cents( $base );
		?>
		<aside class="mdo-reward-preview mdo-reward-preview--product" data-mdo-base="<?php echo esc_attr( null === $base ? '' : (string) $base ); ?>" data-mdo-variable="<?php echo $variable ? '1' : '0'; ?>" data-mdo-rate="<?php echo esc_attr( (string) self::percent() ); ?>" data-mdo-currency="<?php echo esc_attr( get_woocommerce_currency() ); ?>">
			<div class="mdo-reward-heading"><?php echo self::reward_icon(); ?><strong class="mdo-reward-label" aria-live="polite"><?php echo self::reward_label( $cents ); ?></strong></div>
			<small>Podrás utilizarlo en tu próxima compra, sin importe mínimo.</small>
			<small><?php if ( $variable && null === $base ) : ?><span class="mdo-reward-choice">Elige tus opciones para ver cuánto acumularás. </span><?php endif; ?>Compra con tu sesión iniciada. Importe estimado.</small>
			<a href="<?php echo esc_url( self::reward_info_url() ); ?>">¿Cómo funciona el monedero?</a>
		</aside>
		<?php
	}
	public static function catalog_reward_preview(): void {
		if ( ! self::rewards_visible() ) { return; }
		global $product;
		if ( ! self::reward_product_eligible( $product ) ) { return; }
		$base = self::reward_product_base( $product );
		$cents = null === $base ? null : self::preview_cents( $base );
		?>
		<div class="mdo-reward-preview--catalog"><?php echo self::reward_icon(); ?><span><?php
			if ( null !== $cents && $cents > 0 ) {
				echo '+' . wp_kses_post( self::funds_html( $cents ) ) . ' en tu monedero';
			} else {
				echo esc_html( wc_format_localized_decimal( self::percent() ) ) . ' % en tu monedero';
			}
		?></span></div>
		<?php
	}
	public static function variation_reward_data( array $data, $parent, $variation ): array {
		if ( self::rewards_visible() && self::reward_product_eligible( $variation ) ) {
			$data['mdo_reward_base_cents'] = MDO_Club_Ledger::cents( wc_get_price_including_tax( $variation ) );
		}
		return $data;
	}
	/** Keep the cart promotion outside the responsive WooCommerce totals table. */
	public static function cart_reward_preview(): void {
		self::order_reward_preview( false );
	}

	/** The checkout table is refreshed by WooCommerce when totals change. */
	public static function checkout_reward_preview(): void {
		self::order_reward_preview( true );
	}

	private static function order_reward_preview( bool $checkout ): void {
		if ( ! self::rewards_visible() || ! function_exists( 'WC' ) || ! WC()->cart ) { return; }
		$eligible = 0;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( self::product_kind( (int) $item['product_id'] ) ) { return; }
			$eligible += MDO_Club_Ledger::cents( (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 ) );
		}
		$cents = self::preview_cents( $eligible );
		if ( $cents <= 0 ) { return; }
		?>
		<?php if ( $checkout ) : ?><tr class="mdo-reward-cart"><td colspan="2"><?php endif; ?>
		<aside class="mdo-reward-preview mdo-reward-preview--cart" aria-label="Recompensa Club EMDO">
			<div class="mdo-reward-heading">
				<?php echo self::reward_icon(); ?>
				<div class="mdo-reward-order-heading">
					<span class="mdo-reward-order-label">Con este pedido acumularás</span>
					<strong class="mdo-reward-order-amount"><?php echo wp_kses_post( self::funds_html( $cents ) ); ?></strong>
				</div>
			</div>
			<p class="mdo-reward-order-copy">Tendrás este saldo en tu monedero para próximas compras cuando confirmemos el pago.<?php if ( ! is_user_logged_in() ) : ?> Recuerda iniciar sesión antes de finalizar tu pedido para acumularlo.<?php endif; ?></p>
			<p class="mdo-reward-order-note">Importe estimado, sin gastos de envío.</p>
			<a href="<?php echo esc_url( self::reward_info_url() ); ?>">Descubre las ventajas del Club EMDO</a>
		</aside>
		<?php if ( $checkout ) : ?></td></tr><?php endif; ?>
		<?php
	}

	public static function home_reward_preview( string $content ): string {
		if ( ! self::rewards_visible() || is_admin() || ! is_front_page() || ! in_the_loop() || ! is_main_query()
			|| false !== strpos( $content, 'mdo-reward-preview--home' ) ) { return $content; }
		$banner = '<section class="emo-section mdo-reward-preview--home"><div class="emo-shell"><div class="mdo-reward-preview">'
			. '<div class="mdo-reward-heading">' . self::reward_icon() . '<strong>Club EMDO · Cada compra tiene su recompensa</strong></div>'
			. '<p>Disfruta de tus productos favoritos y recupera el ' . esc_html( wc_format_localized_decimal( self::percent() ) ) . ' % de su importe en tu monedero. El saldo será tuyo para la próxima compra, elijas el productor que elijas. Solo tienes que comprar con tu sesión iniciada.</p>'
			. '<a href="' . esc_url( self::reward_info_url() ) . '">Descubre cómo funciona el monedero</a></div></div></section>';
		// Place inside the existing storefront home wrapper, immediately before its story.
		$story = strpos( $content, '<section class="emo-section emo-story"' );
		return false === $story ? $content . $banner : substr_replace( $content, $banner, $story, 0 );
	}
	public static function reward_preview_styles(): void {
		if ( ! self::rewards_visible() ) { return; }
		?>
		<style id="mdo-reward-preview-css">
		.mdo-reward-preview{display:flex;flex-direction:column;align-items:flex-start;gap:4px;background:#f0f5ed;border:1px solid #d7e5d1;border-radius:9px;padding:12px 14px;color:#28533a;font-size:14px;line-height:1.4;text-align:left}
		.mdo-reward-preview--product{margin:12px 0 16px}.mdo-reward-heading{display:flex;align-items:center;gap:7px}.mdo-reward-heading strong{color:inherit;font-size:14px;font-weight:650}.mdo-reward-icon{flex:none;vertical-align:middle}.mdo-reward-preview small{font-size:12px;color:#42624b;font-weight:400}.mdo-reward-preview a{font-size:12px;color:#28533a;text-decoration:underline;text-underline-offset:2px}
		.mdo-reward-preview--catalog{display:flex;align-items:center;justify-content:center;gap:4px;color:#28533a;font-size:12px;line-height:1.35;margin:4px 0 6px;text-align:center;white-space:normal}.mdo-reward-preview--catalog .mdo-reward-icon{width:14px;height:14px}.mdo-reward-preview--catalog span{min-width:0}.mdo-reward-preview .woocommerce-Price-amount,.mdo-reward-preview--catalog .woocommerce-Price-amount{color:inherit!important;font-size:inherit!important;white-space:nowrap}
		.mdo-reward-preview--home .mdo-reward-preview{padding:22px 24px;gap:8px}.mdo-reward-preview--home p{margin:0}.mdo-reward-preview--home strong{font-size:18px}
		/* Do not inherit the white currency, uppercase or half-width table styles of the dark totals. */
		html body.woocommerce-checkout #order_review .shop_table tr.mdo-reward-cart{display:table-row!important}
		html body.woocommerce-checkout #order_review .shop_table tr.mdo-reward-cart>td{display:table-cell!important;padding:8px 0!important;border:0!important;text-align:left!important}
		html body.woocommerce-checkout #order_review .shop_table tr.mdo-reward-cart>td::before{display:none!important;content:none!important}
		html body :is(.cart_totals,#order_review .shop_table) .mdo-reward-preview--cart{
			display:flex!important;flex-direction:column;align-items:stretch;gap:7px;box-sizing:border-box;
			width:100%!important;max-width:100%!important;min-width:0;margin:0 0 12px!important;
			padding:14px!important;background:#f0f5ed!important;border:1px solid #d7e5d1!important;border-radius:10px;
			color:#244634!important;-webkit-text-fill-color:#244634!important;text-align:left!important;text-transform:none!important;
			font-size:14px!important;line-height:1.45!important;letter-spacing:normal!important;float:none!important;
		}
		html body.woocommerce-checkout #order_review .shop_table .mdo-reward-preview--cart{margin:0!important}
		html body :is(.cart_totals,#order_review .shop_table) .mdo-reward-preview--cart :is(.mdo-reward-heading,.mdo-reward-order-heading,.mdo-reward-order-label,.mdo-reward-order-amount,.mdo-reward-order-copy,.mdo-reward-order-note,a,.woocommerce-Price-amount,bdi,.woocommerce-Price-currencySymbol){
			color:#244634!important;-webkit-text-fill-color:#244634!important;text-transform:none!important;letter-spacing:normal!important;text-align:left!important;opacity:1!important;
		}
		/* The checkout theme's :is(#payment ...) rules have two-ID specificity even outside payment. */
		html body.woocommerce-checkout #order_review#order_review .shop_table .mdo-reward-preview--cart :is(.mdo-reward-order-amount,.woocommerce-Price-amount,bdi,.woocommerce-Price-currencySymbol){color:#244634!important;-webkit-text-fill-color:#244634!important}
		.mdo-reward-preview--cart .mdo-reward-heading{align-items:flex-start!important;gap:9px}
		.mdo-reward-preview--cart .mdo-reward-icon{width:20px;height:20px;margin-top:1px}
		.mdo-reward-preview--cart .mdo-reward-order-heading{min-width:0}
		html body :is(.cart_totals,#order_review .shop_table) .mdo-reward-preview--cart .mdo-reward-order-label{display:block!important;font-size:13px!important;font-weight:600!important;line-height:1.4!important}
		html body :is(.cart_totals,#order_review .shop_table) .mdo-reward-preview--cart .mdo-reward-order-amount{display:block!important;font-size:24px!important;font-weight:750!important;line-height:1.2!important;margin-top:3px!important;white-space:nowrap!important}
		html body :is(.cart_totals,#order_review .shop_table) .mdo-reward-preview--cart .mdo-reward-order-amount :is(.woocommerce-Price-amount,bdi,.woocommerce-Price-currencySymbol){display:inline!important;font-size:inherit!important;font-weight:inherit!important;line-height:inherit!important;white-space:nowrap!important}
		html body :is(.cart_totals,#order_review .shop_table) .mdo-reward-preview--cart p{margin:0!important;padding:0!important;font-size:13px!important;line-height:1.45!important;font-weight:400!important}
		html body :is(.cart_totals,#order_review .shop_table) .mdo-reward-preview--cart .mdo-reward-order-note{font-size:12px!important;color:#42624b!important;-webkit-text-fill-color:#42624b!important}
		html body :is(.cart_totals,#order_review .shop_table) .mdo-reward-preview--cart a{display:inline!important;align-self:flex-start;max-width:100%;width:auto!important;padding:0!important;margin:0!important;background:transparent!important;border:0!important;box-shadow:none!important;font-weight:600!important;font-size:13px!important;line-height:1.4!important;text-decoration:underline!important;white-space:normal!important}

		@media(max-width:480px){.mdo-reward-preview--catalog{font-size:11px;gap:3px}.mdo-reward-preview--product{padding:10px 12px}}
		</style>
		<?php
	}
	public static function reward_preview_script(): void {
		if ( ! self::rewards_visible() || ! is_product() ) { return; }
		?>
		<script id="mdo-reward-preview-js">
		(function(){
			function init(){
				var box=document.querySelector('.summary .mdo-reward-preview--product')||document.querySelector('.mdo-reward-preview--product');
				if(!box)return;
				var label=box.querySelector('.mdo-reward-label'), original=label.innerHTML,
					form=box.closest('.summary')?.querySelector('form.cart')||document.querySelector('form.cart');
				if(!form)return;
				var variable=box.dataset.mdoVariable==='1', initial=box.dataset.mdoBase, base=initial===''?null:Number(initial), rate=Number(box.dataset.mdoRate);
				var money=new Intl.NumberFormat('es-ES',{style:'currency',currency:box.dataset.mdoCurrency||'EUR'});
				function render(){
					var choice=box.querySelector('.mdo-reward-choice');if(choice)choice.hidden=base!==null;
					if(base===null||!Number.isFinite(base)){label.innerHTML=original;return;}
					var input=form.querySelector('input.qty'), qty=input?Number(input.value):1;
					if(!Number.isFinite(qty)||qty<=0){label.innerHTML=original;return;}
					var cents=Math.round(Math.round(base*qty)*rate/100);
					if(cents<=0){label.innerHTML=original;return;}
					label.textContent='Acumula '+money.format(cents/100)+' en tu monedero';
				}
				function selected(){
					if(!variable||!window.jQuery)return;
					var id=Number(form.querySelector('input.variation_id')?.value||0), list=window.jQuery(form).data('product_variations');
					if(id&&Array.isArray(list)){var item=list.find(function(v){return Number(v.variation_id)===id;});if(item&&typeof item.mdo_reward_base_cents==='number')base=item.mdo_reward_base_cents;}
				}
				if(window.jQuery){
					window.jQuery(form).on('found_variation.mdoReward',function(e,v){base=typeof v.mdo_reward_base_cents==='number'?v.mdo_reward_base_cents:null;render();})
						.on('reset_data.mdoReward hide_variation.mdoReward',function(){base=initial===''?null:Number(initial);render();});
				}
				form.addEventListener('input',render);form.addEventListener('change',render);
				selected();render();
			}
			if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
		})();
		</script>
		<?php
	}

	public static function endpoint(): void {
		add_rewrite_endpoint( 'monedero', EP_ROOT | EP_PAGES );
	}
	public static function menu_item( array $items ): array {
		$result = array();
		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) { $result['monedero'] = 'Club EMDO'; }
			$result[ $key ] = $label;
		}
		if ( ! isset( $result['monedero'] ) ) { $result['monedero'] = 'Club EMDO'; }
		return $result;
	}
	public static function admin_menu(): void {
		add_submenu_page( 'mdo-supplier-sync', 'Club EMDO', 'Club EMDO', 'manage_woocommerce', 'mdo-club', array( __CLASS__, 'settings' ) );
	}
	public static function settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		$percent = self::percent();
		$ready = defined( 'MDO_CLUB_RELEASE_APPROVED' ) && true === MDO_CLUB_RELEASE_APPROVED;
		global $wpdb;
		$wallet_cents = (int) $wpdb->get_var( 'SELECT COALESCE(SUM(balance_cents),0) FROM ' . MDO_Club_Ledger::table( 'wallets' ) );
		$gift_cents = (int) $wpdb->get_var( 'SELECT COALESCE(SUM(amount_cents),0) FROM ' . MDO_Club_Ledger::table( 'gifts' ) . ' WHERE redeemed_user_id=0' );
		$pending_cards = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . MDO_Club_Ledger::table( 'gifts' ) . ' WHERE redeemed_user_id=0' );
		?>
		<div class="wrap"><h1>Club EMDO</h1>
			<p>Configura el porcentaje de recompensa. Los pagos anticipados y el uso de saldo no se habilitan hasta validar pasarela, impuestos, reembolsos y liquidaciones.</p>
			<?php if ( ! $ready ) : ?><div class="notice notice-warning inline"><p><strong>Club EMDO bloqueado para transacciones:</strong> falta habilitación técnica explícita <code>MDO_CLUB_RELEASE_APPROVED</code> tras auditoría y pruebas en staging. Guardar los ajustes no lo activará.</p></div><?php endif; ?>
			<p><strong>Saldo vivo de clientes:</strong> <?php echo wp_kses_post( wc_price( MDO_Club_Ledger::money( $wallet_cents ) ) ); ?>
				· <strong>Tarjetas sin canjear:</strong> <?php echo wp_kses_post( wc_price( MDO_Club_Ledger::money( $gift_cents ) ) ); ?> (<?php echo (int) $pending_cards; ?>).
				Son pasivos pendientes de consumo, no ventas de productos.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mdo_club_settings' ); ?>
				<input type="hidden" name="action" value="mdo_club_save">
				<table class="form-table">
					<tr><th><label for="mdo-club-rate">Recompensa por compra (%)</label></th><td>
						<input id="mdo-club-rate" type="number" min="0" max="5" step="0.1" name="reward_percent" value="<?php echo esc_attr( $percent ); ?>">
						<p class="description">Valor inicial: 1 %. Solo líneas de productos; no portes, recargas ni tarjetas regalo. Se acredita al completar el pedido.</p>
					</td></tr>
					<tr><th>Activación</th><td>
						<label><input type="checkbox" name="rewards_enabled" value="yes" <?php checked( self::configured( 'rewards' ) ); ?>> Activar recompensas</label><br>
						<label><input type="checkbox" name="prepaid_enabled" value="yes" <?php checked( self::configured( 'prepaid' ) ); ?>> Activar venta de recargas y tarjetas regalo</label><br>
						<label><input type="checkbox" name="checkout_enabled" value="yes" <?php checked( self::configured( 'checkout' ) ); ?>> Activar aplicación de saldo en checkout clásico</label>
						<p class="description"><strong>No activar pagos sin pruebas de extremo a extremo.</strong> La constante de desbloqueo técnico no equivale a autorización contractual o fiscal de Edenred.</p>
					</td></tr>
				</table>
				<?php submit_button( 'Guardar configuración' ); ?>
			</form>
			<p><a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=mdo-club-balances' ) ); ?>">Ver saldos de usuarios y tarjetas regalo</a></p>
			<p><strong>Devoluciones:</strong> no se ajusta automáticamente ningún saldo por reembolso. Revisar cada caso desde Saldos Club EMDO.</p>
			<p><strong>Publicación:</strong> se generan borradores de las páginas «Club EMDO» y «Tarjetas regalo». Publícalos al validar todo el circuito.</p>
			<?php self::render_reconciliation(); ?>
		</div>
		<?php
	}
	/**
	 * Conciliación de pagos mixtos. No sustituye los informes fiscales
	 * ni los importes de comisión/liquidación que calcule WCFM.
	 */
	private static function render_reconciliation(): void {
		if ( ! function_exists( 'wc_get_orders' ) ) { return; }
		$orders = wc_get_orders( array(
			'limit' => 20,
			'orderby' => 'date',
			'order' => 'DESC',
			'meta_key' => '_mdo_club_wallet_cents',
			'meta_value' => 0,
			'meta_compare' => '>',
		) );
		?>
		<h2>Conciliación: últimos pedidos con monedero</h2>
		<p>El productor debe facturar el valor completo del pedido; el pago bancario de WooCommerce puede ser inferior por el saldo Club aplicado. Es imprescindible cuadrarlo con las liquidaciones de WCFM.</p>
		<table class="widefat striped">
			<thead><tr><th>Pedido</th><th>Cliente</th><th>Venta facturable</th><th>Monedero</th><th>Pasarela</th><th>Cuadre</th></tr></thead>
			<tbody>
			<?php if ( ! $orders ) : ?><tr><td colspan="6">Sin pagos con monedero todavía.</td></tr><?php endif; ?>
			<?php foreach ( $orders as $order ) :
				$full = (int) $order->get_meta( '_mdo_club_full_total_cents' );
				$wallet = (int) $order->get_meta( '_mdo_club_wallet_cents' );
				$gateway = MDO_Club_Ledger::cents( $order->get_total() );
				$matched = $full > 0 && $full === $wallet + $gateway;
				?>
				<tr>
					<td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo (int) $order->get_id(); ?></a> · <?php echo esc_html( $order->get_status() ); ?></td>
					<td><?php echo esc_html( $order->get_billing_email() ); ?></td>
					<td><?php echo wp_kses_post( wc_price( MDO_Club_Ledger::money( $full ) ) ); ?></td>
					<td><?php echo wp_kses_post( wc_price( MDO_Club_Ledger::money( $wallet ) ) ); ?></td>
					<td><?php echo wp_kses_post( wc_price( MDO_Club_Ledger::money( $gateway ) ) ); ?></td>
					<td><?php echo $matched ? '<strong style="color:#17713b">Cuadrado</strong>' : '<strong style="color:#b32d2e">REVISAR</strong>'; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
	public static function save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Sin permiso.' ); }
		check_admin_referer( 'mdo_club_settings' );
		$rate = isset( $_POST['reward_percent'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['reward_percent'] ) ) : 1;
		update_option( 'mdo_club_reward_percent', (string) min( 5, max( 0, $rate ) ), false );
		foreach ( array( 'rewards', 'prepaid', 'checkout' ) as $name ) {
			update_option( 'mdo_club_' . $name . '_enabled', isset( $_POST[ $name . '_enabled' ] ) ? 'yes' : 'no', false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=mdo-club&saved=1' ) );
		exit;
	}
	public static function maybe_create_content(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! class_exists( 'WooCommerce' ) ) { return; }
		MDO_Club_Ledger::maybe_install();
		foreach ( array(
			'mdo_club_page' => array( 'club', 'Club EMDO', '[mdo_club_landing]' ),
			'mdo_club_gift_page' => array( 'tarjetas-regalo', 'Tarjetas regalo', '[mdo_club_gift_cards]' ),
		) as $option => $data ) {
			if ( get_option( $option ) ) { continue; }
			$existing = get_page_by_path( $data[0] );
			$id = $existing ? $existing->ID : wp_insert_post( array(
				'post_title' => $data[1], 'post_name' => $data[0], 'post_content' => $data[2],
				'post_type' => 'page', 'post_status' => 'publish',
			) );
			if ( $id && ! is_wp_error( $id ) ) { update_option( $option, (int) $id, false ); }
		}
		foreach ( array( 'wallet' => 'Recarga de monedero Club EMDO', 'gift' => 'Tarjeta regalo Club EMDO' ) as $kind => $title ) {
			$option = 'mdo_club_product_' . $kind;
			if ( wc_get_product( (int) get_option( $option ) ) ) { continue; }
			$product = new WC_Product_Simple();
			$product->set_name( $title );
			$product->set_status( 'publish' );
			$product->set_catalog_visibility( 'hidden' );
			$product->set_virtual( true );
			$product->set_sold_individually( true );
			$product->set_tax_status( 'none' ); // Bono polivalente: pendiente de validación fiscal.
			$product->set_regular_price( '1.00' ); // Sobrescrito con la cantidad validada de la sesión.
			$product->update_meta_data( '_mdo_club_kind', $kind );
			$product_id = $product->save();
			if ( $product_id ) { update_option( $option, $product_id, false ); }
		}
		if ( '1' !== get_option( 'mdo_club_endpoint_rewrite' ) ) {
			flush_rewrite_rules( false );
			update_option( 'mdo_club_endpoint_rewrite', '1', false );
		}
	}
	private static function product_kind( int $product_id ): string {
		if ( $product_id === (int) get_option( 'mdo_club_product_wallet' ) ) { return 'wallet'; }
		if ( $product_id === (int) get_option( 'mdo_club_product_gift' ) ) { return 'gift'; }
		return '';
	}
	private static function funds_html( int $cents ): string {
		return wc_price( MDO_Club_Ledger::money( $cents ) );
	}
	public static function account(): void {
		$user = get_current_user_id();
		if ( ! $user ) { echo '<p>Inicia sesión para ver tu monedero.</p>'; return; }
		$balance = MDO_Club_Ledger::balance( $user );
		self::styles();
		if ( function_exists( 'wc_print_notices' ) ) { wc_print_notices(); }
		?>
		<div class="mdo-club">
			<div class="mdo-club-hero mdo-club-hero--wallet">
				<div class="mdo-club-hero__heading">
					<span class="mdo-club-hero__eyebrow">CLUB EMDO</span>
					<h2>Mi monedero</h2>
					<p>Recarga saldo y canjea tus tarjetas regalo.</p>
				</div>
				<div class="mdo-club-hero__balance" aria-label="Saldo disponible">
					<span>Saldo disponible</span>
					<strong class="mdo-club-hero__amount"><?php echo wp_kses_post( self::funds_html( $balance ) ); ?></strong>
				</div>
			</div>
			<div class="mdo-club-columns">
				<section class="mdo-club-card"><h3>Recargar saldo</h3><p>Elige cuánto quieres añadir a tu monedero.</p>
					<?php self::purchase_form( 'wallet' ); ?>
				</section>
				<section class="mdo-club-card"><h3>Canjear tarjeta regalo</h3><p>Convierte una o varias tarjetas regalo en saldo acumulable.</p>
					<?php self::redeem_form(); ?>
				</section>
			</div>
			<section class="mdo-club-card"><h3>Mis recompensas</h3><p><?php if ( self::enabled( 'rewards' ) ) : ?>Cada vez que compras productos con tu cuenta, recuperas el <?php echo esc_html( wc_format_localized_decimal( self::percent() ) ); ?> % de su importe en este monedero. Cuando se confirme el pago, podrás consultar tu recompensa aquí.<?php if ( self::rewards_visible() ) : ?> Utiliza todo o parte de tu saldo en otra compra, sin importe mínimo. <a href="<?php echo esc_url( self::reward_info_url() ); ?>">Conoce las ventajas del Club EMDO</a>.<?php endif; ?><?php else : ?>Próximamente: acumula recompensas con tus compras para gastar en próximos pedidos.<?php endif; ?></p></section>
			<section class="mdo-club-card"><h3>Movimientos</h3>
				<table><thead><tr><th>Fecha</th><th>Concepto</th><th>Importe</th></tr></thead><tbody>
				<?php foreach ( MDO_Club_Ledger::movements( $user ) as $line ) : ?>
					<tr><td><?php echo esc_html( mysql2date( 'd/m/Y', $line['created_at'], false ) ); ?></td>
						<td><?php echo esc_html( self::kind_label( $line['kind'] ) ); ?><?php if ( $line['order_id'] ) : ?> · #<?php echo (int) $line['order_id']; ?><?php endif; ?></td>
						<td><?php echo esc_html( ( (int) $line['amount_cents'] > 0 ? '+' : '−' ) ); ?><?php echo wp_kses_post( self::funds_html( abs( (int) $line['amount_cents'] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody></table>
			</section>
		</div>
		<?php
	}
	private static function kind_label( string $kind ): string {
		return array( 'wallet' => 'Recarga', 'gift' => 'Tarjeta regalo', 'reward' => 'Recompensa', 'spend' => 'Compra', 'release' => 'Saldo devuelto', 'adjustment' => 'Ajuste' )[ $kind ] ?? 'Movimiento';
	}
	public static function gift_page(): string {
		ob_start();
		self::styles();
		if ( function_exists( 'wc_print_notices' ) ) { wc_print_notices(); }
		?>
		<div class="mdo-club mdo-club-gifts">
			<div class="mdo-club-hero"><span>UN DETALLE CON ORIGEN</span><h2>Tarjetas regalo Club EMDO</h2>
			<p>Regala una tarjeta para comprar en El Mercado de Origen.</p>
			<div class="mdo-club-gift-visual"><img src="<?php echo esc_url( self::gift_art_url() ); ?>" alt="Tarjeta regalo de El Mercado de Origen, con la dirección elmercadodeorigen.com" width="720" height="480" loading="eager" decoding="async"></div></div>
			<section class="mdo-club-card"><h3>Elige tu regalo</h3>
				<p>Elige el importe y a quién se la enviamos. Recibirá la tarjeta por correo y podrá usar su código en Mi monedero.</p>
				<?php self::purchase_form( 'gift' ); ?>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}
	public static function landing(): string {
		ob_start(); self::styles(); ?>
		<div class="mdo-club mdo-club-landing">
			<div class="mdo-club-hero">
				<span>EL MERCADO DE ORIGEN · CLUB EMDO</span>
				<h2>Tus compras de hoy te ayudan a ahorrar mañana</h2>
				<p><?php if ( self::rewards_visible() ) : ?>Queremos agradecerte que elijas comprar con nosotros. Por eso, cada vez que disfrutas de los productos de nuestros productores, una parte de lo que pagas vuelve a tu monedero.<?php else : ?>Descubre tu monedero y las ventajas del Club EMDO.<?php endif; ?></p>
			</div>
			<?php if ( self::rewards_visible() ) : ?>
			<section class="mdo-club-card mdo-club-reward-intro">
				<h3>Recupera el <?php echo esc_html( wc_format_localized_decimal( self::percent() ) ); ?> % de tus compras de productos</h3>
				<p>No son puntos ni necesitas guardar cupones. Acumulas euros en tu monedero y puedes utilizarlos para pagar todo o parte de otro pedido, sin importe mínimo para usar tu saldo.</p>
				<?php if ( self::preview_cents( 10000 ) > 0 ) : ?>
				<p class="mdo-club-reward-example"><strong>Un ejemplo:</strong> si compras 100 € en productos, recibirás <?php echo wp_kses_post( self::funds_html( self::preview_cents( 10000 ) ) ); ?> en tu monedero para tu próxima compra.</p>
				<?php endif; ?>
			</section>
			<section class="mdo-club-card">
				<h3>Así de fácil</h3>
				<div class="mdo-club-reward-steps">
					<div><span aria-hidden="true">01</span><h4>Compra como siempre</h4><p>Crea una cuenta gratuita o inicia sesión y elige los productos que más te gusten.</p></div>
					<div><span aria-hidden="true">02</span><h4>Acumula saldo</h4><p>Cuando confirmemos el pago de tu pedido, añadiremos tu recompensa al monedero. Puedes consultar tu saldo y tus movimientos en cualquier momento.</p></div>
					<div><span aria-hidden="true">03</span><h4>Disfruta de tu ahorro</h4><p>En tu siguiente pedido, elige cuánto saldo quieres utilizar al finalizar la compra. Si lo prefieres, guárdalo para otra ocasión.</p></div>
				</div>
				<a class="button" href="<?php echo esc_url( wc_get_account_endpoint_url( 'monedero' ) ); ?>">Ir a mi monedero</a>
			</section>
			<section class="mdo-club-card">
				<h3>Un monedero para todos nuestros productores</h3>
				<p>Imagina que hoy compras aceite de oliva y la próxima vez te apetece un buen jamón. El saldo que has acumulado con el aceite te servirá también para el jamón. Esa es una de las ventajas de comprar en El Mercado de Origen.</p>
			</section>
			<section class="mdo-club-card mdo-club-reward-faq">
				<h3>Preguntas frecuentes</h3>
				<details><summary>¿Tengo que hacer algo especial para acumular saldo?</summary><p>No. Solo necesitas comprar con tu sesión iniciada. La recompensa se añade automáticamente cuando se confirma el pago.</p></details>
				<details><summary>¿Sobre qué importe se calcula mi recompensa?</summary><p>Sobre el precio de los productos, con IVA y después de aplicar descuentos. No se incluyen los gastos de envío, otros cargos, las recargas de saldo ni las tarjetas regalo.</p></details>
				<details><summary>¿Hay un importe mínimo para utilizar el saldo?</summary><p>No. Puedes usar todo o parte del saldo disponible en otra compra de productos, hasta cubrir el importe del pedido. Las condiciones habituales de cada producto y envío siguen siendo aplicables.</p></details>
				<details><summary>¿Dónde puedo consultar mi saldo?</summary><p>En Mi cuenta, dentro de Club EMDO, encontrarás tu monedero y el historial de movimientos.</p></details>
			</section>
			<?php endif; ?>
			<section class="mdo-club-card">
				<h3>Tu monedero, también para regalar</h3>
				<p>Además de las recompensas de tus compras, puedes consultar tu saldo y, cuando estén disponibles, recargarlo o canjear tarjetas regalo.</p>
				<a class="button" href="<?php echo esc_url( wc_get_account_endpoint_url( 'monedero' ) ); ?>">Mi monedero</a>
				<a class="button" href="<?php echo esc_url( get_permalink( (int) get_option( 'mdo_club_gift_page' ) ) ); ?>">Tarjetas regalo</a>
			</section>
		</div>
		<?php return (string) ob_get_clean();
	}
	private static function amount_buttons(): void {
		echo '<div class="mdo-club-amounts">';
		foreach ( array( 25, 50, 100 ) as $amount ) {
			echo '<button type="button" class="button" data-mdo-amount="' . (int) $amount . '">' . esc_html( $amount . ' €' ) . '</button> ';
		}
		echo '</div>';
	}
	private static function purchase_form( string $kind ): void {
		if ( ! self::enabled( 'prepaid' ) ) { echo '<p class="mdo-club-note">Las recargas y tarjetas regalo estarán disponibles próximamente.</p>'; return; }
		if ( 'wallet' === $kind && ! is_user_logged_in() ) { echo '<p>Inicia sesión para recargar tu monedero.</p>'; return; }
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mdo-club-buy">
			<input type="hidden" name="action" value="mdo_club_purchase">
			<?php wp_nonce_field( 'mdo_club_buy' ); ?>
			<input type="hidden" name="mdo_club_form" value="buy">
			<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
			<?php self::amount_buttons(); ?>
			<label>Importe personalizado (€)<input type="number" name="amount" min="10" max="500" step="0.01" value="25" required></label>
			<?php if ( 'gift' === $kind ) : ?>
				<label>Correo de la persona que recibirá la tarjeta<input type="email" name="recipient_email" maxlength="190" required></label>
				<label>Mensaje (opcional)<textarea name="gift_message" maxlength="350" rows="3"></textarea></label>
			<?php endif; ?>
			<button class="button alt" type="submit"><?php echo 'gift' === $kind ? 'Continuar al pago' : 'Recargar y continuar al pago'; ?></button>
		</form>
		<?php self::amount_script(); ?>
		<?php
	}
	private static function redeem_form(): void {
		if ( ! self::enabled( 'prepaid' ) ) { echo '<p class="mdo-club-note">El canje estará disponible próximamente.</p>'; return; }
		if ( ! is_user_logged_in() ) { echo '<p>Inicia sesión para canjear tu tarjeta.</p>'; return; }
		?>
		<form method="post" class="mdo-club-redeem">
			<?php wp_nonce_field( 'mdo_club_redeem' ); ?>
			<input type="hidden" name="mdo_club_form" value="redeem">
			<label>Código de tarjeta regalo<input type="text" name="gift_code" maxlength="64" placeholder="Introduce los 20 números" inputmode="numeric" autocomplete="off" required></label>
			<div class="mdo-club-redeem__actions">
				<button type="submit" class="button">Canjear</button>
				<a class="button" href="<?php echo esc_url( get_permalink( (int) get_option( 'mdo_club_gift_page' ) ) ); ?>">Comprar tarjeta</a>
			</div>
		</form>
		<?php
	}
	private static function amount_script(): void {
		?><script>
		document.querySelectorAll('.mdo-club-buy').forEach(function(form){
			form.querySelectorAll('[data-mdo-amount]').forEach(function(button){
				button.addEventListener('click',function(){form.querySelector('[name="amount"]').value=button.dataset.mdoAmount;});
			});
		});
		</script><?php
	}
	private static function styles(): void {
		?><style>
		.mdo-club{max-width:920px;margin:20px auto;color:#224334;font-family:inherit}
		.mdo-club-landing .mdo-club-reward-example{background:#f0f5ed;border-radius:10px;padding:14px 16px;margin:14px 0 0;color:#28533a}.mdo-club-landing .mdo-club-reward-steps{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;margin:20px 0}.mdo-club-landing .mdo-club-reward-steps>div{border:1px solid #e0e8db;border-radius:12px;padding:16px}.mdo-club-landing .mdo-club-reward-steps span{color:#58714d;font-weight:700;font-size:12px}.mdo-club-landing .mdo-club-reward-steps h4{font-size:17px;margin:8px 0;color:#224334}.mdo-club-landing .mdo-club-reward-steps p{margin:0;line-height:1.6}.mdo-club-landing .mdo-club-reward-faq details{border-top:1px solid #dfe6db;padding:14px 0}.mdo-club-landing .mdo-club-reward-faq summary{cursor:pointer;color:#224334;font-weight:650}.mdo-club-landing .mdo-club-reward-faq details p{margin:10px 0 0;line-height:1.6}@media(max-width:720px){.mdo-club-landing .mdo-club-reward-steps{grid-template-columns:1fr;gap:10px}}
		.mdo-club-hero{background:#193e30;color:#fff7e8;border-radius:20px;padding:34px;margin-bottom:22px}
		.mdo-club-hero>span{font-size:11px;letter-spacing:.17em;font-weight:750;opacity:.8}
		.mdo-club-hero h2{color:#fff7e8;margin:12px 0;font-size:clamp(26px,4vw,42px)}
		.mdo-club-hero p{color:#edf1e7}.mdo-club-hero>strong{font-size:32px;color:#fff}.mdo-club-balance-breakdown{display:flex;flex-wrap:wrap;gap:16px;margin-top:14px;font-size:13px;color:#e8f1e7}
		.mdo-club .mdo-club-hero,.mdo-club .mdo-club-hero :is(h2,h3,p,span,strong,small,b,.amount,.woocommerce-Price-currencySymbol){color:#fffdf5!important;-webkit-text-fill-color:#fffdf5!important}
		.mdo-club .mdo-club-hero>span{color:#e5d6b4!important;-webkit-text-fill-color:#e5d6b4!important}
		.mdo-club .mdo-club-hero>p{color:#e5eee5!important;-webkit-text-fill-color:#e5eee5!important}
		/* Wallet hero: stable alignment, strong contrast, no split currency. */
		.mdo-club .mdo-club-hero--wallet{
			display:grid!important;grid-template-columns:minmax(0,1fr) minmax(190px,max-content);
			align-items:center!important;gap:clamp(18px,3vw,36px)!important;
			padding:clamp(25px,3vw,37px)!important;
			background:linear-gradient(120deg,#193d30 0%,#28563d 100%)!important;
		}
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__heading{min-width:0;text-align:left!important}
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__eyebrow{display:block!important;font-size:11px;letter-spacing:.16em;font-weight:750;color:#e8d7b2!important;-webkit-text-fill-color:#e8d7b2!important}
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__heading h2{font-family:Georgia,'Times New Roman',serif;text-align:left!important;font-size:clamp(30px,3.3vw,40px)!important;line-height:1.2!important;margin:13px 0 10px!important;color:#fffdf5!important}
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__heading p{text-align:left!important;margin:0!important;font-size:14px!important;line-height:1.6!important;color:#e6eee6!important;-webkit-text-fill-color:#e6eee6!important}
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__balance{
			min-width:0;display:flex;flex-direction:column;align-items:flex-start;justify-content:center;
			padding:20px 24px;border-radius:15px;border:1px solid rgba(255,255,255,.20);
			background:rgba(255,255,255,.085);text-align:left!important;
		}
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__balance>span{display:block!important;font-size:12px!important;font-weight:650!important;letter-spacing:.02em;color:#e9eee6!important;-webkit-text-fill-color:#e9eee6!important}
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__amount{display:block!important;font-size:clamp(28px,3.1vw,36px)!important;font-weight:800!important;line-height:1.2!important;margin-top:8px!important;white-space:nowrap!important;color:#fffdf5!important}
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__amount .woocommerce-Price-amount,
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__amount .woocommerce-Price-amount bdi,
		.mdo-club .mdo-club-hero--wallet .mdo-club-hero__amount .woocommerce-Price-currencySymbol{
			display:inline!important;white-space:nowrap!important;float:none!important;font-size:inherit!important;line-height:inherit!important;
		}
		.mdo-club .mdo-club-card h3{color:#224334!important;-webkit-text-fill-color:#224334!important;text-align:left!important;font-weight:750!important}
		.mdo-club .mdo-club-card>p{color:#5c6d60!important;-webkit-text-fill-color:#5c6d60!important}
		@media(max-width:690px){
			.mdo-club .mdo-club-hero--wallet{grid-template-columns:minmax(0,1fr)!important;gap:20px!important}
			.mdo-club .mdo-club-hero--wallet .mdo-club-hero__balance{max-width:100%;padding:18px 20px}
			.mdo-club .mdo-club-hero--wallet .mdo-club-hero__amount{font-size:clamp(27px,7vw,34px)!important}
		}
		.mdo-club-columns{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
		.mdo-club-card{padding:22px;margin-bottom:16px;background:#fffdfa;border:1px solid #eee7dc;border-radius:16px}
		.mdo-club-card h3{color:#224334;margin:0 0 10px}.mdo-club-card p{line-height:1.6}
		.mdo-club form label{display:block;font-weight:600;margin:12px 0 8px}
		.mdo-club input,.mdo-club textarea{width:100%;max-width:100%;box-sizing:border-box;padding:11px;border:1px solid #d7ddd4;border-radius:9px;background:#fff}
		.mdo-club .button{background:#28513c;color:#fff;border:0;border-radius:10px;padding:10px 14px;display:inline-block;margin:6px 5px 0 0;cursor:pointer}
		/* Acciones equivalentes: canjear saldo existente o comprar tarjeta nueva. */
		.mdo-club .mdo-club-redeem__actions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;width:100%;margin-top:18px}
		.mdo-club .mdo-club-redeem__actions > :is(button.button,a.button){
			display:flex!important;align-items:center!important;justify-content:center!important;
			width:100%!important;min-width:0!important;min-height:48px!important;
			padding:10px 12px!important;margin:0!important;
			border:1px solid #28513c!important;border-radius:10px!important;
			background:#28513c!important;color:#fff!important;
			font-weight:750!important;font-size:13px!important;line-height:1.35!important;
			text-align:center!important;text-decoration:none!important;
			white-space:normal!important;box-sizing:border-box!important;
		}
		.mdo-club .mdo-club-redeem__actions > :is(button.button,a.button):hover,
		.mdo-club .mdo-club-redeem__actions > :is(button.button,a.button):focus-visible{background:#1d3e2d!important;color:#fff!important}
		@media(max-width:360px){.mdo-club .mdo-club-redeem__actions{gap:8px}.mdo-club .mdo-club-redeem__actions > :is(button.button,a.button){padding:10px 7px!important;font-size:12px!important}}

		.mdo-club .mdo-club-card>a.button{display:inline-flex!important;align-items:center!important;justify-content:center!important;text-align:center!important}
		.mdo-club-amounts .button{background:#f4eee3;color:#234b37}.mdo-club-note{font-style:italic}
		.mdo-club table{width:100%;border-collapse:collapse}.mdo-club td,.mdo-club th{padding:10px;border-bottom:1px solid #eee;text-align:left}
		.mdo-club-gift-visual{width:min(100%,720px);margin:25px auto 0;border-radius:18px;overflow:hidden;box-shadow:0 20px 50px rgba(0,0,0,.25);background:#ead9bd}
		.mdo-club-gift-visual img{display:block;width:100%;max-width:100%;height:auto;border-radius:18px}
		@media(max-width:700px){.mdo-club-columns{grid-template-columns:1fr}.mdo-club-hero{padding:24px}.mdo-club-card{padding:16px}}
		</style><?php
	}
	/**
	 * New purchase forms post to /wp-admin/admin-post.php to bypass page
	 * caches. The old same-page POST remains supported for cached HTML.
	 */
	public static function handle_purchase_post(): void {
		if ( ! function_exists( 'WC' ) ) {
			wp_die( 'WooCommerce no está disponible.' );
		}
		self::submit_purchase();
	}
	public static function handle_forms(): void {
		if ( empty( $_POST['mdo_club_form'] ) || ! function_exists( 'WC' ) ) { return; }
		$action = sanitize_key( wp_unslash( $_POST['mdo_club_form'] ) );
		if ( 'redeem' === $action ) {
			self::ensure_cart_session();
			check_admin_referer( 'mdo_club_redeem' );
			if ( ! self::enabled( 'prepaid' ) || ! is_user_logged_in() ) {
				wc_add_notice( 'Inicia sesión para canjear la tarjeta.', 'error' );
			} elseif ( MDO_Club_Ledger::redeem( get_current_user_id(), sanitize_text_field( wp_unslash( $_POST['gift_code'] ?? '' ) ) ) ) {
				wc_add_notice( 'Tarjeta regalo incorporada a tu monedero.', 'success' );
			} else {
				wc_add_notice( 'El código no es válido o ya fue canjeado.', 'error' );
			}
			wp_safe_redirect( wp_get_referer() ?: wc_get_page_permalink( 'myaccount' ) );
			exit;
		}
		// Support purchases submitted from older cached Club pages.
		if ( 'buy' === $action && empty( $_POST['action'] ) ) {
			self::submit_purchase();
		}
	}
	private static function ensure_cart_session(): void {
		if ( ! function_exists( 'WC' ) ) { return; }
		if ( function_exists( 'wc_load_cart' ) && ( ! WC()->cart || ! WC()->session ) ) {
			wc_load_cart();
		}
		// Guest purchases need a cookie before the checkout redirect.
		if ( WC()->session && method_exists( WC()->session, 'set_customer_session_cookie' ) ) {
			WC()->session->set_customer_session_cookie( true );
		}
	}
	public static function prepare_prepaid_cart( string $kind, int $amount, string $email, string $message ): bool {
		self::ensure_cart_session();
		if ( ! WC()->cart ) {
			wc_add_notice( 'No se pudo iniciar el carrito. Inténtalo de nuevo.', 'error' );
			return false;
		}
		$product_id = (int) get_option( 'mdo_club_product_' . $kind );
		$product = $product_id > 0 ? wc_get_product( $product_id ) : false;
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_virtual() ) {
			wc_add_notice( 'No se ha podido preparar la tarjeta o recarga. Contacta con nosotros.', 'error' );
			return false;
		}
		// Every prepaid product starts a new standalone order. Validate first
		// so an unavailable item cannot destroy the customer's existing cart.
		if ( ! WC()->cart->is_empty() ) {
			WC()->cart->empty_cart();
		}
		self::$adding_club = true;
		try {
			$added = WC()->cart->add_to_cart( $product_id, 1, 0, array(), array(
				'mdo_club_kind' => $kind,
				'mdo_club_amount_cents' => $amount,
				'mdo_club_recipient' => $email,
				'mdo_club_message' => $message,
				'mdo_club_unique' => wp_generate_uuid4(),
			) );
		} finally {
			self::$adding_club = false;
		}
		if ( ! $added ) {
			wc_add_notice( 'No se pudo añadir la tarjeta regalo o recarga al carrito. Inténtalo de nuevo.', 'error' );
			return false;
		}
		WC()->cart->calculate_totals();
		if ( WC()->session && method_exists( WC()->session, 'save_data' ) ) {
			WC()->session->save_data();
		}
		return true;
	}
	private static function submit_purchase(): void {
		check_admin_referer( 'mdo_club_buy' );
		self::ensure_cart_session();
		$kind = sanitize_key( wp_unslash( $_POST['kind'] ?? '' ) );
		$amount = MDO_Club_Ledger::cents( wp_unslash( $_POST['amount'] ?? 0 ) );
		$email = sanitize_email( wp_unslash( $_POST['recipient_email'] ?? '' ) );
		$message = sanitize_textarea_field( wp_unslash( $_POST['gift_message'] ?? '' ) );
		$fallback = 'gift' === $kind
			? get_permalink( (int) get_option( 'mdo_club_gift_page' ) )
			: wc_get_account_endpoint_url( 'monedero' );
		if ( ! self::enabled( 'prepaid' ) ) {
			wc_add_notice( 'Las tarjetas regalo y recargas no están disponibles ahora mismo.', 'error' );
		} elseif ( ! in_array( $kind, array( 'wallet', 'gift' ), true )
			|| $amount < 1000 || $amount > 50000
			|| ( 'gift' === $kind && ! is_email( $email ) )
			|| ( 'wallet' === $kind && ! is_user_logged_in() ) ) {
			wc_add_notice( 'Revisa el importe (de 10 a 500 €) y el correo del destinatario.', 'error' );
		} elseif ( self::prepare_prepaid_cart( $kind, $amount, $email, $message ) ) {
			wp_safe_redirect( wc_get_checkout_url(), 303 );
			exit;
		}
		$destination = wp_get_referer() ?: $fallback;
		wp_safe_redirect( $destination, 303 );
		exit;
	}
	public static function validate_cart( bool $valid, int $product_id ): bool {
		$kind = self::product_kind( $product_id );
		if ( $kind && ( ! self::enabled( 'prepaid' ) || ! self::$adding_club ) ) { return false; }
		if ( WC()->cart && ! WC()->cart->is_empty() ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				if ( ! empty( $item['mdo_club_kind'] ) ) { return false; }
			}
		}
		return $valid;
	}
	public static function no_coupons_for_prepaid( bool $valid, $coupon ): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) { return $valid; }
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['mdo_club_kind'] ) ) { return false; }
		}
		return $valid;
	}
	public static function check_prepaid_cart(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) { return; }
		$items = WC()->cart->get_cart();
		$prepaid = array_filter( $items, static function( $item ) {
			return ! empty( $item['mdo_club_kind'] );
		} );
		if ( ! $prepaid ) { return; }
		if ( ! self::enabled( 'prepaid' ) || 1 !== count( $items ) || WC()->cart->get_applied_coupons() ) {
			wc_add_notice( 'Las recargas y tarjetas regalo requieren un pedido separado.', 'error' );
		}
		foreach ( $prepaid as $item ) {
			$kind = sanitize_key( $item['mdo_club_kind'] );
			$cents = (int) ( $item['mdo_club_amount_cents'] ?? 0 );
			$email = sanitize_email( $item['mdo_club_recipient'] ?? '' );
			if (
				1 !== (int) $item['quantity']
				|| self::product_kind( (int) $item['product_id'] ) !== $kind
				|| $cents < 1000 || $cents > 50000
				|| ( 'wallet' === $kind && ! is_user_logged_in() )
				|| ( 'gift' === $kind && ! is_email( $email ) )
			) {
				wc_add_notice( 'Los datos de la tarjeta regalo o recarga no son válidos.', 'error' );
				break;
			}
		}
	}
	public static function prepaid_gateways( array $gateways ): array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) { return $gateways; }
		$prepaid = false;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['mdo_club_kind'] ) ) { $prepaid = true; break; }
		}
		if ( ! $prepaid ) { return $gateways; }
		// Mostrar los medios disponibles en la tienda, incluyendo transferencia y Bizum.
		// Solo se excluye contra reembolso: no tiene sentido para productos virtuales.
		// La transferencia o cualquier método manual exige confirmar el cobro
		// cambiando el pedido a Completado antes de emitir saldo o tarjeta regalo.
		foreach ( array( 'cod' ) as $gateway_id ) {
			unset( $gateways[ $gateway_id ] );
		}
		return $gateways;
	}
	public static function price_topups( $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) { return; }
		foreach ( $cart->get_cart() as $item ) {
			if ( ! empty( $item['mdo_club_kind'] ) && isset( $item['mdo_club_amount_cents'] ) ) {
				$amount = (int) $item['mdo_club_amount_cents'];
				if ( $amount >= 1000 && $amount <= 50000 ) {
					$item['data']->set_price( MDO_Club_Ledger::money( $amount ) );
				}
			}
		}
	}
	public static function line_metadata( $item, $cart_key, $values, $order ): void {
		if ( empty( $values['mdo_club_kind'] ) ) { return; }
		foreach ( array(
			'_mdo_club_kind' => sanitize_key( $values['mdo_club_kind'] ),
			'_mdo_club_amount_cents' => (int) $values['mdo_club_amount_cents'],
			'_mdo_club_recipient' => sanitize_email( $values['mdo_club_recipient'] ),
			'_mdo_club_message' => sanitize_textarea_field( $values['mdo_club_message'] ),
		) as $key => $val ) { $item->add_meta_data( $key, $val, true ); }
	}
	public static function is_prepaid( $order ): bool {
		if ( ! $order instanceof WC_Order ) { return false; }
		foreach ( $order->get_items() as $item ) {
			if ( in_array( $item->get_meta( '_mdo_club_kind' ), array( 'wallet', 'gift' ), true ) ) { return true; }
		}
		return false;
	}
	public static function issue_prepaid( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->is_paid() || ! self::is_prepaid( $order ) ) { return; }
		// Las pasarelas online invocan payment_complete; en transferencia/Bizum
		// manual, el administrador confirma el pago al completar el pedido.
		// Nunca se emite saldo desde un pedido pendiente o en espera.
		// No emitir dinero si el cliente pagó menos que el valor comprado.
		// Protege frente a cupones, edición de cantidades, ajustes manuales y
		// otras extensiones que cambien el total incluso tras validar el carrito.
		$lines = $order->get_items( 'line_item' );
		if ( 1 !== count( $lines ) || $order->get_items( 'coupon' ) ) {
			$order->add_order_note( 'BLOQUEO Club EMDO: el pedido de saldo contiene líneas adicionales o descuentos.' );
			return;
		}
		$only_item = reset( $lines );
		$declared_cents = (int) $only_item->get_meta( '_mdo_club_amount_cents' );
		if (
			1 !== (int) $only_item->get_quantity()
			|| $declared_cents < 1000 || $declared_cents > 50000
			|| MDO_Club_Ledger::cents( $only_item->get_total() + $only_item->get_total_tax() ) !== $declared_cents
			|| MDO_Club_Ledger::cents( $order->get_total() ) !== $declared_cents
		) {
			$order->add_order_note( 'BLOQUEO Club EMDO: el importe pagado no coincide con el saldo solicitado. Revisar y reembolsar manualmente; no se ha emitido saldo.' );
			return;
		}
		foreach ( $lines as $item_id => $item ) {
			$kind = $item->get_meta( '_mdo_club_kind' );
			$cents = (int) $item->get_meta( '_mdo_club_amount_cents' );
			if ( ! in_array( $kind, array( 'gift', 'wallet' ), true ) || $cents < 1000 ) { continue; }
			if ( 'wallet' === $kind ) {
				$user_id = (int) $order->get_customer_id();
				if ( $user_id && MDO_Club_Ledger::change( $user_id, $cents, 'topup:' . $order_id . ':' . $item_id, 'wallet', $order_id ) ) {
					$order->add_order_note( 'Club: recarga de monedero registrada.' );
				}
			} else {
				$email = sanitize_email( $item->get_meta( '_mdo_club_recipient' ) );
				if ( MDO_Club_Ledger::issue_gift( $order_id, $item_id, $cents, $email ) && ! $item->get_meta( '_mdo_club_gift_sent' ) ) {
					if ( self::send_gift( $email, $order_id, $item_id, $cents, (string) $item->get_meta( '_mdo_club_message' ) ) ) {
						$item->update_meta_data( '_mdo_club_gift_sent', 'yes' ); $item->save();
						$order->add_order_note( 'Club: tarjeta regalo enviada a ' . $email );
					} else { $order->add_order_note( 'Club: no se pudo enviar la tarjeta regalo. Requiere reenvío.' ); }
				}
			}
		}
	}
	private static function gift_art_url(): string {
		return plugins_url( 'assets/club-emdo-tarjeta-regalo.jpg', MDO_SUPPLIER_SYNC_FILE );
	}
	private static function send_gift( string $email, int $order_id, int $item_id, int $cents, string $message ): bool {
		$code = MDO_Club_Ledger::issued_gift_code( $order_id, $item_id );
		$site = home_url( '/' );
		$account = wc_get_page_permalink( 'myaccount' );
		$body = '<div style="background:#f6f2e8;padding:32px 12px;font-family:Arial,sans-serif">'
			. '<div style="max-width:600px;margin:auto;background:#fffdf7;border-radius:18px;overflow:hidden">'
			. '<div style="background:#1b4533;padding:28px;color:#fff">'
			. '<div style="font-size:12px;letter-spacing:2px">EL MERCADO DE ORIGEN</div>'
			. '<h1 style="font-family:Georgia,serif;font-size:32px;color:#fff">Un regalo con origen</h1>'
			. '<p style="color:#f2e6d1">Alguien ha pensado en ti.</p></div>'
			. '<div style="padding:22px 22px 0;text-align:center"><img src="' . esc_url( self::gift_art_url() ) . '" alt="Tarjeta regalo de El Mercado de Origen - elmercadodeorigen.com" width="556" style="width:100%;max-width:556px;height:auto;display:block;border:0;border-radius:12px;margin:0 auto"></div>'
			. '<div style="margin:25px;padding:28px;border-radius:15px;background:#f4e8d3;color:#234533;text-align:center">'
			. '<div style="letter-spacing:2px;font-size:12px">TARJETA REGALO · CLUB EMDO</div>'
			. '<div style="font-family:Georgia,serif;font-size:36px;margin:16px 0">' . esc_html( wp_strip_all_tags( self::funds_html( $cents ) ) ) . '</div>'
			. '<div style="font-size:20px;letter-spacing:2px;font-weight:bold;white-space:normal;overflow-wrap:anywhere">' . esc_html( $code ) . '</div></div>'
			. ( $message ? '<p style="margin:25px;color:#355140">' . nl2br( esc_html( $message ) ) . '</p>' : '' )
			. '<p style="padding:0 25px;color:#365242">Crea una cuenta o inicia sesión, abre Mi monedero y canjea el código. Puedes acumular varias tarjetas regalo.</p>'
			. '<p style="padding:0 25px 28px"><a href="' . esc_url( $account ) . '" style="background:#28533c;color:#fff;padding:14px 22px;text-decoration:none;border-radius:9px;display:inline-block">Canjear tarjeta</a></p>'
			. '<p style="padding:0 25px 25px;font-size:12px;color:#7d8b80">' . esc_html( $site ) . '</p></div></div>';
		return wp_mail( $email, 'Tu tarjeta regalo de Club EMDO', $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
	}
	/**
	 * Reward eligibility belongs to the authenticated checkout session, not to
	 * an email address or a customer ID attached to the order at a later date.
	 * Classic checkout persists this metadata when WooCommerce saves the order.
	 */
	public static function capture_reward_checkout_identity( $order ): void {
		if ( ! $order instanceof WC_Order ) { return; }
		$user_id = is_user_logged_in() ? (int) get_current_user_id() : 0;
		if ( $user_id > 0
			&& $user_id === (int) $order->get_customer_id()
			&& get_user_by( 'id', $user_id ) ) {
			$order->update_meta_data( '_mdo_club_checkout_user_id', $user_id );
		} else {
			// In particular, a reused Store API draft must not retain an old login.
			$order->delete_meta_data( '_mdo_club_checkout_user_id' );
		}
	}
	/**
	 * Checkout Blocks / Store API: the order has already been saved, so persist
	 * the checkout identity before the payment gateway can confirm its payment.
	 */
	public static function capture_store_api_reward_checkout_identity( $order ): void {
		if ( ! $order instanceof WC_Order ) { return; }
		self::capture_reward_checkout_identity( $order );
		$order->save();
	}
	public static function award_reward( int $order_id ): void {
		if ( ! self::enabled( 'rewards' ) ) { return; }
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->is_paid() || ! $order->get_date_paid() || self::is_prepaid( $order ) ) { return; }
		$customer_id = (int) $order->get_customer_id();
		// A registered account alone does not suffice: it must have been logged
		// in during checkout. Never assign a reward by matching billing email.
		if ( $customer_id <= 0
			|| $customer_id !== (int) $order->get_meta( '_mdo_club_checkout_user_id' )
			|| ! get_user_by( 'id', $customer_id )
			|| (int) $order->get_meta( '_mdo_club_award_cents' ) > 0 ) {
			return;
		}
		$eligible = 0;
		// Only discounted product line totals (including product tax) qualify.
		// Shipping, shipping tax and order fees are never part of this sum.
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( self::product_kind( (int) $item->get_product_id() ) ) { continue; }
			$eligible += MDO_Club_Ledger::cents( (float) $item->get_total() + (float) $item->get_total_tax() );
		}
		$amount = (int) round( $eligible * self::percent() / 100 );
		if ( $amount > 0 && MDO_Club_Ledger::change( (int) $order->get_customer_id(), $amount, 'reward:' . $order_id, 'reward', $order_id ) ) {
			$order->update_meta_data( '_mdo_club_award_cents', $amount );
			$order->save();
		}
	}
	/**
	 * Show Club EMDO credits near the beginning of the customer's paid-order
	 * email. The stored, already-awarded amount is the only source of truth:
	 * no projected rewards and no new monetary operations during email send.
	 *
	 * @param WC_Order $order         WooCommerce order.
	 * @param bool     $sent_to_admin Admin vs customer recipient.
	 * @param bool     $plain_text    HTML vs text template.
	 * @param WC_Email $email         Actual WooCommerce email class.
	 */
	public static function customer_reward_email( $order, $sent_to_admin, $plain_text, $email ): void {
		if ( ! $order instanceof WC_Order
			|| $sent_to_admin
			|| ! $email instanceof WC_Email
			|| ! in_array( $email->id, array( 'customer_processing_order', 'customer_completed_order' ), true )
			|| ! $order->is_paid()
			|| ! (int) $order->get_customer_id()
			|| ! get_user_by( 'id', (int) $order->get_customer_id() )
			|| self::is_prepaid( $order ) ) {
			return;
		}
		$reward_cents = (int) $order->get_meta( '_mdo_club_award_cents' );
		if ( $reward_cents <= 0 ) { return; }
		echo self::reward_email_snippet( $reward_cents, (bool) $plain_text, (string) $order->get_currency() );
	}
	/**
	 * Reusable presentation: the sample email and the actual order email
	 * render exactly the same earned-reward block.
	 */
	public static function reward_email_snippet( int $reward_cents, bool $plain_text = false, string $currency = 'EUR' ): string {
		if ( $reward_cents <= 0 ) { return ''; }
		// wc_price() may contain HTML entities such as &nbsp; for the euro
		// separator. Decode before escaping so emails show a clean amount.
		$amount = html_entity_decode( wp_strip_all_tags( wc_price(
			MDO_Club_Ledger::money( $reward_cents ),
			array( 'currency' => $currency )
		) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$url = wc_get_account_endpoint_url( 'monedero' );
		if ( $plain_text ) {
			return "\nCLUB EMDO · TU RECOMPENSA\n"
				. "¡Tu compra tiene recompensa!\n"
				. "Hemos añadido " . $amount . " a tu monedero de Club EMDO.\n"
				. "Ya puedes utilizar ese saldo en tus próximas compras.\n"
				. "Ver mi monedero: " . $url . "\n\n";
		}
		return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%"'
			. ' style="border-collapse:separate;margin:18px 0 26px;background-color:#f4f8f1;border:1px solid #d8e6d5;border-radius:14px">'
			. '<tr><td style="padding:25px 26px;font-family:Arial,Helvetica,sans-serif;color:#254936">'
			. '<p style="margin:0 0 11px;color:#607d64;font-size:11px;line-height:1.5;font-weight:700;letter-spacing:1.6px">CLUB EMDO · TU RECOMPENSA</p>'
			. '<p style="margin:0 0 9px;font-family:Georgia,serif;font-size:25px;line-height:1.25;font-weight:bold;color:#1c4732">¡Tu compra tiene recompensa!</p>'
			. '<p style="margin:0 0 10px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.7;color:#345544">'
			. 'Hemos añadido <strong style="color:#1c4732;white-space:nowrap">' . esc_html( $amount ) . '</strong>'
			. ' a tu monedero de Club EMDO. Ya puedes utilizar ese saldo en tus próximas compras.</p>'
			. '<p style="margin:19px 0 0"><a href="' . esc_url( $url ) . '"'
			. ' style="display:inline-block;background-color:#28513c;color:#ffffff!important;text-decoration:none;border-radius:9px;'
			. 'padding:13px 21px;font-size:13px;font-weight:700;line-height:1.4">Ver mi monedero</a></p>'
			. '</td></tr></table>';
	}
	public static function skip_supplier_email( bool $enabled, $order ): bool {
		return self::is_prepaid( $order ) ? false : $enabled;
	}
	public static function refund_notice( int $order_id, int $refund_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) { return; }
		if ( self::is_prepaid( $order )
			|| (int) $order->get_meta( '_mdo_club_award_cents' ) > 0
			|| (int) $order->get_meta( '_mdo_club_wallet_cents' ) > 0 ) {
			$order->add_order_note(
				'Club EMDO: hay saldo o tarjetas regalo implicados. El reembolso NO modifica automáticamente el monedero. Revisar el caso y, si procede, ajustar manualmente el saldo en EMDO > Saldos Club EMDO.'
			);
		}
	}
}