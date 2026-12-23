<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Local booking facts and writes are live, scoped and prepared.
/** Explicit local waitlist for an existing released, single, zero-price appointment. No holds or automated delivery. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-booking-create-transaction.php';
require_once __DIR__ . '/class-tzsem-final-booking-write.php';
require_once __DIR__ . '/class-tzsem-customer-field-check.php';
require_once __DIR__ . '/class-tzsem-resource-catalog.php';

final class TZSEM_Local_Waitlist {
    const KEY = 'tzsem_local_waitlist_v1';
    const ACTION = 'tzsem_local_waitlist_customer';
    const OWNER_ACTION = 'tzsem_local_waitlist_owner';
    const PAGE = 'tzsem-local-waitlist';
    const TTL = DAY_IN_SECONDS;

    /** Deliberate deployment opt-in only; no add-on switch or default visitor surface. */
    public static function enabled() {
        return defined( 'TZSEM_LOCAL_WAITLIST_ENABLED' ) && true === TZSEM_LOCAL_WAITLIST_ENABLED;
    }

    public static function register() {
        if ( ! self::enabled() ) { return; }
        add_action( 'tzsem_client_portal_sections', array( __CLASS__, 'render_portal' ) );
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 113 );
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'customer_post' ) );
        add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'customer_post' ) );
        add_action( 'admin_post_' . self::OWNER_ACTION, array( __CLASS__, 'owner_post' ) );
    }
    private static function company() { return (int) TZSEM_Scoped_Store::company_id(); }
    private static function owner() { return self::company() > 0 && current_user_can( 'manage_options' ) && current_user_can( 'tz_sem_access' ); }
    private static function email() { return TZSEM_Customer_Cancellation::normalize_email( TZSEM_Client_Portal::session_email() ); }
    private static function fail( $code ) { return array( 'ok'=>false, 'error'=>$code ); }
    private static function ok( $state, $id = 0 ) { return array( 'ok'=>true, 'state'=>$state, 'booking_id'=>$id ); }
    private static function table() { global $wpdb; return $wpdb->prefix . TZSEM_Tables::BOOKINGS; }

    /** No separate personal-data ledger. The signed state belongs to the original released appointment. */
    private static function row( $id, $customer ) {
        global $wpdb;
        $company = self::company();
        if ( ! is_int( $id ) || $id < 1 || $company < 1 || ( $customer && '' === self::email() ) ) { return null; }
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT id,formid,company_id,notifyto,posted_data FROM %i WHERE id=%d AND company_id=%d', self::table(), $id, $company ) );
        if ( ! is_object( $row ) || ! empty( $wpdb->last_error ) || $company !== (int) $row->company_id ||
             $company !== (int) TZSEM_Scoped_Store::company_for_form( (int) $row->formid ) ) { return null; }
        $email = TZSEM_Customer_Cancellation::normalize_email( $row->notifyto );
        if ( '' === $email || ( $customer && ! hash_equals( $email, self::email() ) ) ) { return null; }
        $data = TZSEM_Stored_Data::decode_booking( $row->posted_data );
        if ( ! is_array( $data ) || ! isset( $data['apps'] ) || ! is_array( $data['apps'] ) || array_keys( $data['apps'] ) !== array( 0 ) ||
             ! in_array( $data['apps'][0]['cancelled'] ?? null, array( 'Cancelled','Cancelled by customer','Rejected' ), true ) ||
             array_key_exists( 'lock', $data ) ) { return null; }
        $row->waitlist_data = $data; $row->waitlist_email = $email;
        return $row;
    }
    private static function signature( $row, array $state ) {
        unset( $state['sig'] );
        return hash_hmac( 'sha256', serialize( array( (int) $row->company_id,(int) $row->formid,(int) $row->id,$row->waitlist_email,$row->waitlist_data['apps'][0],$state ) ), wp_salt( 'auth' ) );
    }
    /** null = never joined; false = damaged/forged data (never overwrite). */
    private static function state( $row ) {
        if ( ! array_key_exists( self::KEY, $row->waitlist_data ) ) { return null; }
        $state = $row->waitlist_data[self::KEY];
        if ( ! is_array( $state ) || ! is_string( $state['sig'] ?? null ) || ! hash_equals( self::signature( $row, $state ), $state['sig'] ) ||
             ! is_string( $state['rev'] ?? null ) || ! preg_match( '/^[a-f0-9]{32}$/D', $state['rev'] ) ||
             ! in_array( $state['state'] ?? null, array( 'waiting','offered','withdrawn','accepted' ), true ) ) { return false; }
        return $state;
    }
    private static function save( $row, array $state ) {
        global $wpdb;
        $state['sig'] = self::signature( $row, $state );
        $data = $row->waitlist_data; $data[self::KEY] = $state;
        $encoded = serialize( $data );
        if ( null === TZSEM_Stored_Data::decode_booking( $encoded ) ) { return false; }
        return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET posted_data=%s WHERE id=%d AND company_id=%d AND formid=%d AND BINARY posted_data=BINARY %s AND BINARY notifyto=BINARY %s',
            self::table(), $encoded, (int) $row->id, (int) $row->company_id, (int) $row->formid, $row->posted_data, $row->notifyto ) ) && empty( $wpdb->last_error );
    }
    private static function rev() { return bin2hex( random_bytes( 16 ) ); }

    /** Existing configured service, exact field identity, zero price and no required extra unsupported fields. */
    private static function prepare( $row, $date = null, $start = null ) {
        global $wpdb;
        $form = (int) $row->formid;
        if ( null !== TZSEM_Connected_Booking::fresh_mapping( $wpdb, $form ) || TZSEM_Intake_Mode::MODE_INSTANT !== TZSEM_Intake_Mode::get_for_form( $form ) ) { return false; }
        $form_row = $wpdb->get_row( $wpdb->prepare( 'SELECT form_structure,cu_user_email_field,form_name FROM %i WHERE id=%d AND company_id=%d',
            $wpdb->prefix . TZSEM_Tables::FORMS, $form, (int) $row->company_id ), ARRAY_A );
        if ( ! is_array( $form_row ) || ! empty( $wpdb->last_error ) ) { return false; }
        $decoded = json_decode( $form_row['form_structure'] ?? '' );
        $fields = $decoded[0] ?? null;
        if ( ! is_array( $fields ) ) { return false; }
        $original = $row->waitlist_data['apps'][0];
        // A separate resource/location reservation authority is not mounted here; never discard such requirements.
        foreach ( array('location_id','resource_ids','required_resource_ids','staff_id','staff_ids','equipment_id','equipment_ids','resources','recurrence','series','tzsem_uploads','tzsem_upload_stage') as $key ) {
            if ( ! empty($row->waitlist_data[$key]) || ! empty($original[$key]) ) { return false; }
        }
        $catalog=TZSEM_Scoped_Store::get('tzsem_resource_catalog_v1',TZSEM_Resource_Catalog::empty_catalog(),(int)$row->company_id);
        $catalog=TZSEM_Resource_Catalog::validate($catalog);
        if ( ! empty($catalog['resources']) || ! empty($catalog['locations']) ) { return false; }
        if ( ! is_numeric( $original['price'] ?? null ) || 0.0 !== (float) $original['price'] ||
             ! is_string( $original['field'] ?? null ) || ! isset( $original['sid'] ) ||
             ! is_scalar( $original['sid'] ) || ! is_string( $original['service'] ?? null ) ) { return false; }
        $params = array(); $checks = array(); $field = null; $email_field = false;
        foreach ( $fields as $f ) {
            if ( ! is_object( $f ) || ! is_string( $f->ftype ?? null ) ) { return false; }
            $name = $f->name ?? '';
            if ( 'fapp' === $f->ftype ) {
                if ( null !== $field || $name !== $original['field'] || ! is_string($name) || ! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,79}$/D',$name) ||
                     0===strpos($name,'app_') || 0===strpos($name,'tzsem_') || in_array($name,array('apps','formid','itemnumber','final_price','final_price_short','lock','formname','request_timestamp'),true) ) { return false; }
                $field = $f; continue;
            }
            // Only the current safe text/contact fields are carried over. No payment, uploads, hidden inputs or arbitrary form payload.
            $value = $row->waitlist_data[$name] ?? '';
            if ( ! in_array( $f->ftype, array( 'ftext','femail','fPhone','ftextarea' ), true ) ) {
                if ( TZSEM_Customer_Field_Check::is_required( $f ) || '' !== $value ) { return false; }
                continue;
            }
            if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z][A-Za-z0-9_]{0,79}$/D', $name ) || array_key_exists( $name, $params ) ||
                 0 === strpos( $name, 'app_' ) || 0 === strpos( $name, 'tzsem_' ) ||
                 in_array( $name, array( 'apps','formid','itemnumber','final_price','final_price_short','lock','formname','request_timestamp' ), true ) ||
                 ! is_string( $value ) || strlen( $value ) > 2000 ) { return false; }
            if ( 'femail' === $f->ftype ) {
                if ( TZSEM_Customer_Cancellation::normalize_email( $value ) !== $row->waitlist_email ) { return false; }
                $email_field = true; $value = $row->waitlist_email;
            } else { $value = 'ftextarea' === $f->ftype ? sanitize_textarea_field( $value ) : sanitize_text_field( $value ); }
            $params[$name] = $value;
            $checks[] = array( 'ftype'=>$f->ftype,'name'=>$name,'title'=>(string)($f->title ?? $name),'required'=>TZSEM_Customer_Field_Check::is_required( $f ),'value'=>$value );
        }
        if ( ! $email_field || null === $field || array_key_exists($field->name,$params) || '' !== TZSEM_Customer_Field_Check::first_error( $checks ) ) { return false; }
        $map = TZSEM_Scheduling::configuration( $fields );
        $index = TZSEM_Scheduling::integer( $original['serviceindex'] ?? null, 0 );
        $service = $map[$field->name]['services'][$index] ?? null;
        if ( ! is_array( $service ) || $service['sid'] !== (string) $original['sid'] || $service['name'] !== $original['service'] ||
             ! isset( $field->services[$index]->price ) || ! is_numeric( $field->services[$index]->price ) || 0.0 !== (float)$field->services[$index]->price ||
             TZSEM_Scheduling::integer( $original['duration'] ?? null, 1, 1440 ) !== $service['duration'] ||
             null === ( $quant = TZSEM_Scheduling::integer( $original['quant'] ?? null,1,$service['capacity'] ) ) ) { return false; }
        $hash = hash( 'sha256', serialize( array( $form_row, wp_timezone()->getName() ) ) );
        if ( null === $date ) { return array( 'hash'=>$hash, 'service'=>$service['name'] ); }
        if ( ! is_string( $date ) || ! is_string( $start ) || ! preg_match( '/^[0-9]{2}:[0-9]{2}$/D', $start ) ) { return false; }
        $slot = TZSEM_Scheduling::slot( $start, $service['duration'] );
        $end = substr( $slot, 6 );
        if ( ! preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$end) || strcmp($end,$start)<=0 ) { return false; }
        $start_at = TZSEM_Calendar::instant($date.' '.$start.':00',wp_timezone());
        $end_at = TZSEM_Calendar::instant($date.' '.$end.':00',wp_timezone());
        if ( $start_at <= time() || $end_at-$start_at !== $service['duration']*60 ) { return false; }
        $engine = new TZSEM_Scheduling_Plugin();
        $engine->setId( $form );
        $app = array( 'id'=>1,'cancelled'=>'','serviceindex'=>$index,'service'=>$service['name'],'duration'=>$service['duration'],'price'=>0.0,
            'date'=>$date,'slot'=>$slot,'military'=>! empty( $field->militaryTime ) ? $field->militaryTime : 0,'field'=>$field->name,'quant'=>$quant,'sid'=>$service['sid'] );
        // Exact same live local capacity/calendaring policy as legacy approval. Source is released, excluded by explicit ID.
        if ( ! $engine->assess_status_approval( array($app), array($app), (int) $row->id ) ) { return false; }
        $text = $engine->get_appointments_text( array( $app ) );
        $params[$field->name] = $text;
        $params += array( 'apps'=>array($app),'app_service_1'=>$app['service'],'app_status_1'=>'','app_duration_1'=>$app['duration'],'app_price_1'=>0.0,
            'app_date_1'=>$engine->format_date($date),'app_slot_1'=>$slot,'app_starttime_1'=>$engine->format12hours($start,empty($app['military'])),
            'app_endtime_1'=>$engine->format12hours($end,empty($app['military'])),'app_quantity_1'=>$quant,'formid'=>$form,'formname'=>$form_row['form_name'],
            'final_price'=>'0.00','final_price_short'=>'0','tzsem_intake_mode'=>'instant','tzsem_waitlist_source'=>(int)$row->id );
        $lines = array(); foreach ( $checks as $check ) { $lines[] = $check['title'] . ': ' . $check['value']; } $lines[] = $text;
        return array( 'hash'=>$hash,'service'=>$service['name'],'slot'=>$slot,'start_at'=>$start_at,'params'=>$params,'text'=>implode("\n",$lines) );
    }

    /** Capacity then routing authority; acceptance lets the canonical writer acquire the latter exactly once. */
    private static function locked( $id, $customer, $write, $accept = false ) {
        global $wpdb;
        $row = self::row( $id, $customer );
        if ( ! $row ) { return self::fail('unavailable'); }
        $capacity = TZSEM_Capacity_Lock::acquire( $wpdb, (int)$row->formid );
        if ( false === $capacity ) { return self::fail('busy'); }
        $authority = array();
        $retain_capacity = false;
        try {
            if ( ! $accept ) {
                $authority = TZSEM_Connected_Booking::lock_local_forms( $wpdb, array((int)$row->formid) );
                if ( false === $authority ) { return self::fail('unavailable'); }
            }
            $fresh = self::row( $id, $customer );
            if ( ! $fresh || (int)$fresh->formid !== (int)$row->formid ) { return self::fail('unavailable'); }
            $state = self::state( $fresh );
            if ( false === $state ) { return self::fail('unavailable'); }
            $result = $write( $fresh, $state );
            $retain_capacity = ! empty( $result['_retain_capacity'] );
            unset( $result['_retain_capacity'] );
            return $result;
        } catch ( Throwable $error ) { return self::fail('unavailable'); }
        finally {
            // An uncertain rollback/close may leave both mutexes on the same connection.
            // Never explicitly release capacity until that transaction is known closed.
            if ( ! $retain_capacity ) {
                if ( is_array( $authority ) ) { TZSEM_Connected_Booking::unlock_forms( $wpdb, $authority ); }
                TZSEM_Capacity_Lock::release( $wpdb, $capacity );
            }
        }
    }
    public static function join( $id, $consent, $rev = '' ) {
        if ( ! self::enabled() ) { return self::fail('disabled'); }
        if ( true !== $consent ) { return self::fail('consent'); }
        return self::locked( $id, true, static function( $row, $state ) use($rev) {
            if ( is_array( $state ) && in_array($state['state'],array('waiting','offered'),true) ) { return self::ok($state['state']); }
            if ( is_array( $state ) && 'accepted' === $state['state'] ) { return self::fail('accepted'); }
            if ( ( null === $state && '' !== $rev ) || ( is_array($state) && ( ! is_string($rev) || ! hash_equals($state['rev'],$rev) ) ) ) { return self::fail('stale'); }
            if ( ! self::prepare($row) ) { return self::fail('unsupported'); }
            return self::save($row,array('state'=>'waiting','rev'=>self::rev(),'joined_at'=>time(),'consent_version'=>1)) ? self::ok('waiting') : self::fail('save');
        });
    }
    public static function offer( $id, $date, $start, $rev ) {
        if ( ! self::enabled() ) { return self::fail('disabled'); }
        if ( ! self::owner() ) { return self::fail('forbidden'); }
        return self::locked( $id, false, static function( $row, $state ) use($date,$start,$rev) {
            if ( ! is_array($state) || ! is_string($rev) || ! hash_equals($state['rev'],$rev) || ! in_array($state['state'],array('waiting','offered'),true) || 1 !== ($state['consent_version'] ?? null) ) { return self::fail('consent'); }
            $offer = self::prepare($row,$date,$start);
            if ( ! $offer ) { return self::fail('capacity'); }
            $now = time();
            $next=array('state'=>'offered','rev'=>self::rev(),'joined_at'=>$state['joined_at'],'consent_version'=>1,'offered_at'=>$now,'date'=>$date,'slot'=>$offer['slot'],
                'expires_at'=>min($now+self::TTL,$offer['start_at']),'config'=>$offer['hash']);
            return self::save($row,$next) ? self::ok('offered') : self::fail('save');
        });
    }
    public static function withdraw( $id, $rev ) {
        if ( ! self::enabled() ) { return self::fail('disabled'); }
        return self::locked( $id, true, static function( $row,$state ) use($rev) {
            if ( ! is_array($state) || ! is_string($rev) || ! hash_equals($state['rev'],$rev) || ! in_array($state['state'],array('waiting','offered','withdrawn'),true) ) { return self::fail('stale'); }
            if ( 'withdrawn' === $state['state'] ) { return self::ok('withdrawn'); }
            $state['state']='withdrawn'; $state['rev']=self::rev(); $state['withdrawn_at']=time();
            return self::save($row,$state) ? self::ok('withdrawn') : self::fail('save');
        });
    }
    public static function accept( $id, $rev, $consent ) {
        if ( ! self::enabled() ) { return self::fail('disabled'); }
        if ( true !== $consent ) { return self::fail('consent'); }
        return self::locked( $id, true, static function( $row,$state ) use($rev) {
            global $wpdb;
            if ( ! is_array($state) || ! is_string($rev) || ! hash_equals($state['rev'],$rev) ) { return self::fail('stale'); }
            if ( 'accepted' === $state['state'] ) {
                // Never create again, even if the new booking was subsequently cancelled/deleted.
                return self::ok('accepted',(int)$state['accepted_id']);
            }
            if ( 'offered' !== $state['state'] || time() >= ($state['expires_at'] ?? 0) ) { return self::fail('expired'); }
            $offer=self::prepare($row,$state['date'],substr($state['slot'],0,5));
            if ( ! $offer || ! hash_equals($state['config'],$offer['hash']) || $state['slot'] !== $offer['slot'] ) { return self::fail('capacity'); }
            $initial=array('formid'=>(int)$row->formid,'time'=>current_time('mysql'),'ipaddr'=>'','notifyto'=>$row->waitlist_email,'posted_data'=>'x','data'=>$offer['text'],'whoadded'=>'0');
            $claim=array(
                'check'=>static function() use($row,$state,$offer) {
                    // The canonical writer now holds the routing lock too, after the capacity lock.
                    // Re-read before INSERT: a direct administrator block may have committed in between.
                    $current=self::row((int)$row->id,true);
                    if (!$current || $current->posted_data!==$row->posted_data || $current->notifyto!==$row->notifyto || time()>=$state['expires_at']) { return false; }
                    $fresh=self::prepare($current,$state['date'],substr($state['slot'],0,5));
                    return is_array($fresh) && $fresh===$offer;
                },
                'stage'=>static function($new_id) use($row,$state) {
                    if ( time() >= $state['expires_at'] ) { return false; }
                    $next=$state; $next['state']='accepted'; $next['accepted_id']=$new_id; $next['accepted_at']=time();
                    return self::save($row,$next) && TZSEM_Smart_Task_Outbox::enqueue((int)$row->company_id,'booking.waitlist_filled','booking:waitlist:' . $new_id,0,0,'',false)
                        && time() < $state['expires_at'];
                },
            );
            $result=TZSEM_Booking_Create_Transaction::create($wpdb,(int)$row->company_id,$initial,$offer['params'],TZSEM_Intake_Mode::MODE_INSTANT,$claim);
            if ('success' === $result['status']) { return self::ok('accepted',(int)$result['id']); }
            // Lost acknowledgement: retain original source identity; next POST re-reads signed accepted state before ever creating.
            $failure = self::fail('unknown' === $result['status'] ? 'unknown' : 'save');
            if ( ! empty($result['authority_unresolved']) ) { $failure['_retain_capacity']=true; }
            return $failure;
        }, true);
    }

    /** Signed session proof prevents cross-session guest-nonce reuse. */
    private static function proof( $cmd,$id,$rev ) {
        $cookie=sanitize_text_field(wp_unslash($_COOKIE[TZSEM_Client_Portal::COOKIE] ?? ''));
        if ( ! TZSEM_Client_Portal::is_token($cookie) || ''===self::email() ) { return ''; }
        return hash_hmac('sha256','waitlist|' . $cookie . '|' . $cmd . '|' . $id . '|' . $rev,wp_salt('auth'));
    }
    private static function hidden( $name,$value ) { echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">'; }
    private static function portal_form( $cmd,$id,$rev,$label,$consent = '' ) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        self::hidden('action',self::ACTION); self::hidden('cmd',$cmd); self::hidden('booking_id',$id); self::hidden('rev',$rev); self::hidden('proof',self::proof($cmd,$id,$rev));
        wp_nonce_field(self::ACTION);
        if ( ''!==$consent ) { echo '<label><input type="checkbox" name="consent" value="1" required> '.esc_html($consent).'</label> '; }
        echo '<button type="submit">'.esc_html($label).'</button></form>';
    }
    public static function render_portal( $records ) {
        if ( ! self::enabled() || ''===self::email() || empty($records['booking_available']) ) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only fixed result keyword.
        $notice=tzsem_request_text('get','tzsem_waitlist_result');
        if ( in_array($notice,array('waiting','offered','withdrawn','accepted','refused','unknown'),true) ) {
            $messages=array('waiting'=>__('You joined the waitlist. Check this portal for an offer.','titan-zero-scheduling-enquiries-manager'),'withdrawn'=>__('Your waitlist request was withdrawn.','titan-zero-scheduling-enquiries-manager'),'accepted'=>__('Your offer was accepted. Check your bookings for the current booking status.','titan-zero-scheduling-enquiries-manager'),'unknown'=>__('The outcome is uncertain. Check this portal before retrying the same offer.','titan-zero-scheduling-enquiries-manager'),'refused'=>__('The waitlist request could not be completed. Refresh to check the latest offer.','titan-zero-scheduling-enquiries-manager'));
            if(isset($messages[$notice])) { echo '<p role="status">'.esc_html($messages[$notice]).'</p>'; }
        }
        $seen=array(); $shown=false;
        foreach ((array)($records['bookings']??array()) as $item) {
            $id=(int)($item['booking_id']??0);
            if (!$id || isset($seen[$id])) {continue;} $seen[$id]=true;
            $row=self::row($id,true); if(!$row){continue;}
            $state=self::state($row); if(false===$state){continue;}
            if(null===$state){try{if(!self::prepare($row)){continue;}}catch(Throwable $e){continue;}}
            if(!$shown){echo '<h2>'.esc_html__('Waitlist for released appointments','titan-zero-scheduling-enquiries-manager').'</h2>'; $shown=true;}
            /* translators: %d: booking number */
            echo '<p>'.esc_html(sprintf(__('Booking #%d','titan-zero-scheduling-enquiries-manager'),$id)).' — '.esc_html($row->waitlist_data['apps'][0]['service']).'</p>';
            if(null===$state || 'withdrawn'===$state['state']){
                self::portal_form('join',$id,is_array($state)?$state['rev']:'',__('Join waitlist','titan-zero-scheduling-enquiries-manager'),__('I want the business to offer a new time here for the same zero-price service, using my saved booking details. Joining does not book or reserve a slot.','titan-zero-scheduling-enquiries-manager'));
            } elseif ('accepted'===$state['state']) {
                /* translators: %d: newly accepted booking number */
                echo '<p>'.esc_html(sprintf(__('Accepted new booking #%d.','titan-zero-scheduling-enquiries-manager'),(int)$state['accepted_id'])).'</p>';
            } else {
                if('offered'===$state['state'] && time()<$state['expires_at']){
                    /* translators: %s: offer expiry date and time in the site timezone */
                    echo '<p>'.esc_html($state['date'].' '.$state['slot'].' · '.sprintf(__('Expires %s (site time). Not reserved.','titan-zero-scheduling-enquiries-manager'),wp_date('Y-m-d H:i',$state['expires_at']))).'</p>';
                    self::portal_form('accept',$id,$state['rev'],__('Accept and book','titan-zero-scheduling-enquiries-manager'),__('I agree to book this time for the same zero-price service using my saved details if it is still available.','titan-zero-scheduling-enquiries-manager'));
                } else { echo '<p>'.esc_html__('Waiting for a current offer. No slot is reserved.','titan-zero-scheduling-enquiries-manager').'</p>'; }
                self::portal_form('withdraw',$id,$state['rev'],__('Withdraw','titan-zero-scheduling-enquiries-manager'));
            }
        }
    }
    public static function customer_post() {
        if ( ! self::enabled() || 'POST'!==sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']??'')) || ! wp_verify_nonce(tzsem_request_text('post','_wpnonce'),self::ACTION) || ''===self::email()) {
            wp_die(esc_html__('Invalid waitlist request.','titan-zero-scheduling-enquiries-manager'),'',array('response'=>403));
        }
        $cmd=tzsem_request_text('post','cmd'); $raw=tzsem_request_text('post','booking_id'); $rev=tzsem_request_text('post','rev');
        $id=is_string($raw)&&ctype_digit($raw)?(int)$raw:0; $proof=tzsem_request_text('post','proof'); $expected=self::proof($cmd,$id,$rev);
        if(!$id || ''===$expected || !hash_equals($expected,$proof)) { wp_die(esc_html__('Invalid waitlist request.','titan-zero-scheduling-enquiries-manager'),'',array('response'=>403)); }
        $consent='1'===tzsem_request_text('post','consent');
        $result= 'join'===$cmd ? self::join($id,$consent,$rev) : ('accept'===$cmd ? self::accept($id,$rev,$consent) : ('withdraw'===$cmd ? self::withdraw($id,$rev) : self::fail('refused')));
        $notice=!empty($result['ok'])?$result['state']:('unknown'===($result['error']??'')?'unknown':'refused');
        wp_safe_redirect(add_query_arg('tzsem_waitlist_result',$notice,TZSEM_Client_Portal::portal_url())); exit;
    }
    public static function menu() { if(self::enabled() && self::owner()){add_submenu_page('tzsem',__('Waitlist','titan-zero-scheduling-enquiries-manager'),__('Waitlist','titan-zero-scheduling-enquiries-manager'),'manage_options',self::PAGE,array(__CLASS__,'render_owner'));} }
    public static function render_owner() {
        if(!self::enabled() || !self::owner()){wp_die(esc_html__('Permission denied.','titan-zero-scheduling-enquiries-manager'),'',array('response'=>403));}
        global $wpdb;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only keyset pagination.
        $cursor=tzsem_request_text('get','before');
        $before=is_string($cursor)&&ctype_digit($cursor)&&(int)$cursor>0?(int)$cursor:PHP_INT_MAX;
        $ids=$wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE company_id=%d AND id<%d AND posted_data LIKE %s ORDER BY id DESC LIMIT 201',
            self::table(),self::company(),$before,'%'.$wpdb->esc_like(self::KEY).'%'));
        echo '<div class="wrap"><h1>'.esc_html__('Local waitlist','titan-zero-scheduling-enquiries-manager').'</h1><p>'.esc_html__('Customers opt in from released bookings in their portal. Offer an available time for the same zero-price service. Offers do not reserve a slot, expire within 24 hours and are visible only in the customer portal. No email is sent.','titan-zero-scheduling-enquiries-manager').'</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only status keyword.
        $notice=tzsem_request_text('get','waitlist_notice');
        if('saved'===$notice){echo '<p role="status">'.esc_html__('Offer saved.','titan-zero-scheduling-enquiries-manager').'</p>';}
        if('refused'===$notice){echo '<p role="status">'.esc_html__('Offer not saved. Check consent, service configuration and availability.','titan-zero-scheduling-enquiries-manager').'</p>';}
        if(!is_array($ids)||!empty($wpdb->last_error)){echo '<p>'.esc_html__('Waitlist unavailable.','titan-zero-scheduling-enquiries-manager').'</p></div>';return;}
        if(count($ids)>200){echo '<p>'.esc_html__('Showing up to 200 records on this page.','titan-zero-scheduling-enquiries-manager').'</p>';}
        foreach(array_slice($ids,0,200) as $id){
            $row=self::row((int)$id,false); if(!$row){continue;} $state=self::state($row);
            if(!is_array($state)||!in_array($state['state'],array('waiting','offered'),true)){continue;}
            /* translators: %d: booking number */
            echo '<p>'.esc_html(sprintf(__('Booking #%d','titan-zero-scheduling-enquiries-manager'),(int)$id).' — '.$row->waitlist_data['apps'][0]['service'].' — '.$state['state']).'</p>';
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            self::hidden('action',self::OWNER_ACTION);self::hidden('booking_id',(int)$id);self::hidden('rev',$state['rev']);wp_nonce_field(self::OWNER_ACTION);
            echo '<label>'.esc_html__('Date','titan-zero-scheduling-enquiries-manager').' <input type="date" name="date" required></label> <label>'.esc_html__('Start (site time)','titan-zero-scheduling-enquiries-manager').' <input type="time" name="start" required></label> <button type="submit">'.esc_html__('Offer time','titan-zero-scheduling-enquiries-manager').'</button></form>';
        }
        if(count($ids)>200){echo '<p><a href="'.esc_url(add_query_arg(array('page'=>self::PAGE,'before'=>(int)$ids[199]),admin_url('admin.php'))).'">'.esc_html__('Older waitlist records','titan-zero-scheduling-enquiries-manager').'</a></p>';}
        echo '</div>';
    }
    public static function owner_post() {
        if(!self::enabled() || !current_user_can('manage_options') || !current_user_can('tz_sem_access') || !self::owner() || 'POST'!==sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']??'')) || !wp_verify_nonce(tzsem_request_text('post','_wpnonce'),self::OWNER_ACTION)){
            wp_die(esc_html__('Permission denied.','titan-zero-scheduling-enquiries-manager'),'',array('response'=>403));
        }
        $id=tzsem_request_text('post','booking_id'); $id=is_string($id)&&ctype_digit($id)?(int)$id:0;
        $result=self::offer($id,tzsem_request_text('post','date'),tzsem_request_text('post','start'),tzsem_request_text('post','rev'));
        wp_safe_redirect(add_query_arg(array('page'=>self::PAGE,'waitlist_notice'=>!empty($result['ok'])?'saved':'refused'),admin_url('admin.php')));exit;
    }
}
