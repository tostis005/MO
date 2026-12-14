<?php
/** One-off full rescan after stock reconciliation deployment. */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) exit(2);
if (!in_array(strtolower((string)wp_parse_url(home_url(), PHP_URL_HOST)), ['elmercadodeorigen.com','www.elmercadodeorigen.com'],true)) exit(3);
if (!class_exists('MDO_Scheduler') || !method_exists('MDO_Scheduler','needs_stock_reconciliation')) throw new RuntimeException('Stock correction not deployed');
global $wpdb;
MDO_Nightly_Scheduler::recover_stale_runs();
$runs=MDO_Database::table('sync_runs');
$vendors=MDO_Supplier_Repository::active();
$priority=['selectos-de-castilla'=>0,'latitudes'=>1,'el-catedratico'=>2,'quesos-pajarete'=>3,'tropitop'=>4];
usort($vendors,static fn($a,$b)=>($priority[$a['code']]??10)<=>($priority[$b['code']]??10) ?: ((int)$a['id']<=>(int)$b['id']));
$slot=0;$queued=[];$skipped=[];
foreach($vendors as $v){
 $id=(int)$v['id'];
 if(empty($v['connector']) || $v['connector']==='none'){ $skipped[]=['code'=>$v['code'],'reason'=>'no_connector']; continue; }
 if($wpdb->get_var($wpdb->prepare("SELECT id FROM {$runs} WHERE supplier_id=%d AND status='running' LIMIT 1",$id))){$skipped[]=['code'=>$v['code'],'reason'=>'already_running'];continue;}
 $args=[$id,'manual'];
 $when=time()+10+$slot*30*MINUTE_IN_SECONDS;
 if(function_exists('as_has_scheduled_action') && (as_has_scheduled_action('mdo_supplier_sync_run_supplier',$args,'mdo-supplier-sync')||as_has_scheduled_action('mdo_supplier_sync_run_supplier',[$id,'scheduled'],'mdo-supplier-sync'))){$skipped[]=['code'=>$v['code'],'reason'=>'already_queued'];continue;}
 if(function_exists('as_schedule_single_action')){
  $action=as_schedule_single_action($when,'mdo_supplier_sync_run_supplier',$args,'mdo-supplier-sync',true);
  if(!$action)throw new RuntimeException('Unable to queue supplier '.$v['code']);
 }else{
  $action=wp_schedule_single_event($when,'mdo_supplier_sync_run_supplier',$args,true);
  if(is_wp_error($action)||!$action)throw new RuntimeException('Unable to queue supplier '.$v['code']);
 }
 $queued[]=['code'=>$v['code'],'supplier_id'=>$id,'action'=>$action,'scheduled_at'=>wp_date('c',$when)];
 $slot++;
}
echo 'FULL_STOCK_RESCAN '.wp_json_encode(['queued'=>$queued,'skipped'=>$skipped,'active_suppliers'=>count($vendors)],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
