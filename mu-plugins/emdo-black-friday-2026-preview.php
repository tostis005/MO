<?php
/**
 * Plugin Name: EMDO — Black Friday 2026 (campaña preparada)
 * Description: Landing de Black Friday y cortinilla pública diaria. No modifica precios, cupones, monedero ni carrito.
 * Version: 1.0.0
 * Author: El Mercado de Origen
 *
 * Copia independiente del tema para no sincronizar ni sustituir files de producción.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The 2026 seasonal campaign has ended. Keep the historical implementation
// available for review, but do not register its public promotional hooks.
if ( 'yes' !== get_option( 'emdo_2026_seasonal_campaign_enabled', 'no' ) ) {
	add_action( 'template_redirect', static function (): void {
		$uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
		$path = trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		if ( ! preg_match( '~^(?:en/)?(?:cyber-monday-2026|black-friday-2026|vista-previa-black-friday-2026)$~i', $path ) ) {
			return;
		}
		global $wp_query;
		if ( $wp_query instanceof WP_Query ) {
			$wp_query->set_404();
		}
		status_header( 404 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex', true );
		remove_action( 'template_redirect', 'redirect_canonical' );
		remove_action( 'template_redirect', 'wp_old_slug_redirect' );
	}, -1000 );
	return;
}


/**
 * La landing ya utiliza la URL definitiva /black-friday-2026/.
 * La landing mantiene su URL definitiva y su estructura separada.
 * La cortinilla global usa el mismo JS con frecuencia máxima diaria.
 */
function emdo_bf2026_requested_path(): string {
	if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return '';
	}
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	$path = trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
	$base = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( $base && 0 === strpos( $path, $base . '/' ) ) {
		$path = substr( $path, strlen( $base ) + 1 );
	}
	return $path;
}

function emdo_bf2026_production_preview_route(): bool {
	return 'black-friday-2026' === emdo_bf2026_requested_path();
}

// Conservar los enlaces compartidos de la antigua vista previa, sin contenido duplicado.
add_action( 'template_redirect', static function (): void {
	if ( 'vista-previa-black-friday-2026' !== emdo_bf2026_requested_path() ) {
		return;
	}
	wp_safe_redirect( home_url( '/black-friday-2026/' ), 301, 'EMDO Black Friday' );
	exit;
}, -101 );

add_action( 'template_redirect', static function (): void {
	if ( ! emdo_bf2026_production_preview_route() ) {
		return;
	}
	$file = __DIR__ . '/emdo-black-friday-2026-preview/landing.php';
	if ( ! is_readable( $file ) ) {
		status_header( 503 );
		wp_die( esc_html__( 'Vista previa temporalmente no disponible.', 'elmercadodeorigen' ), '', array( 'response' => 503 ) );
	}
	global $wp_query;
	if ( $wp_query instanceof WP_Query ) {
		$wp_query->is_404 = false;
	}
	status_header( 200 );
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
	require $file;
	exit;
}, -100 );

/**
 * Mostrar en el escaparate una sola vez al día por navegador.
 * Disponible desde cualquier página pública, sin excepciones en checkout
 * ni carrito: el visitante solo la ve la primera vez del día.
 */
function emdo_bf2026_global_curtain_eligible(): bool {
	if ( emdo_bf2026_production_preview_route()
		|| is_admin()
		|| wp_doing_ajax()
		|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| ( defined( 'DOING_CRON' ) && DOING_CRON )
		|| is_feed()
		|| 'yes' !== get_option( 'emdo_bf2026_global_curtain_enabled', 'yes' ) ) {
		return false;
	}
	return true;
}

add_action( 'wp_enqueue_scripts', static function (): void {
	$is_landing = emdo_bf2026_production_preview_route();
	if ( ! $is_landing && ! emdo_bf2026_global_curtain_eligible() ) {
		return;
	}
	$base_url = content_url( '/mu-plugins/emdo-black-friday-2026-preview/' );
	$base_dir = __DIR__ . '/emdo-black-friday-2026-preview/';
	// La hoja global solo contiene estilos de la cortinilla: no afecta al
	// tema ni al rendimiento de las páginas de producto/tienda.
	$css_file = $is_landing ? 'preview.css' : 'curtain.css';
	wp_dequeue_style( 'emdo-bf2026-preview' );
	wp_deregister_style( 'emdo-bf2026-preview' );
	wp_enqueue_style(
		'emdo-bf2026-preview',
		$base_url . $css_file,
		array(),
		is_readable( $base_dir . $css_file ) ? (string) filemtime( $base_dir . $css_file ) : '1.0'
	);
	wp_dequeue_script( 'emdo-bf2026-preview' );
	wp_deregister_script( 'emdo-bf2026-preview' );
	wp_enqueue_script(
		'emdo-bf2026-preview',
		$base_url . 'preview.js',
		array(),
		is_readable( $base_dir . 'preview.js' ) ? (string) filemtime( $base_dir . 'preview.js' ) : '1.0',
		true
	);
}, 999 );

add_filter( 'body_class', static function ( array $classes ): array {
	if ( emdo_bf2026_production_preview_route() ) {
		$classes[] = 'emdo-bf2026-page';
	}
	return array_unique( $classes );
}, 999 );

add_filter( 'pre_get_document_title', static function ( $title ) {
	return emdo_bf2026_production_preview_route()
		? 'Black Friday 2026 | El Mercado de Origen'
		: $title;
}, 999 );

add_filter( 'wp_robots', static function ( array $robots ): array {
	if ( emdo_bf2026_production_preview_route() ) {
		unset( $robots['index'], $robots['follow'] );
		$robots['noindex']   = true;
		$robots['nofollow']  = true;
		$robots['noarchive'] = true;
	}
	return $robots;
}, 999 );

// A published but unlinked page provides the native WordPress page context,
// so Woostify renders its regular desktop/mobile header, menus and cart.
add_filter( 'wp_sitemaps_posts_query_args', static function ( array $args, string $post_type ): array {
	if ( 'page' !== $post_type ) {
		return $args;
	}
	$excluded = isset( $args['post__not_in'] ) && is_array( $args['post__not_in'] ) ? $args['post__not_in'] : array();
	foreach ( array( 'black-friday-2026', 'vista-previa-black-friday-2026' ) as $slug ) {
		$page = get_page_by_path( $slug, OBJECT, 'page' );
		if ( $page instanceof WP_Post ) {
			$excluded[] = (int) $page->ID;
		}
	}
	$args['post__not_in'] = array_unique( $excluded );
	return $args;
}, 10, 2 );


/**
 * Inserta la cortinilla al final de las páginas públicas (una sola instancia).
 * Se mantiene separada de los contenidos SEO y no duplica la landing.
 */
add_action( 'wp_footer', static function (): void {
	if ( ! emdo_bf2026_global_curtain_eligible() ) {
		return;
	}
	// Es la misma paleta que aparece en la landing, pero el resto de la web
	// nunca depende de la plantilla de Black Friday para renderizarse.
	$paleta = get_page_by_path( 'paleta-de-bellota-100-iberico', OBJECT, 'product' );
	$photo = '';
	if ( $paleta instanceof WP_Post && has_post_thumbnail( $paleta->ID ) ) {
		$photo = get_the_post_thumbnail(
			$paleta->ID,
			'large',
			array(
				'class'    => 'bf26-photo',
				'alt'      => 'Paleta ibérica de Hidalgo de la Jara',
				'loading'  => 'lazy',
				'decoding' => 'async',
			)
		);
	}
	?>
	<div class="bf26-overlay" id="bf26-overlay" role="dialog" aria-modal="true" aria-labelledby="bf26-overlay-title" aria-describedby="bf26-overlay-desc" hidden>
		<div class="bf26-overlay__backdrop" aria-hidden="true"></div>
		<div class="bf26-overlay__panel" tabindex="-1">
			<button class="bf26-overlay__close" type="button" data-bf26-close aria-label="Cerrar promoción de Black Friday">✕ <span>CERRAR</span></button>
			<div class="bf26-overlay__layout">
				<div class="bf26-overlay__copy">
					<h2 id="bf26-overlay-title">BLACK<br><em>FRIDAY</em></h2>
					<p id="bf26-overlay-desc">Ya está aquí nuestro Black Friday con <strong>descuentos, regalos y ventajas especiales</strong>. Además, estrenamos el <strong>Club EMDO con un 2 % de cashback</strong> al comprar con tu cuenta registrada. <strong>Las ofertas finalizan el domingo 29 de noviembre.</strong></p>
					<div class="bf26-overlay__buttons">
						<a class="bf26-overlay__cta" href="<?php echo esc_url( home_url( '/black-friday-2026/' ) ); ?>">Descubrir las ofertas <span aria-hidden="true">↗</span></a>
						<button type="button" class="bf26-overlay__skip" data-bf26-close>Ahora no, seguir comprando</button>
					</div>
				</div>
				<div class="bf26-overlay__art" aria-hidden="true">
					<div class="bf26-overlay__circle"></div>
					<div class="bf26-overlay__photo">
						<?php
						if ( $photo ) {
							echo wp_kses_post( $photo );
						} else {
							echo '<div class="bf26-image-fallback">BLACK<br><strong>FRIDAY</strong></div>';
						}
						?>
					</div>
					<div class="bf26-overlay__discount bf26-campaign-stamp"><small>EDICIÓN 2026</small><strong>BLACK<em>FRIDAY</em></strong><span>OFERTAS <b aria-hidden="true">✳</b> REGALOS</span></div>
					<div class="bf26-overlay__asterisk">✳</div>
				</div>
			</div>
		</div>
	</div>
	<?php
}, 99 );


/**
 * Distintivo únicamente para piezas enteras publicadas por Hidalgo de la Jara.
 * Excluye sobres, packs, surtidos, loncheados y todos los demás productores.
 */
function emdo_bf2026_is_hidalgo_piece( int $product_id ): bool {
	$post = get_post( $product_id );
	if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || 'publish' !== $post->post_status ) {
		return false;
	}
	$vendor = get_userdata( (int) $post->post_author );
	if ( ! $vendor || false === stripos( (string) $vendor->display_name, 'Hidalgo de la Jara' ) ) {
		return false;
	}
	return ! preg_match( '/(?:en-sobres|sobres|lonchead|pack|surtido|cata)/i', (string) $post->post_name );
}

function emdo_bf2026_piece_badge(): void {
	global $product;
	if ( ! $product instanceof WC_Product || ! emdo_bf2026_is_hidalgo_piece( (int) $product->get_id() ) ) {
		return;
	}
	$english = ( function_exists( 'mdo_sst_is_english' ) && mdo_sst_is_english() )
		|| ( function_exists( 'mdo_en_is_request' ) && mdo_en_is_request() );
	$label = $english ? 'BLACK FRIDAY OFFER' : 'PROMOCIÓN BLACK FRIDAY';
	printf( '<span class="emdo-bf26-piece-badge" aria-label="%1$s">%1$s</span>', esc_html( $label ) );
}
add_action( 'woocommerce_before_shop_loop_item_title', 'emdo_bf2026_piece_badge', 7 );
add_action( 'woocommerce_product_thumbnails', 'emdo_bf2026_piece_badge', 7 );

add_action( 'wp_head', static function (): void {
	if ( is_admin() ) { return; }
	?>
	<style id="emdo-bf26-hidalgo-piece-badge-css">
	.woocommerce ul.products li.product,
	.woocommerce-page ul.products li.product,
	.woocommerce div.product div.images .woocommerce-product-gallery{position:relative}
	.woocommerce .emdo-bf26-piece-badge{
		position:absolute;top:12px;right:12px;z-index:9;display:inline-flex;
		max-width:calc(100% - 24px);box-sizing:border-box;padding:7px 10px;
		border:1px solid #eed39d;border-radius:5px;background:#173f2f;color:#fff;
		box-shadow:0 4px 14px rgba(10,35,25,.22);font-size:10px;font-weight:850;
		line-height:1.3;letter-spacing:.075em;text-align:center;pointer-events:none;
	}
	/* El acceso rápido al carrito ocupa la esquina superior derecha (58 x 53px).
	   Colocar la promoción por debajo evita taparlo tanto en móvil como en escritorio.
	   :has reacciona también cuando el botón se añade con JavaScript al catálogo. */
	.woocommerce ul.products li.product:has(> a.emo-card-quick-add) .emdo-bf26-piece-badge{
		top:64px;right:12px;
	}
	@media(max-width:600px){
		.woocommerce .emdo-bf26-piece-badge{top:8px;right:8px;padding:6px 7px;font-size:9px;letter-spacing:.03em}
		.woocommerce ul.products li.product:has(> a.emo-card-quick-add) .emdo-bf26-piece-badge{
			top:63px;right:8px;
		}
	}
	</style>
	<?php
}, 92 );
