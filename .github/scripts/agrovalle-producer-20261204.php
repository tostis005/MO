<?php
/** Scoped Agrovalle producer identity and directory art update. */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI) throw new RuntimeException('WP CLI required');
foreach (['home','siteurl'] as $key) {
    if (!in_array(strtolower((string)wp_parse_url(get_option($key),PHP_URL_HOST)),['www.elmercadodeorigen.com','elmercadodeorigen.com'],true)) throw new RuntimeException('Not production');
}
global $wpdb;
$rows=$wpdb->get_results("SELECT u.ID, u.user_nicename, u.display_name, m.meta_value FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id=u.ID WHERE m.meta_key='wcfmmp_profile_settings'",ARRAY_A);
$matches=[];
foreach($rows as $row) {
    $p=maybe_unserialize($row['meta_value']);
    if(!is_array($p)) continue;
    $name=sanitize_title((string)($p['store_name']??''));
    if(in_array($name,['el-mercado-de-origen','agrovalle'],true)) $matches[(int)$row['ID']]=[$row,$p];
}
if(count($matches)!==1) throw new RuntimeException('Expected unique producer profile; found '.count($matches));
$id=(int)array_key_first($matches);
[$row,$profile]=$matches[$id];
$user=get_userdata($id);
if(!$user || !in_array('wcfm_vendor',(array)$user->roles,true)) throw new RuntimeException('Target is not a WCFM vendor; refusing unrelated account changes');
$products=$wpdb->get_results($wpdb->prepare("SELECT ID, post_title FROM {$wpdb->posts} WHERE post_author=%d AND post_type='product' AND post_status='publish'",$id),ARRAY_A);
$orange=0;$other=[];
foreach($products as $p) {
    if(preg_match('/naranj|mandarin|c[ií]tric|pomelo/i',$p['post_title'])) $orange++;
    else $other[]=(int)$p['ID'];
}
echo 'AGROVALLE_TARGET='.wp_json_encode(['id'=>$id,'slug'=>$row['user_nicename'],'store_name'=>$profile['store_name'],'citrus_products'=>$orange,'other_product_ids'=>$other],JSON_UNESCAPED_UNICODE).PHP_EOL;
if($other || (!$orange && !($id===93 && $row['user_nicename']==='agrovalle' && sanitize_title((string)$profile['store_name'])==='agrovalle'))) throw new RuntimeException('Unexpected vendor identity or non-citrus published products; no changes');
$description=<<<'HTML'
<p>Agrovalle es un proyecto agrícola familiar que nace en el Valle del Guadalquivir, en la provincia de Córdoba. Detrás de él se encuentran Pepe Lillo y su familia, vinculados desde hace más de quince años al cultivo de naranjas y otros productos de la huerta. Su explotación, la finca Las Escalonias, está situada entre Palma del Río y Hornachuelos, en una comarca de gran tradición citrícola.</p>
<p>En la finca combinan el conocimiento de la agricultura tradicional con la formación técnica de dos ingenieros agrónomos de la familia. Esta forma de trabajar les permite prestar especial atención al cuidado de los árboles, al desarrollo de la fruta y a la elección del momento adecuado de recolección.</p>
<p>Entre las variedades que cultivan se encuentran la Navelina, la Lane Late y la Barfield, que permiten disfrutar de diferentes momentos de la campaña. Buscan naranjas con buen equilibrio entre dulzor, sabor y contenido de zumo, seleccionadas en la propia explotación.</p>
<p>El proyecto, conocido también como La Huerta del Tío Pepe, apuesta por una agricultura respetuosa con el entorno y por acercar la fruta al consumidor sin tratamientos conservantes después de la cosecha. La recolección en su punto de maduración es una parte esencial de su manera de entender la calidad.</p>
<p>En El Mercado de Origen, Agrovalle nos acerca las naranjas cordobesas y el trabajo de una familia que ha hecho del cultivo de cítricos su especialidad. Una propuesta en la que la procedencia de la fruta y el cuidado a lo largo de la campaña forman parte de lo que llega a nuestra mesa.</p>
HTML;
$file=(string)getenv('AGROVALLE_DIRECTORY_FILE');
$img=is_readable($file)?getimagesize($file):false;
if(!$img || $img[0]!==480 || $img[1]!==185 || ($img['mime']??'')!=='image/webp') throw new RuntimeException('Invalid directory image');
$sha=hash_file('sha256',$file);
$backup='_emdo_agrovalle_backup_20261204';
if(!metadata_exists('user',$id,$backup) && !add_user_meta($id,$backup,['profile'=>$profile,'description'=>get_user_meta($id,'_store_description',true),'store_name'=>get_user_meta($id,'store_name',true),'_store_name'=>get_user_meta($id,'_store_name',true)],true)) throw new RuntimeException('Backup failed');
require_once ABSPATH.'wp-admin/includes/file.php';
require_once ABSPATH.'wp-admin/includes/image.php';
require_once ABSPATH.'wp-admin/includes/media.php';
$attachments=get_posts(['post_type'=>'attachment','post_status'=>'inherit','fields'=>'ids','posts_per_page'=>5,'meta_key'=>'_emdo_agrovalle_directory_sha','meta_value'=>$sha]);
$attachment=0;
foreach($attachments as $candidate) { $existing=get_attached_file($candidate); if($existing && is_readable($existing) && hash_file('sha256',$existing)===$sha){$attachment=(int)$candidate;break;} }
if(!$attachment){
    $data=wp_upload_bits('agrovalle-naranjos-directorio-20261204.webp',null,file_get_contents($file));
    if(!empty($data['error']) || !is_file($data['file'])) throw new RuntimeException('Upload failed');
    $attachment=wp_insert_attachment(['post_title'=>'Agrovalle — naranjos del Guadalquivir','post_content'=>'Ilustración editorial generada de un naranjal; no es una fotografía documental de la finca.','post_mime_type'=>'image/webp','post_status'=>'inherit'],$data['file'],0,true);
    if(is_wp_error($attachment) || !$attachment) throw new RuntimeException('Media registration failed');
    wp_update_attachment_metadata($attachment,wp_generate_attachment_metadata($attachment,$data['file']));
    update_post_meta($attachment,'_emdo_agrovalle_directory_sha',$sha);
    update_post_meta($attachment,'_wp_attachment_image_alt','Naranjas maduras en los árboles de un naranjal');
}
$old_slug=$profile['store_slug']??null;
$profile['store_name']='Agrovalle';
$profile['list_banner_type']='single_img';
$profile['list_banner']=(string)$attachment;
$profile['shop_description']=$description;
update_user_meta($id,'_store_description',$description);
update_user_meta($id,'wcfmmp_profile_settings',$profile);
foreach(['store_name','_store_name'] as $key){
    if(metadata_exists('user',$id,$key) && sanitize_title((string)get_user_meta($id,$key,true))==='el-mercado-de-origen') update_user_meta($id,$key,'Agrovalle');
}
clean_user_cache($id);
wp_cache_delete($id,'user_meta');
$check=get_user_meta($id,'wcfmmp_profile_settings',true);
if(($check['store_name']??'')!=='Agrovalle' || (int)($check['list_banner']??0)!==(int)$attachment || ($check['store_slug']??null)!==$old_slug || ($check['shop_description']??'')!==$description || get_user_meta($id,'_store_description',true)!==$description) throw new RuntimeException('Verification failed');
echo 'AGROVALLE_UPDATED='.wp_json_encode(['id'=>$id,'slug'=>$row['user_nicename'],'name'=>'Agrovalle','directory_image'=>wp_get_attachment_url($attachment),'products_unchanged'=>count($products),'description_chars'=>mb_strlen(wp_strip_all_tags($description))],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
