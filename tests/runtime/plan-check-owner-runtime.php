<?php
/** Explicit owner plan verification on a disposable installed WordPress site only. */
if ( ! defined( 'ABSPATH' ) || 'true' !== getenv( 'TZSEM_PLAN_CHECK_DISPOSABLE' ) ) { exit( 1 ); }
require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-services-page.php';
$P='TZSEM_AI_Services_Page'; $pass=0; $fail=0;
$ok=static function($label,$yes)use(&$pass,&$fail){echo ($yes?'PASS ':'FAIL ').$label."\n"; $yes?++$pass:++$fail;};
$site=TZSEM_AI_Pairing::site_id();$secret=bin2hex(random_bytes(32));$remote='11111111-1111-4111-8111-111111111111';$now=time();$nonce=bin2hex(random_bytes(16));
$body=wp_json_encode(array('contract'=>'central-pairing/1','site'=>$site,'company_uuid'=>$remote,'operations'=>array('hosted.request'),'nonce'=>$nonce,'issued_at'=>$now,'expires_at'=>$now+600,'feature_endpoint'=>'https://titanzero.pro/api/tzfd/ai'));
wp_set_current_user(1);
$ok('actual signed synthetic pairing',!empty(TZSEM_Central_Tenant::connect($body,array('X-TZFD-Timestamp'=>(string)$now,'X-TZFD-Nonce'=>$nonce,'X-TZFD-Signature'=>TZSEM_Central_Tenant::sign($secret,(string)$now,$nonce,$body)),$site,$secret,$now,true,TZSEM_AI_Pairing::endpoint())['ok']));
$requests=array();$plan='free';
add_filter('tzsem_central_entitlements_transport',static function($raw,$request)use(&$requests,&$plan,$site,$secret){
 $requests[]=$request;$n=$request['headers']['X-TZFD-Nonce'];$t=(string)time();$b=wp_json_encode(array('contract'=>'tzfd-entitlements/1','site'=>$site,'plan_level'=>$plan));
 return array('status_code'=>200,'body'=>$b,'headers'=>array('X-TZFD-Contract'=>'tzfd-entitlements/1','X-TZFD-Timestamp'=>$t,'X-TZFD-Nonce'=>$n,'X-TZFD-Signature'=>TZSEM_Central_Tenant::sign($secret,$t,$n,$b)));
},PHP_INT_MAX,2);
add_filter('pre_http_request',static function(){return new WP_Error('fixture_denied','External traffic blocked');},PHP_INT_MAX);
add_filter('wp_die_handler',static function(){return static function($m,$title,$args){throw new RuntimeException('die:'.($args['response']??0));};});
add_filter('wp_redirect',static function($url){throw new RuntimeException('redirect:'.$url);},PHP_INT_MIN);
$render=static function()use($P){ob_start();$P::render();return ob_get_clean();};
$call=static function($method,$post,$get=array())use($P){$_SERVER['REQUEST_METHOD']=$method;$_POST=$post;$_GET=$get;$_REQUEST=array_merge($get,$post);try{$P::handle_check_plan();}catch(RuntimeException $e){return $e->getMessage();}return 'unexpected';};
$owner_nonce=wp_create_nonce($P::CONNECTOR_NONCE);
$html=$render();
$ok('owner exact single local POST check and connection anchor; passive render zero transport',1===substr_count($html,'value="tzsem_central_check_plan"')&&false!==strpos($html,'Review connection settings')&&false!==strpos($html,'does not purchase or activate a subscription')&&0===count($requests));
$staff=get_user_by('login','rtsub');$staff->add_cap('tz_sem_access');wp_set_current_user($staff->ID);
$staffnonce=wp_create_nonce($P::CONNECTOR_NONCE);
$ok('staff with plugin access sees no plan control or availability link',current_user_can('tz_sem_access')&&!current_user_can('manage_options')&&false===strpos($render(),'value="tzsem_central_check_plan"')&&false===strpos($render(),'Open Titan Zero to review plans and availability'));
$ok('staff actual valid nonce POST denied before transport','die:403'===$call('POST',array('_wpnonce'=>$staffnonce))&&0===count($requests));
wp_set_current_user(1);
$ok('owner valid nonce GET denied','die:405'===$call('GET',array(),array('_wpnonce'=>$owner_nonce))&&0===count($requests));
$ok('owner query-only nonce denied','die:403'===$call('POST',array(),array('_wpnonce'=>$owner_nonce))&&0===count($requests));
$ok('owner malformed and foreign-user nonce denied','die:403'===$call('POST',array('_wpnonce'=>array($owner_nonce)))&&'die:403'===$call('POST',array('_wpnonce'=>$staffnonce))&&0===count($requests));
$ok('owner signed Free check exactly once and explicit redirect',false!==strpos($call('POST',array('_wpnonce'=>$owner_nonce)),'tzsem_ai=plan_ok')&&1===count($requests)&&'free'===TZSEM_Central_Entitlements::last_check()['plan_level']);
$plan='assistant';
$ok('forged browser site/company/plan/URL cannot change canonical request and signed plan',false!==strpos($call('POST',array('_wpnonce'=>$owner_nonce,'site'=>'foreign','company_uuid'=>'foreign','plan'=>'agent_team','url'=>'https://evil.example.test')),'tzsem_ai=plan_ok')&&2===count($requests)&&$site===$requests[1]['headers']['X-TZFD-Site']&&'https://titanzero.pro/api/tzfd/entitlements'===$requests[1]['url']&&0===$requests[1]['redirection']&&'assistant'===TZSEM_Central_Entitlements::last_check()['plan_level']);
$record=get_option(TZSEM_Central_Tenant::OPTION);$expired=$record;$expired['expires_at']=time()-1;update_option(TZSEM_Central_Tenant::OPTION,$expired,false);
$ok('expired stored pairing hides check and stale form refuses before network',false===strpos($render(),'value="tzsem_central_check_plan"')&&false!==strpos($call('POST',array('_wpnonce'=>$owner_nonce)),'tzsem_ai=plan_not_paired')&&2===count($requests));
update_option(TZSEM_Central_Tenant::OPTION,$record,false);TZSEM_Central_Tenant::revoke();
$ok('revoked pairing stale form refuses and no automatic checks',false===strpos($render(),'value="tzsem_central_check_plan"')&&false!==strpos($call('POST',array('_wpnonce'=>$owner_nonce)),'tzsem_ai=plan_not_paired')&&2===count($requests));
echo "Summary: $pass passed, $fail failed\n";exit($fail?1:0);
