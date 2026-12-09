<?php
// Disable only sliced preparation choices on Montjam products; preserve separate sachet SKUs.
if (!defined('WP_CLI') || !WP_CLI || !function_exists('wc_get_product')) throw new RuntimeException('WP CLI and WooCommerce required');
if (!in_array(strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST)),['elmercadodeorigen.com','www.elmercadodeorigen.com'],true)) throw new RuntimeException('Wrong site');
global $wpdb;
function mj9_slice($s){return preg_match('/lonche|(?:^|[^a-z])sliced(?:[^a-z]|$)/i',remove_accents(rawurldecode((string)$s)));}
function mj9_read($sql){global $wpdb;$r=$wpdb->get_results($sql,ARRAY_A);if($wpdb->last_error)throw new RuntimeException('Read failed: '.$wpdb->last_error);return $r;}
$vendor=get_user_by('login','montjam');$term=get_term_by('slug','montjam','pa_productor');
if(!$vendor||!$term||is_wp_error($term))throw new RuntimeException('Missing Montjam identity');
$ids=get_posts(['post_type'=>'product','post_status'=>['publish','private','draft','pending'],'numberposts'=>-1,'author'=>$vendor->ID,'fields'=>'ids','suppress_filters'=>true]);
$products=[];$owner=[];$native=[];$nativeParents=[];$sachets=[];
foreach($ids as $id){
 $id=(int)$id;$p=wc_get_product($id);if(!$p||!has_term((int)$term->term_id,'pa_productor',$id)){echo 'MONTJAM_UNVERIFIED_PRODUCT_SKIPPED '.wp_json_encode(['id'=>$id,'title'=>get_the_title($id),'status'=>get_post_status($id)])."\n";continue;}
 $products[$id]=$p;$owner[$id]=$id;
 if(mj9_slice($p->get_name())&&$p->is_type('simple'))$sachets[]=$id;
 foreach($p->get_children() as $vid){
  $vid=(int)$vid;$v=wc_get_product($vid);if(!$v||!$v->is_type('variation'))continue;
  $owner[$vid]=$id;
  foreach($v->get_variation_attributes() as $key=>$value){
   if(mj9_slice($value)){
    $nativeParents[$id]=true;
    if($v->get_status()==='publish')$native[$vid]=['parent'=>$id,'attributes'=>$v->get_variation_attributes(),'price'=>$v->get_price('edit')];
    break;
   }
  }
 }
}
if(!isset($products[14275],$products[14264]))throw new RuntimeException('Known Montjam products missing');
$bt=$wpdb->prefix.'yith_wapo_blocks';$at=$wpdb->prefix.'yith_wapo_addons';$rt=$wpdb->prefix.'yith_wapo_blocks_assoc';
$blocks=mj9_read("SELECT * FROM $bt WHERE visibility=1");
$addons=mj9_read("SELECT * FROM $at WHERE visibility=1");
$associations=mj9_read("SELECT rule_id,object,type FROM $rt");
$byblock=[];foreach($associations as $r)$byblock[(int)$r['rule_id']][]=$r;
$blockmap=[];foreach($blocks as $b)$blockmap[(int)$b['id']]=$b;
$plans=[];$covered=$nativeParents;
foreach($addons as $a){
 $bid=(int)$a['block_id'];if(!isset($blockmap[$bid]))continue;$b=$blockmap[$bid];
 $s=maybe_unserialize($a['settings']);$o=maybe_unserialize($a['options']);
 if(!is_array($o)||empty($o['label'])||!is_array($s))continue;
 $slice=[];$keep=[];foreach($o['label'] as $i=>$label){if(mj9_slice($label))$slice[]=$i;else $keep[]=$i;}
 if(!$slice)continue;
 $bs=maybe_unserialize($b['settings']);$rules=$bs['rules']??[];
 $refs=array_map('intval',(array)($rules['show_in_products']??[]));$nonproduct=false;
 foreach($byblock[$bid]??[] as $r){if($r['type']==='product')$refs[]=(int)$r['object'];else $nonproduct=true;}
 $refs=array_values(array_unique(array_filter($refs)));
 $ours=array_values(array_intersect($refs,array_keys($owner)));
 $named=preg_match('/mont\s*(jam|ham)/i',$b['name']??'');
 if(!$ours&&!$named)continue;
 if(!$ours||array_diff($refs,array_keys($owner))||$nonproduct||($b['product_association']??'')!=='products'||!empty($rules['show_in_categories'])||!empty($b['exclude_products']))throw new RuntimeException('Unsafe shared or ambiguous block #'.$bid);
 if(!in_array($s['type']??'',['select','radio','checkbox'],true)||!$keep||!isset($o['addon_enabled'])||!is_array($o['addon_enabled']))throw new RuntimeException('Unexpected sliced options in block #'.$bid);
 $new=$o;$activeKeep=false;
 foreach($keep as $i)if(($o['addon_enabled'][$i]??'yes')==='yes')$activeKeep=true;
 if(!$activeKeep)throw new RuntimeException('No enabled non-sliced choice in block #'.$bid);
 foreach($slice as $i){
  if(!array_key_exists($i,$o['addon_enabled']))throw new RuntimeException('Missing option enabled flag');
  if(($o['default'][$i]??'no')==='yes')throw new RuntimeException('Sliced option is default, review required');
  $new['addon_enabled'][$i]='no';
 }
 foreach($ours as $oid)$covered[$owner[$oid]]=true;
 $plans[(int)$a['id']]=['block'=>$bid,'before'=>$a['options'],'after'=>maybe_serialize($new),'labels'=>$o['label'],'disabled'=>array_map(fn($i)=>$o['label'][$i],$slice),'prices'=>$o['price']??[],'products'=>array_values(array_unique(array_map(fn($i)=>$owner[$i],$ours)))];
}
foreach([14264,14271,14275,14287,14294,14301,14305] as $id){
 if(isset($products[$id])&&$products[$id]->get_status()==='publish'&&!isset($covered[$id]))throw new RuntimeException('No verified slicing format for known product #'.$id);
}
if(!$plans&&!$native&&!$nativeParents)throw new RuntimeException('No verified formats');
$summary=[];foreach($plans as $aid=>$p)$summary[$aid]=array_diff_key($p,['before'=>1,'after'=>1]);
echo 'MONTJAM_SCOPE '.wp_json_encode(['products'=>array_map(fn($p)=>$p->get_name(),$products),'addons'=>$summary,'native_variations'=>$native,'standalone_sachets_unchanged'=>$sachets],JSON_UNESCAPED_UNICODE)."\n";
$dir=getenv('HOME').'/.elmercado-rollbacks/montjam-slicing-20261209';
if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('Backup directory failed');
$file=$dir.'/'.gmdate('Ymd-His').'-'.getmypid().'.json';
if(file_put_contents($file,wp_json_encode(['addons'=>$plans,'native'=>$native]),LOCK_EX)===false)throw new RuntimeException('Backup failed');
chmod($file,0600);
$changed=[];$changedNative=[];
if($wpdb->query('START TRANSACTION')===false)throw new RuntimeException('Transaction failed');
try{
 foreach($plans as $aid=>$p){
  $raw=$wpdb->get_var($wpdb->prepare("SELECT options FROM $at WHERE id=%d FOR UPDATE",$aid));
  if($raw!==$p['before'])throw new RuntimeException('Concurrent edit #'.$aid);
  if($p['before']!==$p['after']){
   if($wpdb->update($at,['options'=>$p['after']],['id'=>$aid])!==1)throw new RuntimeException('Update failed #'.$aid);
   $changed[]=$aid;
  }
  if($wpdb->get_var($wpdb->prepare("SELECT options FROM $at WHERE id=%d",$aid))!==$p['after'])throw new RuntimeException('Verify failed #'.$aid);
 }
 foreach($native as $vid=>$p){
  if($wpdb->update($wpdb->posts,['post_status'=>'private'],['ID'=>$vid,'post_status'=>'publish','post_parent'=>$p['parent'],'post_type'=>'product_variation'])!==1)throw new RuntimeException('Variation update failed #'.$vid);
  $changedNative[]=$vid;
 }
 if($wpdb->query('COMMIT')===false)throw new RuntimeException('Commit failed');
}catch(Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
foreach($changedNative as $vid)clean_post_cache($vid);
foreach(array_keys($covered) as $id){
 clean_post_cache($id);wc_delete_product_transients($id);
 if(function_exists('rocket_clean_post'))rocket_clean_post($id);
}
if(class_exists('WC_Cache_Helper'))WC_Cache_Helper::get_transient_version('product',true);
wp_cache_flush();
if(function_exists('rocket_clean_domain'))rocket_clean_domain();
foreach($plans as $aid=>$p){
 $after=$wpdb->get_var($wpdb->prepare("SELECT options FROM $at WHERE id=%d",$aid));
 if($after!==$p['after'])throw new RuntimeException('Post-commit addon verification failed #'.$aid);
}
foreach($native as $vid=>$p){$v=wc_get_product($vid);if(!$v||$v->get_status()!=='private'||$v->get_price('edit')!==$p['price'])throw new RuntimeException('Post-commit variation verification failed #'.$vid);}
echo 'MONTJAM_SLICING_VERIFIED '.wp_json_encode(['changed_addons'=>$changed,'changed_variations'=>$changedNative,'covered_products'=>array_keys($covered),'standalone_sachets_unchanged'=>$sachets],JSON_UNESCAPED_UNICODE)."\n";
