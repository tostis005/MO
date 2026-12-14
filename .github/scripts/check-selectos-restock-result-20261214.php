<?php
/** Read-only result of Selectos manual rescan and the 25 previously flagged items. */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) exit(2);
if (!in_array(strtolower((string)wp_parse_url(home_url(), PHP_URL_HOST)), ['elmercadodeorigen.com','www.elmercadodeorigen.com'],true)) exit(3);
global $wpdb;
$t=MDO_Database::table('source_products');$s=MDO_Database::table('suppliers');$r=MDO_Database::table('sync_runs');$e=MDO_Database::table('sync_events');
$emit=static function($type,$data){echo $type.' '.wp_json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";};
$v=$wpdb->get_row($wpdb->prepare("SELECT id,code,last_sync_at FROM {$s} WHERE code=%s",'selectos-de-castilla'),ARRAY_A);
if(!$v)throw new RuntimeException('supplier missing');
$runs=$wpdb->get_results($wpdb->prepare("SELECT id,trigger_type,status,started_at,finished_at,products_found,products_new,products_updated,products_excluded,errors_count,message FROM {$r} WHERE supplier_id=%d ORDER BY id DESC LIMIT 3",(int)$v['id']),ARRAY_A);
$emit('RUNS',$runs);
$run=$runs[0];
$events=$wpdb->get_results($wpdb->prepare("SELECT event_type,message,payload,created_at FROM {$e} WHERE run_id=%d ORDER BY id",(int)$run['id']),ARRAY_A);
$counts=[];$changed=[];
foreach($events as $ev){$type=$ev['event_type'];$counts[$type]=($counts[$type]??0)+1;
if(!in_array($type,['product_updated','product_new','product_unavailable','product_error','woocommerce_sync_error'],true))continue;
$p=json_decode($ev['payload']??'',true);$changed[]=['type'=>$type,'message'=>$ev['message'],'stock'=>$p['stock_status']??null,'url'=>$p['url']??null];}
$emit('EVENT_COUNTS',$counts);
foreach($changed as $c)$emit('CHANGE',$c);
$ids=[16188,16197,16253,16211,16311,16333,16360,16372,16384,16370,16367,16459,16419,16463,16415,16491,16527,16519,16581,16678,16734,16771,16739,16833,16782];
$stats=['restored'=>0,'still_out'=>0,'other'=>0]; 
foreach($ids as $id){$p=wc_get_product($id);$row=$wpdb->get_row($wpdb->prepare("SELECT source_stock_status,status,last_seen_at FROM {$t} WHERE supplier_id=%d AND wc_product_id=%d ORDER BY id DESC LIMIT 1",(int)$v['id'],$id),ARRAY_A);
$raw=$p?$p->get_stock_status('edit'):null;$view=$p?$p->get_stock_status():null;$pub=$p?$p->get_status('edit'):null;$visible=$p?$p->get_catalog_visibility('edit'):null;
$ok=$raw==='instock'&&$view==='instock'&&$pub==='publish'&&$visible!=='hidden'&&($row['source_stock_status']??null)==='instock';
$stats[$ok?'restored':($raw==='outofstock'?'still_out':'other')]++;
$emit('PREVIOUS_MISMATCH',['id'=>$id,'title'=>$p?$p->get_name():null,'source'=>$row['source_stock_status']??null,'woo'=>$raw,'effective'=>$view,'published'=>$pub,'visibility'=>$visible,'purchasable'=>$p?$p->is_purchasable():false,'last_seen'=>$row['last_seen_at']??null,'restored'=>$ok]);}
$emit('RESTOCK_SUMMARY',$stats);
