<?php
/**
 * Plugin Name: EMDO — December English article refinements
 * Description: Two exact public article routes only; reversible final HTML refinements.
 */
if (!defined('ABSPATH')) exit;
function emdo_dec02_en_refine($html, $path) {
    if (!is_string($html) || stripos($html,'</head>')===false || stripos($html,'</body>')===false) return $html;
    if ($path==='/en/olive-oil-calories-tablespoon-100g/') {
        $old='Olive oil provides about 884 kcal per 100 g and around 120 kcal per tablespoon. We explain why all oils are energy-dense, how to estimate portions and why';
        $new='Olive oil has about 120 calories per tablespoon and 884 per 100 g. Compare serving sizes and learn why all oils are energy-dense.';
        return preg_replace_callback('~<meta\b[^>]*>~i', static function($m) use ($old,$new) {
            if (!preg_match('~\bname\s*=\s*(["\'])description\1~i',$m[0])) return $m[0];
            return preg_replace_callback('~\bcontent\s*=\s*(["\'])(.*?)\1~is',static function($a) use ($old,$new) {
                return html_entity_decode($a[2],ENT_QUOTES|ENT_HTML5,'UTF-8')===$old ? 'content="'.esc_attr($new).'"' : $a[0];
            },$m[0],1);
        },$html);
    }
    if ($path==='/en/how-much-protein-in-beef/' && !str_contains($html,'data-emdo-dec02-ounces')) {
        $added=false;
        return preg_replace_callback('~<p\b[^>]*>(?:(?!</p>).)*</p>~is',static function($m) use (&$added) {
            $plain=html_entity_decode(strip_tags($m[0]),ENT_QUOTES|ENT_HTML5,'UTF-8');
            if ($added || !str_contains($plain,'A 150 g raw serving therefore provides roughly')) return $m[0];
            $added=true;
            return $m[0].'<p data-emdo-dec02-ounces="1"><strong>In ounces:</strong> 3 oz (about 85 g) of raw lean beef provides roughly 17–18 g of protein; 4 oz (about 113 g) provides roughly 23–24 g. These estimates use the raw lean beef values above; actual amounts vary by cut and fat content.</p>';
        },$html);
    }
    return $html;
}
$emdo_dec02_en_path=parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH);
if (!is_admin() && in_array($emdo_dec02_en_path,['/en/olive-oil-calories-tablespoon-100g/','/en/how-much-protein-in-beef/'],true)) {
    ob_start(static function($html) use ($emdo_dec02_en_path) { return emdo_dec02_en_refine($html,$emdo_dec02_en_path); });
}
