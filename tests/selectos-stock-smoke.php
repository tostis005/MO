<?php
/** Regression tests for the Selectos product-specific stock detector. */
define('ABSPATH', __DIR__);
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function esc_url_raw($url) { return $url; }
require __DIR__ . '/../mdo-supplier-sync/connectors/class-mdo-connector-iberico-family.php';
$method = new ReflectionMethod(MDO_Connector_Iberico_Family::class, 'selectos_stock_status');
$method->setAccessible(true);
$url = 'https://tienda.selectosdecastilla.com/confit/grasa-refinada-de-pato-al-vacio-98.html';
$form = static function($badge, $button = '', $id = '98') {
 return '<form id="add-to-cart-or-refresh"><input name="id_product" value="'.$id.'">'.$badge.'<button data-button-action="add-to-cart" '.$button.'>Añadir al carrito</button></form>';
};
$positive='<span id="product-availability"><i class="product-available">check</i> En stock</span>';
$negative='<span id="product-availability"><i class="product-unavailable">block</i> No disponible</span>';
$related='<article class="product-miniature">Producto agotado <button data-button-action="add-to-cart">Comprar</button></article>';
$cases=[
 ['related sold-out must not override main stock', $form($positive).$related, ['offers'=>['availability'=>'https://schema.org/OutOfStock']], 'instock'],
 ['main sold out, related in stock', $form($negative,'disabled').'<article>En stock</article>', [], 'outofstock'],
 ['disabled and in-stock conflict', $form($positive,'disabled'), [], 'unknown'],
 ['enabled and sold-out conflict', $form($negative), [], 'unknown'],
 ['wrong product ID', $form($positive,'','99'), [], 'unknown'],
 ['no badge, price is not availability', $form(''), [], 'unknown'],
 ['unbound structured offer', $form(''), ['offers'=>['availability'=>'https://schema.org/InStock']], 'unknown'],
 ['matching offer and enabled button', $form(''), ['offers'=>['url'=>$url,'availability'=>'https://schema.org/InStock']], 'instock'],
 ['matching offer and disabled button', $form('','disabled'), ['offers'=>['url'=>$url,'availability'=>'https://schema.org/OutOfStock']], 'outofstock'],
 ['related stock cannot unblock main form', $form('','disabled').$related, [], 'unknown'],
 ['outside main badge', $form('').$positive, [], 'instock'],
 ['missing main form', $positive.$related, [], 'unknown'],
];
foreach($cases as [$name,$html,$json,$expected]) {
 $dom=new DOMDocument(); $dom->loadHTML('<?xml encoding="UTF-8" ?>'.$html, LIBXML_NOERROR|LIBXML_NOWARNING|LIBXML_NONET);
 $actual=$method->invoke(null,new DOMXPath($dom),$json,$url);
 if($actual!==$expected) {fwrite(STDERR,"FAIL $name: $actual != $expected\n"); exit(1);}
 echo "PASS $name\n";
}
echo "SELECTOS_STOCK_TESTS_OK ".count($cases)."\n";

require __DIR__ . '/../mdo-supplier-sync/includes/class-mdo-scheduler.php';
$partition = new ReflectionMethod(MDO_Scheduler::class, 'partition_selectos_exclusions');
$partition->setAccessible(true);
$garbanzo='https://tienda.selectosdecastilla.com/productos/garbanzo-fuentesauco-igp-399.html';
$queso='https://tienda.selectosdecastilla.com/productos/cuna-de-queso-curado-campos-goticos-250gr-400.html';
$products=[$url=>$url,$garbanzo=>$garbanzo,$queso=>$queso];
$excluded=[$queso=>$queso];
$stored=[$garbanzo,$queso,$garbanzo,'https://tienda.selectosdecastilla.com/absent-1.html'];
$moved=$partition->invokeArgs(null,[&$products,&$excluded,$stored]);
if($products!==[$url=>$url]||count($excluded)!==2||count($moved)!==2||!isset($excluded[$garbanzo],$excluded[$queso])){
 fwrite(STDERR,"FAIL Selectos stored exclusions partition\n");exit(1);
}
echo "PASS Selectos stored exclusions skipped without duplicate catalog counts\n";
