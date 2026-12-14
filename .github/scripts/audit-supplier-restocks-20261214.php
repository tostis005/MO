<?php
/** Read-only production stock audit; never calls upsert, importer or product save. */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) exit(2);
if (!in_array(strtolower((string)wp_parse_url(home_url(), PHP_URL_HOST)), ['elmercadodeorigen.com','www.elmercadodeorigen.com'],true)) exit(3);
global $wpdb;
$t=MDO_Database::table('source_products');
$s=MDO_Database::table('suppliers');
$runs=MDO_Database::table('sync_runs');
$emit=static function($type,$data){echo $type.' '.wp_json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";};
$vendors=$wpdb->get_results("SELECT id,code,connector,last_sync_at,sync_frequency,source_url FROM {$s}",ARRAY_A);
$map=['tolecarnes'=>'MDO_Connector_Tolecarnes','latitudes'=>'MDO_Connector_Latitudes','chocolates-artesanos-isabel'=>'MDO_Connector_Chocolates_Isabel','entresetas'=>'MDO_Connector_EntreSetas','quesos-pajarete'=>'MDO_Connector_Quesos_Pajarete','tropitop'=>'MDO_Connector_Tropitop','la-huerta-ana-mary'=>'MDO_Connector_Huerta_Ana_Mary','el-catedratico'=>'MDO_Connector_Iberico_Family','puente-robles'=>'MDO_Connector_Iberico_Family','selectos-de-castilla'=>'MDO_Connector_Iberico_Family'];
$checks=0;$mismatches=0;$errors=0;$candidates=0;$deferred=0;
foreach($vendors as $v){
 $connector=$map[$v['connector']]??null;
 if(!$connector||!class_exists($connector))continue;
 $rows=$wpdb->get_results($wpdb->prepare("SELECT id,title,source_url,source_stock_status,source_hash,status,wc_product_id,last_seen_at FROM {$t} WHERE supplier_id=%d AND wc_product_id>0 AND status IN ('active','pending','unavailable') ORDER BY id",(int)$v['id']),ARRAY_A);
 $last=$wpdb->get_row($wpdb->prepare("SELECT id,status,started_at,finished_at,errors_count,products_found,products_updated FROM {$runs} WHERE supplier_id=%d ORDER BY id DESC LIMIT 1",(int)$v['id']),ARRAY_A);
 $emit('SUPPLIER',['code'=>$v['code'],'last_sync'=>$v['last_sync_at'],'frequency'=>$v['sync_frequency'],'last_run'=>$last,'linked'=>count($rows)]);
 $supplier=MDO_Supplier_Repository::find((int)$v['id']);
 $urls=MDO_Supplier_Repository::source_urls((string)$supplier['source_url']);
 if($urls)$supplier['source_url']=$urls[0];
 foreach($rows as $row){
  $p=wc_get_product((int)$row['wc_product_id']);
  if(!$p||$p->get_status('edit')!=='publish')continue;
  $local=$p->get_stock_status('edit');$effective=$p->get_stock_status();
  $children=[];$outChildren=0;
  if($p->is_type('variable'))foreach($p->get_children() as $id){$child=wc_get_product($id);if(!$child||$child->get_status('edit')!=='publish')continue;$key=(string)get_post_meta($id,'_emdo_source_variation_id',true);if($key==='')continue;$children[$key]=['id'=>$id,'stock'=>$child->get_stock_status('edit'),'effective'=>$child->get_stock_status(),'attributes'=>$child->get_attributes()];if(!$child->is_in_stock())$outChildren++;}
  if($local!=='outofstock'&&$effective!=='outofstock'&&$outChildren===0)continue;
  $candidates++;
  $item=['supplier'=>$v['code'],'id'=>$p->get_id(),'title'=>$p->get_name(),'url'=>get_permalink($p->get_id()),'origin'=>$row['source_url'],'saved_source'=>$row['source_stock_status'],'woo'=>$local,'effective'=>$effective,'last_seen'=>$row['last_seen_at']];
  if($local==='outofstock'&&$row['source_stock_status']==='instock')$emit('STORED_MISMATCH',$item);
  if($checks>=100){$deferred++;continue;}
  $checks++;
  try{
   $actual=$connector==='MDO_Connector_Iberico_Family'?$connector::scrape_product($row['source_url'],$supplier):$connector::scrape_product($row['source_url']);
   $item['live_source']=$actual['stock_status']??'unknown';$item['hash_changed']=($actual['source_hash']??null)!==$row['source_hash'];
   $recovered=[];
   foreach((array)($actual['variations']??[]) as $sv){$key=!empty($sv['variation_id'])?(string)$sv['variation_id']:hash('sha256',(string)wp_json_encode($sv['attributes']??[]));if(!empty($sv['is_in_stock'])&&isset($children[$key])&&($children[$key]['stock']==='outofstock'||$children[$key]['effective']==='outofstock'))$recovered[]=$children[$key];}
   $item['restocked_variations']=$recovered;
   if(($item['live_source']==='instock'&&($effective==='outofstock'||$local==='outofstock'))||$recovered){$mismatches++;$emit('LIVE_MISMATCH',$item);}
   else $emit('CHECKED',$item);
  }catch(Throwable $e){$errors++;$item['error']=get_class($e);$emit('CHECK_ERROR',$item);}
  usleep(300000);
 }
}
$emit('AUDIT_TOTAL',['candidates'=>$candidates,'checked'=>$checks,'live_mismatches'=>$mismatches,'errors'=>$errors,'deferred'=>$deferred]);
