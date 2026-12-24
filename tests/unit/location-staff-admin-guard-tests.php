<?php
/** Synthetic boundary checks for the actual administrator handlers; no network or WordPress installation. */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['opts'] = array();
$GLOBALS['admin'] = true;
function get_option($k,$d=false){return $GLOBALS['opts'][$k]??$d;}
function update_option($k,$v,$autoload=null){$GLOBALS['opts'][$k]=$v;return true;}
function current_user_can($cap){return 'manage_options'===$cap && $GLOBALS['admin'];}
function wp_unslash($v){return is_array($v)?array_map('wp_unslash',$v):stripslashes($v);}
function sanitize_text_field($v){return trim(strip_tags($v));}
function sanitize_key($v){return preg_replace('/[^a-z0-9_-]/','',strtolower($v));}
function wp_verify_nonce($nonce,$action){return 'nonce12345'===$nonce && in_array($action,array('tzsem_location_save','tzsem_location_status','tzsem_staff_assign','tzsem_staff_revoke'),true);}
function wp_die($m='',$t='',$args=array()){throw new RuntimeException('die:'.($args['response']??0));}
function esc_html__($s,$d=''){return $s;}
function admin_url($p=''){return 'https://fixture.test/'.$p;}
function add_query_arg($a,$u){return $u.'?'.http_build_query($a);}
function wp_safe_redirect($u){parse_str(parse_url($u,PHP_URL_QUERY),$q);throw new RuntimeException('redirect:'.($q['tzsem_location_notice']??$q['tzsem_staff_notice']??''));}
function get_current_user_id(){return 2;}
final class TZSEM_Scoped_Store { public static function company_id(){return 1;} }
$root=dirname(__DIR__,2).'/titan-zero-scheduling-enquiries-manager/includes/';
require $root.'class-tzsem-location-admin.php';
require $root.'class-tzsem-staff-access-admin.php';
$pass=0;$fail=0;
function check($label,$ok){global $pass,$fail;if($ok){$pass++;}else{$fail++;}echo ($ok?'PASS ':'FAIL ').$label."\n";}
function run($class,$method,$fields,$verb='POST',$bodyNonce=true){
    $_POST=$fields;$_GET=array('_wpnonce'=>'nonce12345');
    if($bodyNonce){$_POST['_wpnonce']='nonce12345';}
    $_REQUEST=array_merge($_GET,$_POST);$_SERVER['REQUEST_METHOD']=$verb;
    try{call_user_func(array($class,$method));}catch(RuntimeException $e){return $e->getMessage();}
    return 'unexpected';
}
$LA='TZSEM_Location_Admin';$SA='TZSEM_Staff_Access_Admin';
$create=array('mode'=>'create','location_id'=>'loc-A','name'=>'A','timezone'=>'UTC','weekly_hours'=>'40');
check('valid location create', 'redirect:created'===run($LA,'handle_save',$create));
$before=$GLOBALS['opts'];
$update=array_merge($create,array('mode'=>'update','name'=>'B'));
foreach(array('GET','post',"POST\n",array('POST')) as $verb){check('location exact POST', 'die:405'===run($LA,'handle_save',$update,$verb)&&$before===$GLOBALS['opts']);}
check('location query nonce denied','die:403'===run($LA,'handle_save',$update,'POST',false)&&$before===$GLOBALS['opts']);
foreach(array(array('location_id'=>'<b>loc-A</b>'),array('mode'=>'UPDATE'),array('weekly_hours'=>array('1')),array('timezone'=>'<b>UTC</b>')) as $bad){check('malformed location update no effect', 'redirect:update'!==run($LA,'handle_save',array_merge($update,$bad))&&$before===$GLOBALS['opts']);}
check('valid location update','redirect:update'===run($LA,'handle_save',$update));
$grant=array('user_id'=>'7','role'=>'staff','staff_id'=>'worker-A','location_ids'=>array('loc-A'));
$before=$GLOBALS['opts'];
foreach(array(array('user_id'=>'-7'),array('user_id'=>array('7')),array('user_id'=>'07'),array('user_id'=>'7e0'),array('user_id'=>str_repeat('9',30)),array('role'=>'STAFF'),array('staff_id'=>'<b>worker-A</b>'),array('location_ids'=>array('loc-A',array('bad'))),array('location_ids'=>array('loc-A','<b>loc-A</b>')),array('location_ids'=>array('loc-A','loc-A')),array('location_ids'=>array('key'=>'loc-A')),array('location_ids'=>'loc-A'),array('role'=>'company_admin','location_ids'=>array('loc-A',array('bad')))) as $bad){check('malformed grant refuses entire request','redirect:assigned'!==run($SA,'handle_assign',array_merge($grant,$bad))&&$before===$GLOBALS['opts']);}
check('staff query nonce denied','die:403'===run($SA,'handle_assign',$grant,'POST',false)&&$before===$GLOBALS['opts']);
$GLOBALS['admin']=false;check('nonadministrator denied','die:403'===run($SA,'handle_assign',$grant)&&$before===$GLOBALS['opts']);$GLOBALS['admin']=true;
check('valid staff grant','redirect:assigned'===run($SA,'handle_assign',$grant)&&TZSEM_Staff_Access::allowed('1',7,'loc-A','view_schedule'));
$before=$GLOBALS['opts'];$revoke=array('user_id'=>'7','location_id'=>'loc-A');
foreach(array(array('user_id'=>'-7'),array('location_id'=>'<b>loc-A</b>'),array('location_id'=>array('loc-A'))) as $bad){check('malformed revoke preserves grant','redirect:revoked'!==run($SA,'handle_revoke',array_merge($revoke,$bad))&&$before===$GLOBALS['opts']);}
check('missing revoke location denied','redirect:invalid_location_id'===run($SA,'handle_revoke',array('user_id'=>'7'))&&$before===$GLOBALS['opts']);
check('valid revoke','redirect:revoked'===run($SA,'handle_revoke',$revoke)&&!TZSEM_Staff_Access::allowed('1',7,'loc-A','view_schedule'));
$company=array('user_id'=>'7','role'=>'company_admin','staff_id'=>'','location_ids'=>array('loc-A'));
check('valid company admin form may ignore valid checkbox','redirect:assigned'===run($SA,'handle_assign',$company)&&TZSEM_Staff_Access::allowed('1',7,'loc-A','view_schedule'));
check('explicit empty location revoke remains valid','redirect:revoked'===run($SA,'handle_revoke',array('user_id'=>'7','location_id'=>''))&&!TZSEM_Staff_Access::allowed('1',7,'loc-A','view_schedule'));
echo "Summary (location-staff-admin-guard): $pass passed, $fail failed\n";exit($fail?1:0);
