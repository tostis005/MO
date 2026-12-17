<?php
/** Retry only errors from the completed Selectos run, using the normal importer. */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) exit(2);
if (!in_array(strtolower((string)wp_parse_url(home_url(),PHP_URL_HOST)),['elmercadodeorigen.com','www.elmercadodeorigen.com'],true)) exit(3);
global $wpdb;
$s=MDO_Database::table('suppliers'); $t=MDO_Database::table('source_products'); $r=MDO_Database::table('sync_runs'); $e=MDO_Database::table('sync_events');
$emit=static function($tag,$data){echo $tag.' '.wp_json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";};
$id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$s} WHERE code=%s",'selectos-de-castilla'));
if(!$id)throw new RuntimeException('Missing supplier');
$run=$wpdb->get_row($wpdb->prepare("SELECT id,status,products_found,products_updated,errors_count,finished_at FROM {$r} WHERE id=913 AND supplier_id=%d",$id),ARRAY_A);
if(!$run||$run['status']==='running')throw new RuntimeException('Expected completed scan 913 missing');
$emit('ORIGINAL_SCAN',$run);
$events=$wpdb->get_results($wpdb->prepare("SELECT event_type,message,payload FROM {$e} WHERE run_id=913 AND supplier_id=%d AND event_type IN ('product_error','woocommerce_sync_error','catalog_error') ORDER BY id",$id),ARRAY_A);
$retry=[]; $unresolved=0;
foreach($events as $event){
 $payload=json_decode((string)$event['payload'],true); $url=(string)($payload['url']??'');
 $emit('ORIGINAL_ERROR',['type'=>$event['event_type'],'message'=>$event['message'],'url'=>$url]);
 if(strtolower((string)wp_parse_url($url,PHP_URL_HOST))!=='tienda.selectosdecastilla.com'||wp_parse_url($url,PHP_URL_SCHEME)!=='https'||!preg_match('~-\d+\.html$~i',(string)wp_parse_url($url,PHP_URL_PATH))){$unresolved++;continue;}
 $retry[$url]=true;
}
if(!$events && (int)$run['errors_count']>0)throw new RuntimeException('Missing error event details');
if($wpdb->get_var($wpdb->prepare("SELECT id FROM {$r} WHERE supplier_id=%d AND status='running' LIMIT 1",$id)))throw new RuntimeException('Another supplier scan is running; no overlapping writes');
$supplier=MDO_Supplier_Repository::find($id); $urls=MDO_Supplier_Repository::source_urls((string)$supplier['source_url']); if($urls)$supplier['source_url']=$urls[0];
$resolved=0;
foreach(array_keys($retry) as $url){
 try{
  $row=$wpdb->get_row($wpdb->prepare("SELECT id,status,wc_product_id FROM {$t} WHERE supplier_id=%d AND source_url=%s ORDER BY id DESC LIMIT 1",$id,$url),ARRAY_A);
  if($row&&$row['status']==='excluded'){$emit('RETRY_EXCLUDED',['url'=>$url]);$resolved++;continue;}
  $live=MDO_Text::normalize_product(MDO_Connector_Iberico_Family::scrape_product($url,$supplier));
  $state=$live['stock_status']??'unknown';
  if(!in_array($state,['instock','outofstock'],true))throw new RuntimeException('Unverified stock');
  MDO_Connector_Iberico_Family::upsert_product($id,$live);
  if(!MDO_Woo_Importer::restore_if_unavailable($id,$url))MDO_Woo_Importer::sync_if_active($id,$url);
  $after=$wpdb->get_row($wpdb->prepare("SELECT status,wc_product_id,source_stock_status FROM {$t} WHERE supplier_id=%d AND source_url=%s ORDER BY id DESC LIMIT 1",$id,$url),ARRAY_A);
  if(!$after||$after['source_stock_status']!==$state)throw new RuntimeException('Source stock not saved');
  $woo=(int)$after['wc_product_id']; $raw=null;
  if($woo&&$after['status']==='active'){
   $p=wc_get_product($woo); $raw=$p?$p->get_stock_status('edit'):null;
   if($raw!==$state)throw new RuntimeException('Woo stock mismatch after retry');
   wc_delete_product_transients($woo); clean_post_cache($woo);
   if(function_exists('rocket_clean_post'))rocket_clean_post($woo);
  }
  $resolved++; $emit('RETRY_OK',['url'=>$url,'id'=>$woo,'source'=>$state,'woo'=>$raw,'row_status'=>$after['status']]);
 }catch(Throwable $error){$unresolved++;$emit('RETRY_UNRESOLVED',['url'=>$url,'message'=>$error->getMessage()]);}
}
foreach([16415,16419] as $woo){
 $row=$wpdb->get_row($wpdb->prepare("SELECT source_url,source_stock_status FROM {$t} WHERE supplier_id=%d AND wc_product_id=%d ORDER BY id DESC LIMIT 1",$id,$woo),ARRAY_A);
 $p=wc_get_product($woo); $raw=$p?$p->get_stock_status('edit'):null; $effective=$p?$p->get_stock_status():null;
 $live=$row?MDO_Connector_Iberico_Family::scrape_product($row['source_url'],$supplier):[];
 $state=$live['stock_status']??'unknown';
 $ok=$p&&$p->get_status()==='publish'&&$state==='instock'&&$row['source_stock_status']===$state&&$raw===$state&&$effective===$state&&$p->is_purchasable();
 $emit('STOCK_QA',['id'=>$woo,'source'=>$state,'saved'=>$row['source_stock_status']??null,'woo'=>$raw,'effective'=>$effective,'purchasable'=>$p?$p->is_purchasable():false,'ok'=>$ok]);
 if(!$ok)$unresolved++;
}
$emit('RETRY_SUMMARY',['original_errors'=>(int)$run['errors_count'],'retried_urls'=>count($retry),'resolved'=>$resolved,'unresolved'=>$unresolved]);
if($unresolved)exit(1);
