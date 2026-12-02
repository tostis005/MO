<?php
/**
 * Plugin Name: EMDO — December 2026 scoped editorial links
 * Description: Three explicitly approved Spanish editorial guides only.
 * Version: 1.0.0
 */
if (!defined('ABSPATH')) { exit; }
function emdo_dec02_links($content) {
    if (is_admin() || !is_singular('post') || !in_the_loop() || !is_main_query() || !is_string($content)) return $content;
    $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $map = [
        '/cuantos-sobres-salen-jamon-iberico-rendimiento-real-pieza/' => [
            'intro'=>'Para comparar el peso de una pieza real y sus formatos disponibles, consulta estas fichas. El número de sobres dependerá del rendimiento y del servicio elegido.',
            'links'=>['jamon-de-bellota-100-iberico'=>'Jamón de bellota 100 % ibérico de Hidalgo de la Jara','jamon-cebo-de-campo-iberico-50-montjam'=>'Jamón de cebo de campo 50 % ibérico de Montjam']
        ],
        '/como-empezar-jamon-pezuna-arriba-o-abajo/' => [
            'intro'=>'Si todavía estás eligiendo una pieza entera para cortar en casa, compara pesos y formatos antes de decidir.',
            'links'=>['jamon-de-bellota-100-iberico'=>'Jamón de bellota 100 % ibérico de Hidalgo de la Jara','jamon-cebo-de-campo-iberico-50-montjam'=>'Jamón de cebo de campo 50 % ibérico de Montjam']
        ],
        '/tipos-lentejas-pardina-castellana-beluga-roja-diferencias/' => [
            'intro'=>'Si buscas una variedad pequeña que mantenga bien la forma en guisos y ensaladas, puedes consultar esta referencia.',
            'links'=>['lenteja-pardina'=>'Lenteja pardina de La Huerta de Ana Mary']
        ]
    ];
    if (!isset($map[$path]) || str_contains($content, 'data-emdo-dec02-links') || !function_exists('wc_get_product')) return $content;
    $id = (int)get_queried_object_id();
    if (!$id || get_post_type($id)!=='post' || get_post_field('post_name',$id)!==trim($path,'/')) return $content;
    $cfg=$map[$path]; $links=[];
    foreach ($cfg['links'] as $slug=>$label) {
        $p=get_page_by_path($slug,OBJECT,'product');
        if (!$p instanceof WP_Post || $p->post_status!=='publish') continue;
        $product=wc_get_product($p->ID);
        if (!$product || !$product->is_visible() || !$product->is_in_stock()) continue;
        $url=(string)get_permalink($p->ID);
        if (!str_starts_with($url,'https://www.elmercadodeorigen.com/') || str_contains($content,'/'.$slug.'/')) continue;
        $links[]='<a href="'.esc_url($url).'">'.esc_html($label).'</a>';
    }
    if (!$links) return $content;
    return rtrim($content)."\n\n".'<p data-emdo-dec02-links="1">'.esc_html($cfg['intro']).' '.implode(' · ',$links).'</p>';
}
add_filter('the_content','emdo_dec02_links',8);
