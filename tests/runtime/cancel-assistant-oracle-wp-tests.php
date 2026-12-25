<?php
/** Disposable installed WordPress REST privacy regression. Never run on a live site. */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'TZSEM_DISPOSABLE_WP_FIXTURE' ) ) { echo "FAIL isolated WordPress fixture required\n"; exit(1); }
global $wpdb;
$pass=$fail=0; $forms=array(); $bookings=array(); $before=array();
$prior_user=get_current_user_id();
$company=(int)TZSEM_Scoped_Store::company_id();
$forms_table=$wpdb->prefix.TZSEM_Tables::FORMS;
$bookings_table=$wpdb->prefix.TZSEM_Tables::BOOKINGS;
$route='/titan-zero-scheduling-enquiries-manager/v1/cancel-assistant';
$tag='Synthetic cancel privacy '.wp_generate_uuid4();
$emails=array('own'=>wp_generate_uuid4().'@example.test','foreign'=>wp_generate_uuid4().'@example.test','unowned'=>wp_generate_uuid4().'@example.test');
$http_attempts=$mail_attempts=$owner_reads=0;
$check=static function($yes,$label) use (&$pass,&$fail){if($yes){++$pass;echo "PASS cancel oracle WP: $label\n";}else{++$fail;echo "FAIL cancel oracle WP: $label\n";}};
$owner_observer=static function($sql) use (&$owner_reads,$forms_table){
    if(preg_match('~^SELECT company_id FROM `?'.preg_quote($forms_table,'~').'`? WHERE id = [1-9][0-9]*$~D',$sql))++$owner_reads;
    return $sql;
};
$http_guard=static function($pre) use (&$http_attempts){++$http_attempts;return new WP_Error('tzsem_fixture_network_denied','Unexpected HTTP attempt in disposable cancel-assistant test');};
$mail_guard=static function($pre) use (&$mail_attempts){++$mail_attempts;return false;};
$read_row=static function($id,$owner) use ($wpdb,$bookings_table){return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d AND company_id = %d',$bookings_table,$id,$owner),ARRAY_A);};
$token_for=static function($row,$email,$expires,$version=null){return TZSEM_Customer_Cancellation::create_token((int)$row->id,$email,wp_salt('auth'),$version??TZSEM_Customer_Cancellation::row_version($row),$expires);};
try {
    if($company<1 || !class_exists('TZSEM_Cancel_Assistant_API'))throw new RuntimeException('fixture unavailable');
    wp_set_current_user(0);
    // Count before suppressing any unexpected transport. The full-clone observer sees HTTP args earlier.
    add_filter('pre_http_request',$http_guard,PHP_INT_MIN);
    add_filter('pre_wp_mail',$mail_guard,PHP_INT_MIN);
    $check(get_current_user_id()===0 && isset(rest_get_server()->get_routes()[$route]),'actual public REST route registered');
    foreach(array('own'=>$company,'foreign'=>$company+1000000,'unowned'=>0) as $kind=>$owner){
        if(1!==$wpdb->insert($forms_table,array('company_id'=>$owner,'form_name'=>$tag.' '.$kind)))throw new RuntimeException('form fixture failed');
        $form=(int)$wpdb->insert_id;$forms[$kind]=array('id'=>$form,'company_id'=>$owner);
        if(1!==$wpdb->insert($bookings_table,array('formid'=>$form,'company_id'=>$owner,'time'=>current_time('mysql',true),'notifyto'=>$emails[$kind],'posted_data'=>$tag.' '.$kind,'data'=>'synthetic booking state')))throw new RuntimeException('booking fixture failed');
        $id=(int)$wpdb->insert_id;$bookings[$kind]=array('id'=>$id,'company_id'=>$owner,'formid'=>$form);
        $before[$kind]=$read_row($id,$owner);
        if(!is_array($before[$kind]))throw new RuntimeException('fixture read failed');
    }
    $missing_id=max(array_column($bookings,'id'))+1;
    if('missing'!==TZSEM_Customer_Cancellation::public_booking_lookup($wpdb,$missing_id)['status'])throw new RuntimeException('missing fixture id unavailable');
    $rows=array();
    foreach($bookings as $kind=>$fixture){
        $result=TZSEM_Customer_Cancellation::public_booking_lookup($wpdb,$fixture['id']);
        if('found'!==$result['status']||!is_object($result['row']))throw new RuntimeException('booking lookup failed');
        $rows[$kind]=$result['row'];
    }
    $future=time()+3600;$past=time()-60;
    $own_token=$token_for($rows['own'],$emails['own'],$future);
    $foreign_token=$token_for($rows['foreign'],$emails['foreign'],$future);
    $unowned_token=$token_for($rows['unowned'],$emails['unowned'],$future);
    if(!preg_match('/^[a-f0-9]{64}$/D',$own_token)||!preg_match('/^[a-f0-9]{64}$/D',$foreign_token)||!preg_match('/^[a-f0-9]{64}$/D',$unowned_token))throw new RuntimeException('fixture signing failed');
    $base=array('message'=>'Please cancel my appointment','booking_id'=>$missing_id,'email'=>'guess@example.test','expires'=>(string)$future,'token'=>str_repeat('a',64));
    $respond=static function($overrides=array(),$message=null,$method='POST',$diagnostic=false) use ($base,$route,$wpdb){
        $params=array_merge($base,$overrides);if(null!==$message)$params['message']=$message;
        $request=new WP_REST_Request($method,$route);
        $request->set_header('content-type','application/x-www-form-urlencoded');
        $body=http_build_query($params,'','&',PHP_QUERY_RFC3986);
        $request->set_body($body);
        // Real HTTP POST supplies PHP's parsed form data separately from the raw request body.
        // Synthetic WP_REST_Request must populate both; WordPress only parses non-POST bodies lazily.
        if('POST'===$method){
            parse_str($body,$parsed);
            $request->set_body_params($parsed);
            $actual=$request->get_params();
            if($actual!==$parsed){
                echo "INFO cancel oracle WP request flags: parsed_exact=0\n";
                throw new RuntimeException('synthetic POST parameter mismatch');
            }
            if($diagnostic){
                $lookup=TZSEM_Customer_Cancellation::public_booking_lookup($wpdb,TZSEM_Customer_Cancellation::normalize_booking_id($actual['booking_id']??0));
                $found='found'===$lookup['status']&&is_object($lookup['row']);
                $row=$found?$lookup['row']:null;
                $signature=$found&&TZSEM_Cancel_Reschedule_Assistant::ownership_verified(array(
                    'booking_id'=>TZSEM_Customer_Cancellation::normalize_booking_id($actual['booking_id']??0),
                    'email'=>$actual['email']??'',
                    'token'=>$actual['token']??'',
                    'secret'=>wp_salt('auth'),
                    'version'=>TZSEM_Customer_Cancellation::row_version($row),
                    'expires'=>TZSEM_Customer_Cancellation::normalize_expiry($actual['expires']??0),
                ));
                $recipient=$found&&TZSEM_Customer_Cancellation::normalize_email($actual['email']??'')===TZSEM_Customer_Cancellation::normalize_email($row->notifyto??'');
                $owner=$signature&&$recipient?TZSEM_Customer_Cancellation::public_form_ownership($row):array();
                $matched=isset($owner['status'],$owner['company'])&&'matched'===$owner['status']&&is_int($owner['company'])&&$owner['company']>0;
                printf("INFO cancel oracle WP request flags: parsed_exact=1 lookup=%d signature=%d recipient=%d owner=%d\n",(int)$found,(int)$signature,(int)$recipient,(int)$matched);
            }
        }
        $reply=rest_do_request($request);
        if(!is_object($reply)||!method_exists($reply,'get_status')||!method_exists($reply,'get_data'))throw new RuntimeException('REST response unavailable');
        return array('status'=>$reply->get_status(),'data'=>$reply->get_data());
    };
    add_filter('query',$owner_observer,PHP_INT_MAX);
    $missing=$respond();
    $check(200===$missing['status']&&is_array($missing['data'])&&'refuse'===($missing['data']['action']??null)&&false!==strpos($missing['data']['message']??'','could not find'),'missing booking generic refusal');
    $own_id=$bookings['own']['id'];$foreign_id=$bookings['foreign']['id'];$unowned_id=$bookings['unowned']['id'];
    $valid=array('booking_id'=>$own_id,'email'=>$emails['own'],'token'=>$own_token);
    $invalid=array(
        'own wrong token'=>array('booking_id'=>$own_id,'email'=>$emails['own']),
        'malformed token'=>array_merge($valid,array('token'=>'malformed')),
        'no token'=>array_merge($valid,array('token'=>'')),
        'valid token wrong email'=>array_merge($valid,array('email'=>'wrong@example.test')),
        'signed wrong recipient'=>array_merge($valid,array('email'=>'wrong@example.test','token'=>$token_for($rows['own'],'wrong@example.test',$future))),
        'expired signed token'=>array_merge($valid,array('expires'=>(string)$past,'token'=>$token_for($rows['own'],$emails['own'],$past))),
        'stale version token'=>array_merge($valid,array('token'=>$token_for($rows['own'],$emails['own'],$future,str_repeat('b',64)))),
        'token from foreign booking'=>array_merge($valid,array('token'=>$foreign_token)),
        'foreign invalid token'=>array('booking_id'=>$foreign_id,'email'=>$emails['foreign']),
        'unowned invalid token'=>array('booking_id'=>$unowned_id,'email'=>$emails['unowned']),
        'missing id own signed token'=>array_merge($valid,array('booking_id'=>$missing_id)),
        'zero booking id'=>array_merge($valid,array('booking_id'=>0)),
    );
    $before_owners=$owner_reads;
    foreach($invalid as $label=>$params)$check($respond($params)===$missing,$label.' identical status and full response');
    foreach(array('Please reschedule my booking','What are your hours?','Cancel and rebook') as $message)$check($respond(array('booking_id'=>$own_id,'email'=>$emails['own']),$message)===$respond(array(),$message),'unverified existence hidden for intent '.TZSEM_Cancel_Reschedule_Assistant::classify($message));
    $check($owner_reads===$before_owners,'no form owner lookup for missing or invalid capability');
    $before_owners=$owner_reads;
    $cancel=$respond($valid);$reschedule=$respond($valid,'Please reschedule my booking');$handoff=$respond($valid,'What are your hours?');
    $cancel_ok=200===$cancel['status']&&'send_cancel_link'===($cancel['data']['action']??null);
    $reschedule_ok=200===$reschedule['status']&&'send_reschedule_link'===($reschedule['data']['action']??null);
    $handoff_ok=200===$handoff['status']&&'handoff_to_staff'===($handoff['data']['action']??null);
    $owner_ok=$owner_reads===$before_owners+3;
    $check($cancel_ok,'valid signed own cancel guidance retained');
    $check($reschedule_ok,'valid signed own reschedule guidance retained');
    $check($handoff_ok,'valid signed unrelated intent retains staff handoff');
    $check($owner_ok,'owner resolved exactly once per verified own link');
    if(!$cancel_ok||!$reschedule_ok||!$handoff_ok||!$owner_ok){
        // Capture fixed flags only; the diagnostic is outside the measured owner lookup count.
        printf("INFO cancel oracle WP response flags: cancel_status=%d cancel_action=%d reschedule_status=%d reschedule_action=%d handoff_status=%d handoff_action=%d owner_count=%d\n",
            (int)(200===$cancel['status']),(int)('send_cancel_link'===($cancel['data']['action']??null)),
            (int)(200===$reschedule['status']),(int)('send_reschedule_link'===($reschedule['data']['action']??null)),
            (int)(200===$handoff['status']),(int)('handoff_to_staff'===($handoff['data']['action']??null)),(int)$owner_ok);
        $respond($valid,null,'POST',true);
    }
    $check($respond(array('booking_id'=>$foreign_id,'email'=>$emails['foreign'],'token'=>$foreign_token))===$missing,'valid foreign link refused in standalone context');
    $check($respond(array('booking_id'=>$unowned_id,'email'=>$emails['unowned'],'token'=>$unowned_token))===$missing,'valid link without owner refused');
    // Only this disposable row changes, then restore it before preservation comparison.
    if(1!==$wpdb->update($bookings_table,array('data'=>'synthetic changed version'),array('id'=>$own_id,'company_id'=>$company)))throw new RuntimeException('version fixture update failed');
    try{$check($respond($valid)===$missing,'old signed link after real row version change refused');}
    finally{if(1!==$wpdb->update($bookings_table,array('data'=>$before['own']['data']),array('id'=>$own_id,'company_id'=>$company)))throw new RuntimeException('version fixture restore failed');}
    $encoded=wp_json_encode($cancel['data']);
    $check(is_string($encoded)&&false===strpos($encoded,$emails['own'])&&false===strpos($encoded,$own_token)&&false===strpos($encoded,$before['own']['posted_data'])&&!isset($cancel['data']['booking_id'])&&!isset($cancel['data']['email'])&&!isset($cancel['data']['token']),'valid response reveals no private booking fields');
    $check(200!==$respond(array(),'Please cancel my appointment','GET')['status'],'GET mutation path not accepted');
    $check(200!==$respond(array('message'=>str_repeat('a',3000)))['status'],'oversized POST denied');
    $unchanged=true;foreach($bookings as $kind=>$fixture){if($read_row($fixture['id'],$fixture['company_id'])!==$before[$kind])$unchanged=false;}
    $check($unchanged,'all scoped synthetic booking rows unchanged');
    $check(0===$http_attempts&&0===$mail_attempts,'no HTTP or mail attempts');
} catch(Throwable $e){$check(false,'fixture exception '.get_class($e));}
finally {
    remove_filter('query',$owner_observer,PHP_INT_MAX);
    remove_filter('pre_http_request',$http_guard,PHP_INT_MIN);
    remove_filter('pre_wp_mail',$mail_guard,PHP_INT_MIN);
    foreach($bookings as $fixture)$wpdb->delete($bookings_table,$fixture);
    foreach($forms as $fixture)$wpdb->delete($forms_table,$fixture);
    wp_set_current_user($prior_user);
}
echo "Summary (cancel-assistant-oracle-wp): $pass passed, $fail failed\n";exit($fail?1:0);
