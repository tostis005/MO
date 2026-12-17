<?php
/** Production-only: check the two reported SKUs, reconcile using standard importer, then launch the full supplier scan. */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) exit(2);
if (!in_array(strtolower((string)wp_parse_url(home_url(),PHP_URL_HOST)),['elmercadodeorigen.com','www.elmercadodeorigen.com'],true)) exit(3);
global $wpdb;
$s=MDO_Database::table('suppliers'); $t=MDO_Database::table('source_products'); $r=MDO_Database::table('sync_runs');
$vendor=$wpdb->get_row($wpdb->prepare("SELECT id FROM {$s} WHERE code=%s",'selectos-de-castilla'),ARRAY_A);
if(!$vendor)throw new RuntimeException('Selectos supplier missing');
$id=(int)$vendor['id']; $supplier=MDO_Supplier_Repository::find($id);
$urls=MDO_Supplier_Repository::source_urls((string)$supplier['source_url']); if($urls)$supplier['source_url']=$urls[0];
$expected=[16415=>'https://tienda.selectosdecastilla.com/confit/grasa-refinada-de-pato-al-vacio-98.html',16419=>'https://tienda.selectosdecastilla.com/confit/grasa-refinada-de-pato-99.html'];
$mode=$args[0]??'start'; $emit=static function($tag,$data){echo $tag.' '.wp_json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";};
if($mode==='start'){
 MDO_Nightly_Scheduler::recover_stale_runs();
 if($wpdb->get_var($wpdb->prepare("SELECT id FROM {$r} WHERE supplier_id=%d AND status='running' LIMIT 1",$id)))throw new RuntimeException('Selectos scan already running; avoid overlapping writes');
}
if($mode==='status'){
 $runid=(int)($args[1]??0);
 $run=$wpdb->get_row($wpdb->prepare("SELECT id,status,products_found,products_updated,errors_count,finished_at FROM {$r} WHERE id=%d AND supplier_id=%d",$runid,$id),ARRAY_A);
 if(!$run)throw new RuntimeException('Run missing');
 $emit('FULL_SCAN',$run);
 if($run['status']==='running')exit(75);
 if(!in_array($run['status'],['success','warning'],true))exit(1);
 exit(0);
}
$readings=[];
foreach($expected as $woo=>$url){
 $row=$wpdb->get_row($wpdb->prepare("SELECT id,status,source_url,source_stock_status FROM {$t} WHERE supplier_id=%d AND wc_product_id=%d ORDER BY id DESC LIMIT 1",$id,$woo),ARRAY_A);
 if(!$row||$row['source_url']!==$url||!in_array($row['status'],['active','unavailable'],true))throw new RuntimeException('Unexpected source mapping for '.$woo);
 $live=MDO_Text::normalize_product(MDO_Connector_Iberico_Family::scrape_product($url,$supplier));
 $state=$live['stock_status']??'unknown'; if(!in_array($state,['instock','outofstock'],true))throw new RuntimeException('Unverified source stock for '.$woo);
 $readings[]=[$woo,$row,$live,$state];
 $emit('SOURCE_CHECK',['id'=>$woo,'url'=>$url,'stored'=>$row['source_stock_status'],'live'=>$state]);
}
if($mode==='start'){
 foreach($readings as [$woo,$row,$live,$state]){
  MDO_Connector_Iberico_Family::upsert_product($id,$live);
  if(!MDO_Woo_Importer::restore_if_unavailable($id,$row['source_url']))MDO_Woo_Importer::sync_if_active($id,$row['source_url']);
  wc_delete_product_transients($woo);
  clean_post_cache($woo);
  if(function_exists('rocket_clean_post'))rocket_clean_post($woo);
 }
}
$failed=false;
foreach($readings as [$woo,$row,$live,$state]){
 $p=wc_get_product($woo);
 $saved=$wpdb->get_var($wpdb->prepare("SELECT source_stock_status FROM {$t} WHERE id=%d",(int)$row['id']));
 $raw=$p?$p->get_stock_status('edit'):null; $effective=$p?$p->get_stock_status():null;
 $ok=$p&&$p->get_status()==='publish'&&$raw===$state&&$saved===$state&&($state==='instock'?$p->is_in_stock()&&$p->is_purchasable():!$p->is_in_stock()||!$p->is_purchasable());
 $emit('STOCK_QA',['id'=>$woo,'source'=>$state,'saved'=>$saved,'woo'=>$raw,'effective'=>$effective,'purchasable'=>$p?$p->is_purchasable():false,'ok'=>$ok]);
 if(!$ok)$failed=true;
}
if($mode==='start'){
 $before=(int)$wpdb->get_var($wpdb->prepare("SELECT MAX(id) FROM {$r} WHERE supplier_id=%d",$id));
 MDO_Scheduler::run_supplier($id,'manual');
 $run=$wpdb->get_row($wpdb->prepare("SELECT id,status,products_found,errors_count FROM {$r} WHERE supplier_id=%d ORDER BY id DESC LIMIT 1",$id),ARRAY_A);
 $emit('FULL_SCAN',$run);
 if(!$run||(int)$run['id']<=$before||!in_array($run['status'],['running','success','warning'],true))throw new RuntimeException('Full scan did not start');
} else {
 $run=$wpdb->get_row($wpdb->prepare("SELECT id,status,products_found,products_updated,errors_count,finished_at FROM {$r} WHERE id=%d AND supplier_id=%d",(int)($args[1]??0),$id),ARRAY_A);
 $emit('FULL_SCAN',$run);
 if(!$run||$run['status']!=='success'||(int)$run['errors_count']!==0)$failed=true;
}
if($failed)throw new RuntimeException('Product stock QA failed');
echo "SELECTOS_STOCK_QA_OK\n";
