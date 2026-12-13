<?php

// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
/** Opt-in, single-appointment customer rescheduling. Independently implemented; GPL-2.0-only. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/../includes/class-tzsem-request-scalar.php';
require_once __DIR__ . '/class-tzsem-stored-data.php';

require_once __DIR__.'/class-tzsem-customer-cancellation.php';
require_once __DIR__.'/class-tzsem-capacity-lock.php';
require_once __DIR__.'/class-tzsem-customer-transaction.php';
require_once __DIR__ . '/class-tzsem-public-confirmation-guard.php';

final class TZSEM_Customer_Rescheduling {
    const ACTION = 'tzsem_customer_reschedule';
    const RECEIPT = '_tzsem_reschedule';

    /** @var TZSEM_Scheduling_Plugin|null The engine that serves the public change page. */
    private $engine = null;

    public function __construct($engine = null) {
        $this->engine = $engine instanceof TZSEM_Scheduling_Plugin ? $engine : null;
    }

    public function register() {
        add_filter('tzsem_customer_copy_message', array($this,'customer_copy'), 10, 4);
        add_action('admin_post_'.self::ACTION, array($this,'handle_public_request'));
        add_action('admin_post_nopriv_'.self::ACTION, array($this,'handle_public_request'));
    }

    /** Reschedule links are valid for this long from issue, the same as cancellation links. */
    const TOKEN_TTL = 1209600; // 14 days

    /**
     * Issues a reschedule link for now: the token plus the issue time and the expiry 14 days later.
     * Returns null when the inputs are not usable, so no link is ever built without a signature.
     */
    public static function issue($id, $tzsem_local_form, $email, $version, $secret, $now=null) {
        $issued=null===$now?time():(int)$now;
        $token=self::token($id,$tzsem_local_form,$email,$version,$secret,$issued,$issued+self::TOKEN_TTL);
        return $token==='' ? null : array('token'=>$token,'issued'=>$issued,'expires'=>$issued+self::TOKEN_TTL);
    }

    /** True while a link issued at $issued is still inside its fixed 14 days. Viewing never changes $issued. */
    public static function is_live($issued, $now=null) {
        $issued=(int)$issued; $now=null===$now?time():(int)$now;
        return $issued>0 && $now<=$issued+self::TOKEN_TTL;
    }

    /**
     * HMAC over booking, form, e-mail, booking version, issue time and expiry. A token without an issue time,
     * or whose expiry is not exactly 14 days after its issue time, is not produced.
     */
    public static function token($id, $tzsem_local_form, $email, $version, $secret, $issued=0, $expires=0) {
        $id=TZSEM_Customer_Cancellation::normalize_booking_id($id);
        $tzsem_local_form=TZSEM_Customer_Cancellation::normalize_booking_id($tzsem_local_form);
        $issued=self::normalize_time($issued); $expires=self::normalize_time($expires);
        if (!$id || !$tzsem_local_form || !is_string($email) || !filter_var($email,FILTER_VALIDATE_EMAIL) ||
            !is_string($version) || !preg_match('/^[a-f0-9]{64}$/D',$version) || !is_string($secret) || $secret==='' ||
            !$issued || $expires!==$issued+self::TOKEN_TTL) { return ''; }
        return hash_hmac('sha256','titan-zero-scheduling-enquiries-manager/customer-reschedule/v2|'.$id.'|'.$tzsem_local_form.'|'.strtolower($email).'|'.$version.'|'.$issued.'|'.$expires,$secret);
    }

    /** True only for a well-formed token, issued for this booking version, that has not expired. */
    public static function verify_token($id, $tzsem_local_form, $email, $token, $version, $secret, $issued, $expires, $now=null) {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) { return false; }
        $issued=self::normalize_time($issued); $expires=self::normalize_time($expires);
        $now=null===$now?time():(int)$now;
        // A link issued well in the future (beyond a small clock-skew allowance) is refused, as is one past its expiry.
        if (!$issued || !$expires || $issued>$now+300 || $expires<$now) { return false; }
        $expected=self::token($id,$tzsem_local_form,$email,$version,$secret,$issued,$expires);
        return '' !== $expected && hash_equals($expected,$token);
    }

    /** Accepts a positive integer or a string of digits, and returns it as an int, or 0. */
    public static function normalize_time($value) {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) { return 0; }
        return (int)$value>0 ? (int)$value : 0;
    }

    public static function decode($raw) {
        if (!is_string($raw) || $raw==='' || strlen($raw)>1048576) { return false; }
        try { $tzsem_data=TZSEM_Stored_Data::decode($raw); }
        catch (Throwable $error) { return false; }
        return is_array($tzsem_data) && self::safe_values($tzsem_data) ? $tzsem_data : false;
    }

    private static function safe_values($tzsem_data, $depth=0) {
        if ($depth>32) { return false; }
        if (is_array($tzsem_data)) {
            foreach ($tzsem_data as $tzsem_value) { if (!self::safe_values($tzsem_value,$depth+1)) { return false; } }
            return true;
        }
        return is_null($tzsem_data) || is_scalar($tzsem_data);
    }

    public static function version($row) {
        return hash('sha256',serialize(array($row->posted_data,$row->data,$row->notifyto,(int)$row->formid)));
    }

    private static function fingerprint($tzsem_data, $text) {
        unset($tzsem_data[self::RECEIPT]);
        return hash('sha256',serialize(array($tzsem_data,$text)));
    }

    private static function recipient($tzsem_value) {
        return is_string($tzsem_value) && !preg_match('/[,;\s<>]/',$tzsem_value) && is_email($tzsem_value) ? $tzsem_value : '';
    }

    /** Invoked only by the actual customer-copy branch, never admin or payer delivery. */
    public function customer_copy($tzsem_message, $row, $headers, $engine) {
        if (!is_string($tzsem_message) || !is_object($row) || !($engine instanceof TZSEM_Scheduling_Plugin) ||
            self::recipient($row->notifyto)==='' || $engine->get_option('cu_enable_copy_to_user','')!=='true') { return $tzsem_message; }
        $header_text=is_array($headers)?implode("\n",$headers):$headers;
        if (!is_string($header_text) || preg_match('/(^|[\r\n])\s*(cc|bcc)\s*:/i',$header_text)) { return $tzsem_message; }
        try { $tzsem_data=self::decode($row->posted_data); $this->reconcile($engine,$row,$tzsem_data,null,null); }
        catch (Throwable $error) { return $tzsem_message; }
        $version=self::version($row);
        $link=self::issue($row->id,$row->formid,$row->notifyto,$version,wp_salt('auth'));
        if (null===$link) { return $tzsem_message; }
        $url=add_query_arg(array('action'=>self::ACTION,'booking_id'=>(int)$row->id,'form_id'=>(int)$row->formid,
            'version'=>$version,'issued'=>$link['issued'],'expires'=>$link['expires'],'token'=>$link['token']),admin_url('admin-post.php'));
        $tzsem_label=__( 'Change appointment time', 'titan-zero-scheduling-enquiries-manager' );
        return $tzsem_message.($engine->get_option('cu_emailformat','text')==='html'
            ? '<p><a href="'.esc_url($url).'">'.esc_html($tzsem_label).'</a></p>' : "\n\n".$tzsem_label.":\n".$url);
    }

    /** Validate and reconstruct the supported donor representation without re-extracting/repricing it. */
    private function reconcile($engine, $row, $tzsem_data, $tzsem_date, $start) {
        if (!is_array($tzsem_data) || array_key_exists('lock',$tzsem_data) || !isset($tzsem_data['apps']) ||
            !is_array($tzsem_data['apps']) || array_keys($tzsem_data['apps'])!==array(0) || !is_array($tzsem_data['apps'][0])) {
            throw new InvalidArgumentException('unsupported_booking');
        }
        $tzsem_app=$tzsem_data['apps'][0];
        foreach (array('id','cancelled','serviceindex','service','duration','price','date','slot','field','quant','sid') as $tzsem_key) {
            if (!array_key_exists($tzsem_key,$tzsem_app)) { throw new InvalidArgumentException('unsupported_booking'); }
        }
        if (TZSEM_Scheduling::integer($tzsem_app['id'],1,1)!==1 || TZSEM_Scheduling::integer($tzsem_app['serviceindex'],0)===null ||
            (!is_int($tzsem_app['sid']) && !is_string($tzsem_app['sid'])) ||
            (!is_int($tzsem_app['price']) && !is_float($tzsem_app['price']) && !is_string($tzsem_app['price'])) || !is_numeric($tzsem_app['price']) || !is_finite((float)$tzsem_app['price']) || (float)$tzsem_app['price']<0 ||
            (isset($tzsem_app['military']) && !in_array($tzsem_app['military'],array(0,1,'0','1',''),true)) || !in_array($tzsem_app['cancelled'],array('','Approved','Pending'),true) ||
            !is_string($tzsem_app['service']) || !is_string($tzsem_app['field']) || !is_scalar($tzsem_app['sid']) ||
            (isset($tzsem_data['formid']) && TZSEM_Customer_Cancellation::normalize_booking_id($tzsem_data['formid'])!==(int)$row->formid)) {
            throw new InvalidArgumentException('unsupported_booking');
        }
        // These alternative extension representations need their own adapter, not a partial edit.
        foreach (array('start','end','starttime','endtime','date_end','start_date','end_date','app_start','app_end','app_start_1','app_end_1','app_startdate_1','app_enddate_1','recurrence','series') as $tzsem_key) {
            if (array_key_exists($tzsem_key,$tzsem_app) || array_key_exists($tzsem_key,$tzsem_data)) { throw new InvalidArgumentException('unsupported_booking'); }
        }
        foreach (array_keys($tzsem_data) as $tzsem_key) {
            if (is_string($tzsem_key) && preg_match('/^app_.*_([0-9]+)$/D',$tzsem_key,$m) && $m[1]!=='1') { throw new InvalidArgumentException('unsupported_booking'); }
        }
        $decoded=json_decode($engine->cleanJSON($engine->get_option('form_structure',TZSEM_BOOK_DEFAULT_form_structure)));
        if (!is_array($decoded) || !isset($decoded[0]) || !is_array($decoded[0])) { throw new InvalidArgumentException('invalid_configuration'); }
        $fields=$decoded[0]; $map=TZSEM_Scheduling::configuration($fields);
        if (!isset($map[$tzsem_app['field']])) { throw new InvalidArgumentException('unknown_service'); }
        $index=null;
        if ((string)$tzsem_app['sid']!=='') {
            foreach ($map[$tzsem_app['field']]['services'] as $tzsem_key=>$service) {
                if ($service['sid']===(string)$tzsem_app['sid']) { $index=$tzsem_key; break; }
            }
        } else {
            // Services without a stored ID are matched by position, as the scheduler does.
            $requested=TZSEM_Scheduling::integer($tzsem_app['serviceindex'],0);
            if ($requested!==null && isset($map[$tzsem_app['field']]['services'][$requested]) &&
                $map[$tzsem_app['field']]['services'][$requested]['sid']==='') { $index=$requested; }
        }
        if ($index===null) { throw new InvalidArgumentException('unknown_service'); }
        $service=$map[$tzsem_app['field']]['services'][$index];
        $interval=TZSEM_Scheduling::interval($tzsem_app['date'],$tzsem_app['slot']);
        if (!self::same_day_slot($tzsem_app['slot'])) { throw new InvalidArgumentException('unsupported_overnight'); }
        if (TZSEM_Scheduling::integer($tzsem_app['duration'],1,1440)!==$interval['duration'] || $service['duration']!==$interval['duration'] ||
            TZSEM_Scheduling::integer($tzsem_app['quant'],1,$service['capacity'])===null) { throw new InvalidArgumentException('unsupported_booking'); }
        $new=$tzsem_app;
        if ($tzsem_date!==null) {
            TZSEM_Scheduling::date($tzsem_date);
            $new['date']=$tzsem_date; $new['slot']=TZSEM_Scheduling::slot($start,$interval['duration']);
            if (!self::same_day_slot($new['slot'])) { throw new InvalidArgumentException('unsupported_overnight'); }
            $new['serviceindex']=$index;
        }
        $old_text=$engine->get_appointments_text(array($tzsem_app)); $new_text=$engine->get_appointments_text(array($new));
        $old_flat=$this->flat($engine,$tzsem_app); $new_flat=$this->flat($engine,$new);
        foreach ($old_flat as $tzsem_key=>$tzsem_value) {
            if (!array_key_exists($tzsem_key.'_1',$tzsem_data) || $tzsem_data[$tzsem_key.'_1']!==$tzsem_value) { throw new InvalidArgumentException('inconsistent_booking'); }
            $tzsem_data[$tzsem_key.'_1']=$new_flat[$tzsem_key];
            if (array_key_exists($tzsem_key,$tzsem_data)) {
                if ($tzsem_data[$tzsem_key]!==$tzsem_value) { throw new InvalidArgumentException('inconsistent_booking'); }
                $tzsem_data[$tzsem_key]=$new_flat[$tzsem_key];
            }
        }
        foreach (array('status'=>'cancelled','service'=>'service','duration'=>'duration','price'=>'price','quantity'=>'quant') as $flat=>$nested) {
            if (!array_key_exists('app_'.$flat.'_1',$tzsem_data) || $tzsem_data['app_'.$flat.'_1']!==$tzsem_app[$nested]) { throw new InvalidArgumentException('inconsistent_booking'); }
            if (array_key_exists('app_'.$flat,$tzsem_data) && $tzsem_data['app_'.$flat]!==$tzsem_app[$nested]) { throw new InvalidArgumentException('inconsistent_booking'); }
        }
        if (!isset($tzsem_data[$tzsem_app['field']]) || $tzsem_data[$tzsem_app['field']]!==$old_text) { throw new InvalidArgumentException('inconsistent_booking'); }
        $appointment_fields=array();
        foreach ($fields as $field) {
            if (isset($field->ftype,$field->name) && $field->ftype==='fapp' && array_key_exists($field->name,$tzsem_data)) {
                $appointment_fields[$field->name]=true;
                if ($tzsem_data[$field->name]!==$old_text) { throw new InvalidArgumentException('inconsistent_booking'); }
                $tzsem_data[$field->name]=$new_text;
            }
        }
        foreach ($tzsem_data as $tzsem_key=>$tzsem_value) {
            if (is_string($tzsem_key) && !isset($appointment_fields[$tzsem_key]) && $tzsem_value===$old_text) {
                throw new InvalidArgumentException('inconsistent_booking');
            }
        }
        $prefix=__('Appointments','titan-zero-scheduling-enquiries-manager').":\n".$old_text."\n";
        if (!is_string($row->data) || strncmp($row->data,$prefix,strlen($prefix))!==0) { throw new InvalidArgumentException('inconsistent_booking'); }
        $text=__('Appointments','titan-zero-scheduling-enquiries-manager').":\n".$new_text."\n".substr($row->data,strlen($prefix));
        $tzsem_data['apps'][0]=$new;
        $assessment=$new; $assessment['serviceindex']=$index;
        return array('data'=>$tzsem_data,'text'=>$text,'appointment'=>$assessment,'original'=>$tzsem_app);
    }

    /** The inherited 12-hour formatter cannot truthfully label next-day end times. */
    public static function same_day_slot($slot) {
        if (!is_string($slot) || !preg_match('/^([0-9]{2}):([0-9]{2})\/([0-9]{2}):([0-9]{2})$/D',$slot,$m)) { return false; }
        return (int)$m[1]<24 && (int)$m[2]<60 && (int)$m[3]<24 && (int)$m[4]<60 && substr($slot,6)>substr($slot,0,5);
    }

    private function flat($engine, $tzsem_app) {
        $parts=explode('/',$tzsem_app['slot']); $non_military=empty($tzsem_app['military']);
        return array('app_date'=>$engine->format_date($tzsem_app['date']), 'app_slot'=>$tzsem_app['slot'],
            'app_starttime'=>$engine->format12hours($parts[0],$non_military), 'app_endtime'=>$engine->format12hours($parts[1],$non_military));
    }

    /** Public capability-link route. is_admin() here does not grant any permission. */
    public function request($engine, $input, $method) {
        global $wpdb;
        if (!in_array($method,array('GET','POST'),true)) { return $this->result(405,__( 'Use the appointment change form.', 'titan-zero-scheduling-enquiries-manager' )); }
        if (!($engine instanceof TZSEM_Scheduling_Plugin) || !is_array($input)) { return $this->result(503,__( 'Appointment changes are temporarily unavailable.', 'titan-zero-scheduling-enquiries-manager' )); }
        $id=TZSEM_Customer_Cancellation::normalize_booking_id($input['booking_id']??null);
        $tzsem_local_form=TZSEM_Customer_Cancellation::normalize_booking_id($input['form_id']??null);
        $version=$input['version']??''; $token=$input['token']??'';
        $issued=self::normalize_time($input['issued']??null); $expires=self::normalize_time($input['expires']??null);
        if (!$id || !$tzsem_local_form || !is_string($version) || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token) || !$issued || !$expires) { return $this->result(404,__( 'This appointment change link is invalid.', 'titan-zero-scheduling-enquiries-manager' )); }
        // Public signed-link lookups must fail closed even when a database adapter
        // throws, not just when wpdb reports last_error after returning.
        try {
            $row=$wpdb->get_row($wpdb->prepare('SELECT id, formid, notifyto, posted_data, data FROM %i WHERE id=%d AND formid=%d',$wpdb->prefix.TZSEM_Tables::BOOKINGS,$id,$tzsem_local_form));
            if (!empty($wpdb->last_error)) { return $this->result(503,__( 'The booking could not be read. Please try again.', 'titan-zero-scheduling-enquiries-manager' )); }
        } catch (Throwable $tzsem_error) {
            return $this->result(503,__( 'The booking could not be read. Please try again.', 'titan-zero-scheduling-enquiries-manager' ));
        }
        if (!is_object($row) || self::recipient($row->notifyto ?? null)==='') { return $this->result(404,__( 'This appointment change link is invalid.', 'titan-zero-scheduling-enquiries-manager' )); }
        try { $valid=self::verify_token($id,$tzsem_local_form,$row->notifyto,$token,$version,wp_salt('auth'),$issued,$expires); }
        catch (Throwable $tzsem_error) { return $this->result(503,__( 'Appointment verification is temporarily unavailable.', 'titan-zero-scheduling-enquiries-manager' )); }
        if (!$valid) { return $this->result(404,__( 'This appointment change link is invalid.', 'titan-zero-scheduling-enquiries-manager' )); }
        // The HMAC above authenticates this booking/form/customer link. A
        // nopriv request may have no active Workspace tenant session; derive
        // its company from the form instead, rejecting explicit mismatches.
        $ownership = TZSEM_Customer_Public_Owner::resolve( (int) $row->formid );
        if ( 'unavailable' === $ownership['status'] ) {
            return $this->result(503,__( 'Appointment verification is temporarily unavailable.', 'titan-zero-scheduling-enquiries-manager' ));
        }
        if ( 'matched' !== $ownership['status'] ) {
            return $this->result(404,__( 'This appointment change link is invalid.', 'titan-zero-scheduling-enquiries-manager' ));
        }
        $company = $ownership['company'];
        $tzsem_data=self::decode($row->posted_data);
        $tzsem_date=$input['date']??null; $start=$input['start']??null;
        if (self::version($row)!==$version) {
            $receipt=is_array($tzsem_data)?($tzsem_data[self::RECEIPT]??null):null;
            $completed=$method==='GET' && ($input['completed']??null)==='1';
            if ((($method==='POST' && ($input['confirm_reschedule']??null)==='1') || $completed) && is_array($receipt) &&
                ($receipt['from_version']??null)===$version && ($receipt['date']??null)===$tzsem_date && ($receipt['start']??null)===$start &&
                ($receipt['fingerprint']??null)===self::fingerprint($tzsem_data,$row->data)) {
                $tzsem_message=__( 'This appointment change is already saved. No further change was made. ', 'titan-zero-scheduling-enquiries-manager' );
                $tzsem_message.=(($tzsem_data['apps'][0]['cancelled']??'')==='Pending'?__( 'Your request remains pending review. ', 'titan-zero-scheduling-enquiries-manager' ):__( 'Your appointment time has changed. ', 'titan-zero-scheduling-enquiries-manager' ));
                $tzsem_message.=__( 'Saved time: ', 'titan-zero-scheduling-enquiries-manager' ).($tzsem_data['app_date_1']??'').' '.($tzsem_data['app_starttime_1']??'').' to '.($tzsem_data['app_endtime_1']??'').'.';
                if (($input['notice']??null)==='mail_failed' && is_string($input['notice_token']??null) &&
                    hash_equals(self::completion_signature($token),$input['notice_token'])) {
                    $tzsem_message.=' The change was saved, but the email notice could not be sent.';
                }
                if (($input['notice']??null)==='followup_failed' && is_string($input['notice_token']??null) &&
                    hash_equals(self::completion_signature($token,'followup_failed'),$input['notice_token'])) {
                    $tzsem_message.=' The change was saved, but a follow-up step could not be completed. Contact the booking administrator if you do not receive a confirmation.';
                }
                return $this->result(200,$tzsem_message);
            }
            return $this->result(409,__( 'This booking has changed. Please use the latest appointment change link or contact the booking administrator.', 'titan-zero-scheduling-enquiries-manager' ));
        }
        // An unavailable scheduler must not leak an exception through the public endpoint.
        // Snapshot its mutable state before changing the active booking form.
        try {
            $original_id=$engine->getId(); $buffered_id=$engine->option_buffered_id; $buffered_item=$engine->option_buffered_item;
        } catch (Throwable $tzsem_error) {
            return $this->result(503,__( 'Appointment changes are temporarily unavailable. Please try again.', 'titan-zero-scheduling-enquiries-manager' ));
        }
        try {
            $engine->setId($tzsem_local_form); $engine->option_buffered_id=-1; $engine->option_buffered_item=false;
            $base=$this->reconcile($engine,$row,$tzsem_data,null,null);
            $context=array('booking_id'=>$id,'form_id'=>$tzsem_local_form,'version'=>$version,'issued'=>$issued,'expires'=>$expires,'token'=>$token,
                'date'=>$base['original']['date'],'start'=>substr($base['original']['slot'],0,5));
            if ($method==='GET' && ($input['completed']??null)==='1') {
                if ($tzsem_date===$base['original']['date'] && $start===substr($base['original']['slot'],0,5)) {
                    return $this->result(200,__( 'This is already your appointment time. No change was made.', 'titan-zero-scheduling-enquiries-manager' ));
                }
                return $this->result(409,__( 'This appointment change has not been saved. Use the appointment change form to preview and confirm.', 'titan-zero-scheduling-enquiries-manager' ));
            }
            if ($method==='GET' && $tzsem_date===null && $start===null) {
                return $this->result(200,__( 'Choose a new date and start time. Nothing changes until you confirm.', 'titan-zero-scheduling-enquiries-manager' ), $context);
            }
            try { $move=$this->reconcile($engine,$row,$tzsem_data,$tzsem_date,$start); }
            catch (InvalidArgumentException $error) {
                if ($error->getMessage()==='unsupported_overnight') { return $this->result(400,__( 'Choose a time that starts and ends on the same calendar day. Overnight appointment changes are not supported. Your appointment has not changed.', 'titan-zero-scheduling-enquiries-manager' ),$context); }
                return $this->result(400,__( 'Enter a valid date and start time. Your appointment has not changed.', 'titan-zero-scheduling-enquiries-manager' ),$context); }
            if ($tzsem_date===null || $start===null) { return $this->result(400,__( 'Enter a date and start time.', 'titan-zero-scheduling-enquiries-manager' ),$context); }
            $context['date']=$tzsem_date; $context['start']=$start;
            $assessment=$engine->assess_existing_appointment(array($move['appointment']),$id);
            if (!$assessment['ok']) { return $this->result(409,__( 'That time conflicts with booking capacity or a block. Choose another time. Your appointment has not changed.', 'titan-zero-scheduling-enquiries-manager' ),$context); }
            if ($method==='GET') {
                return $this->result(200,__( 'Review the new appointment time: ', 'titan-zero-scheduling-enquiries-manager' ).$engine->get_appointments_text(array($move['appointment'])).($base['original']['cancelled']==='Pending'?' This request will remain pending review.':''),$context,true);
            }
            if (($input['confirm_reschedule']??null)!=='1') { return $this->result(400,__( 'Preview the time and use Confirm appointment change.', 'titan-zero-scheduling-enquiries-manager' ),$context); }
            // The confirm POST changes the booking: verify the nonce for this booking before any lock, write or notice.
            if ( ! isset( $input['_wpnonce'] ) || ! is_string( $input['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $input['_wpnonce'] ) ), 'tz_sem_reschedule_' . $id ) ) { return $this->result(403,__( 'Your confirmation has expired or is not valid. Review the new time again and confirm.', 'titan-zero-scheduling-enquiries-manager' ),$context); }
            if ($move['appointment']['date']===$base['original']['date'] && $move['appointment']['slot']===$base['original']['slot']) {
                return $this->result(200,__( 'This is already your appointment time. No change was made.', 'titan-zero-scheduling-enquiries-manager' ));
            }
            $capacity_lock=TZSEM_Capacity_Lock::acquire($wpdb,$tzsem_local_form);
            if ($capacity_lock===false) {
                return $this->result(503,__( 'Availability could not be checked. Your appointment has not changed. Please try again.', 'titan-zero-scheduling-enquiries-manager' ),$context);
            }
            $tzsem_committed=false;
            $tzsem_result='failure';
            try {
                if (!TZSEM_Customer_Transaction::begin($wpdb)) {
                    $tzsem_result='storage';
                } else {
                    try {
                        // Reassess availability under the lock, before saving or staging any event.
                        $final_assessment=$engine->assess_existing_appointment(array($move['appointment']),$id);
                        if (!$final_assessment['ok']) { $tzsem_result='capacity'; }
                        else {
                            $move['data'][self::RECEIPT]=array('from_version'=>$version,'date'=>$tzsem_date,'start'=>$start,
                                'fingerprint'=>self::fingerprint($move['data'],$move['text']));
                            // Build the optional customer copy from the confirmed updated version BEFORE COMMIT.
                            // The email is queued atomically with the booking, never delivered from this request.
                            $tzsem_email_payload=null;
                            if ($engine->get_option('cu_enable_copy_to_user','')==='true') {
                                $tzsem_local_updated=clone $row;
                                $tzsem_local_updated->posted_data=serialize($move['data']);
                                $tzsem_local_updated->data=$move['text'];
                                $tzsem_pending=$base['original']['cancelled']==='Pending';
                                $tzsem_notice=$tzsem_pending?__( 'Your requested appointment time has changed. Your request remains pending review.', 'titan-zero-scheduling-enquiries-manager' ):__( 'Your appointment time has changed.', 'titan-zero-scheduling-enquiries-manager' );
                                $tzsem_body=$tzsem_notice."\n\nBooking reference: #".$id."\n".$engine->get_appointments_text(array($move['appointment']));
                                $tzsem_format=$engine->get_option('cu_emailformat','text')==='html'?'html':'text';
                                $tzsem_headers=array('Content-Type: text/'.$tzsem_format.'; charset=UTF-8');
                                if ($tzsem_format==='html') { $tzsem_body=nl2br(esc_html($tzsem_body)); }
                                $tzsem_body=$this->customer_copy($tzsem_body,$tzsem_local_updated,$tzsem_headers,$engine);
                                $tzsem_email_payload=array('to'=>$row->notifyto,'subject'=>__( 'Appointment time updated', 'titan-zero-scheduling-enquiries-manager' ),
                                    'body'=>$tzsem_body,'format'=>$tzsem_format);
                            }
                            // An oversized confirmation is refused before any write, so the booking is left unchanged.
                            $changed=(null!==$tzsem_email_payload && !TZSEM_Customer_Event_Outbox::valid_reschedule_email($tzsem_email_payload)) ? 'email_size' : $wpdb->query($wpdb->prepare('UPDATE %i SET posted_data=%s, data=%s WHERE id=%d AND formid=%d AND BINARY posted_data=BINARY %s AND BINARY data=BINARY %s AND BINARY notifyto=BINARY %s',
                                $wpdb->prefix.TZSEM_Tables::BOOKINGS,serialize($move['data']),$move['text'],$id,$tzsem_local_form,$row->posted_data,$row->data,$row->notifyto));
                            if ($changed===1) {
                                $tzsem_payload=array('old_date'=>$base['original']['date'],'old_slot'=>$base['original']['slot'],
                                    'date'=>$tzsem_date,'slot'=>$move['appointment']['slot'],'status'=>$base['original']['cancelled']);
                                if (TZSEM_Customer_Event_Outbox::stage($company,$id,$tzsem_local_form,'rescheduled',$version,$tzsem_payload) &&
                                    ($tzsem_email_payload===null || TZSEM_Customer_Event_Outbox::stage($company,$id,$tzsem_local_form,'reschedule_email',$version,$tzsem_email_payload))) {
                                    $tzsem_result=TZSEM_Customer_Transaction::commit($wpdb);
                                    $tzsem_committed=$tzsem_result==='committed';
                                    if (!$tzsem_committed) { $tzsem_result='commit_unknown'; }
                                } else { $tzsem_result='stage'; }
                            } else { $tzsem_result=$changed==='email_size'?'email_size':($changed===false?'write':'conflict'); }
                        }
                    } catch (Throwable $tzsem_error) { $tzsem_result='write'; }
                    if (!$tzsem_committed && $tzsem_result!=='commit_unknown') { TZSEM_Customer_Transaction::rollback($wpdb); }
                }
            } finally {
                TZSEM_Capacity_Lock::release($wpdb,$capacity_lock);
            }
            if (!$tzsem_committed) {
                if ($tzsem_result==='capacity') { return $this->result(409,__( 'That time conflicts with booking capacity or a block. Your appointment has not changed.', 'titan-zero-scheduling-enquiries-manager' ),$context); }
                if ($tzsem_result==='email_size') { return $this->result(409,__( 'The confirmation email for this change is too long to send, so the change was not saved. Your appointment has not changed. Contact the booking administrator.', 'titan-zero-scheduling-enquiries-manager' ),$context); }
                if ($tzsem_result==='conflict') { return $this->result(409,__( 'This booking changed before the appointment change could be saved.', 'titan-zero-scheduling-enquiries-manager' )); }
                return $this->result(503,__( 'The appointment change could not be confirmed safely. Check its status before retrying.', 'titan-zero-scheduling-enquiries-manager' ),$context);
            }
            // The booking change is committed. A failure in a follow-up step must not report the reschedule as failed.
            $followup_failed=false;
            try {
                TZSEM_Customer_Event_Outbox::schedule();
                do_action('tzsem_cache_clean',$tzsem_local_form);
                // Synchronous, after commit: reminder add-ons re-queue for the new slot before the old one can fire.
                do_action('tzsem_booking_time_changed',$id,$tzsem_local_form,$company);
            } catch (Throwable $tzsem_error) { $followup_failed=true; }
            $pending=$base['original']['cancelled']==='Pending';
            $notice=$pending?__( 'Your requested appointment time has changed. Your request remains pending review.', 'titan-zero-scheduling-enquiries-manager' ):__( 'Your appointment time has changed.', 'titan-zero-scheduling-enquiries-manager' );
            // A successful booking change queues its customer copy for retryable delivery.
            // No synchronous wp_mail call can be lost in the post-commit window.
            return $this->result(200,$notice,array(),false,false,$followup_failed);
        } catch (InvalidArgumentException $error) {
            if ($error->getMessage()==='unsupported_overnight') { return $this->result(409,__( 'Overnight appointments cannot be changed with this form. Contact the booking administrator. Your appointment has not changed.', 'titan-zero-scheduling-enquiries-manager' )); }
            if ($error->getMessage()==='booking_storage_unavailable') { return $this->result(503,__( 'Availability could not be checked. Your appointment has not changed. Please try again.', 'titan-zero-scheduling-enquiries-manager' )); }
            return $this->result(409,__( 'This booking cannot be changed with this single-appointment form. Contact the booking administrator.', 'titan-zero-scheduling-enquiries-manager' ));
        } catch (Throwable $tzsem_error) {
            // Unexpected scheduler/Workspace exceptions must not expose a stack trace
            // or turn a customer preview into an unhandled public request failure.
            // This catch also covers failed availability assessment before mutation.
            return $this->result(503,__( 'Appointment changes are temporarily unavailable. Please try again.', 'titan-zero-scheduling-enquiries-manager' ));
        } finally {
            $engine->setId($original_id); $engine->option_buffered_id=$buffered_id; $engine->option_buffered_item=$buffered_item;
        }
    }

    /** Reads only the fields this handler uses, one at a time, each sanitized. Missing or non-text values are left out. */
    private static function read_fields($source) {
        $input=array();
        foreach (array('booking_id','form_id','version','issued','expires','token','date','start','completed','confirm_reschedule','notice','notice_token','_wpnonce') as $field) {
            if (!isset($source[$field])) { continue; }
            $value=wp_unslash($source[$field]);
            if (is_string($value)) { $input[$field]=sanitize_text_field($value); }
        }
        return $input;
    }

    private static function completion_signature($token,$kind='mail_failed') {
        return hash_hmac('sha256','titan-zero-scheduling-enquiries-manager/reschedule-result/v1|'.$token.'|'.$kind,wp_salt('auth'));
    }

    private function result($status, $tzsem_message, $context=array(), $preview=false, $mail_failed=false, $followup_failed=false) {
        return array('status'=>$status,'message'=>$tzsem_message,'context'=>$context,'preview'=>$preview,'mail_failed'=>$mail_failed,'followup_failed'=>$followup_failed);
    }

    public function handle_public_request() {
        // admin-post is an admin context, where the shortcode is not registered, so the engine is passed in at boot.
        $engine=$this->engine;
        if (!($engine instanceof TZSEM_Scheduling_Plugin)) {
            $engine=$GLOBALS['tz_sem_plugin']??null;
        }
        if (!($engine instanceof TZSEM_Scheduling_Plugin)) {
            $callback=$GLOBALS['shortcode_tags']['TZSEM_SCHEDULING']??null;
            $engine=is_array($callback)?($callback[0]??null):null;
        }
        nocache_headers();
        if (!headers_sent()) { header('Referrer-Policy: no-referrer'); header('X-Robots-Tag: noindex, nofollow',true); }
        $method=isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])?strtoupper(tzsem_request_text( 'server', 'REQUEST_METHOD' )):'GET';
        // Only GET may preview, and only POST may mutate. Reject other verbs before any request fields are read.
        if ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
            status_header( 405 );
            if ( ! headers_sent() ) { header( 'Allow: GET, POST' ); }
            $this->render( $this->result( 405, __( 'This request method is not supported.', 'titan-zero-scheduling-enquiries-manager' ) ) );
            return;
        }
        // Explicit POST confirmation: missing, invalid or malformed booking-bound nonces fail closed.
        if ( 'POST' === $method ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- POST nonce (wp_verify_nonce, action tz_sem_reschedule_<booking_id>) is verified inside TZSEM_Public_Confirmation_Guard::authorized() before any POST field is used.
            if ( ! TZSEM_Public_Confirmation_Guard::authorized( $method, $_POST, 'tz_sem_reschedule_' ) ) {
                status_header( 403 );
                $this->render( $this->result( 403, __( 'Your confirmation has expired or is not valid. Review the new time again and confirm.', 'titan-zero-scheduling-enquiries-manager' ) ) );
                exit;
            }
        }
        // GET reads only fill the form. Each value is unslashed and sanitized in read_fields().
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- POST is nonce-checked by the guard above; GET is a read-only form preview. Values are unslashed and sanitized in read_fields().
        $input=self::read_fields('POST'===$method?$_POST:$_GET);
        $result=$this->request($engine,$input,$method);
        // Successful POSTs leave no sensitive POST history entry for Back/Refresh to resubmit.
        // The GET completion view verifies the same signed identity and the saved receipt again.
        if ($method==='POST' && $result['status']===200 && !$result['context'] && !headers_sent()) {
            $args=array_intersect_key($input,array_flip(array('booking_id','form_id','version','issued','expires','token','date','start')));
            $args['action']=self::ACTION;$args['completed']='1';
            if ($result['mail_failed']) {$args['notice']='mail_failed';$args['notice_token']=self::completion_signature($args['token']);}
            if ($result['followup_failed']) {$args['notice']='followup_failed';$args['notice_token']=self::completion_signature($args['token'],'followup_failed');}
            wp_safe_redirect(add_query_arg($args,admin_url('admin-post.php')),303);
            exit;
        }
        status_header($result['status']);
        $this->render($result);
        exit;
    }

    public function render($result) {
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>'.esc_html__( 'Change appointment time', 'titan-zero-scheduling-enquiries-manager' ).'</title></head><body><main>';
        echo '<h1>'.esc_html__( 'Change appointment time', 'titan-zero-scheduling-enquiries-manager' ).'</h1><p role="status">'.esc_html($result['message']).'</p>';
        if ($result['context']) {
            $c=$result['context'];
            echo '<p>'.esc_html__( 'Times use the WordPress site timezone. Opening hours, closed dates, booking limits, daylight-saving transitions, capacity and blocks are checked again on confirmation.', 'titan-zero-scheduling-enquiries-manager' ).'</p>';
            echo '<form method="'.($result['preview']?'post':'get').'" action="'.esc_url(admin_url('admin-post.php')).'">';
            foreach (array('action'=>self::ACTION,'booking_id'=>$c['booking_id'],'form_id'=>$c['form_id'],'version'=>$c['version'],'issued'=>$c['issued'],'expires'=>$c['expires'],'token'=>$c['token']) as $tzsem_key=>$tzsem_value) {
                echo '<input type="hidden" name="'.esc_attr($tzsem_key).'" value="'.esc_attr((string)$tzsem_value).'">';
            }
            echo '<p><label for="tzsem-date">'.esc_html__( 'New appointment date', 'titan-zero-scheduling-enquiries-manager' ).'</label> <input required type="date" id="tzsem-date" name="date" value="'.esc_attr($c['date']).'"'.($result['preview']?' readonly':'').'></p>';
            echo '<p><label for="tzsem-start">'.esc_html__( 'New start time', 'titan-zero-scheduling-enquiries-manager' ).'</label> <input required type="time" step="60" id="tzsem-start" name="start" value="'.esc_attr($c['start']).'"'.($result['preview']?' readonly':'').'></p>';
            if ($result['preview']) { wp_nonce_field('tz_sem_reschedule_'.(int)$c['booking_id'],'_wpnonce',false); }
            echo $result['preview']?'<button type="submit" name="confirm_reschedule" value="1">'.esc_html__( 'Confirm appointment change', 'titan-zero-scheduling-enquiries-manager' ).'</button>':'<button type="submit">'.esc_html__( 'Preview appointment change', 'titan-zero-scheduling-enquiries-manager' ).'</button>';
            echo '</form>';
            if ($result['preview']) {
                $url=add_query_arg(array('action'=>self::ACTION,'booking_id'=>$c['booking_id'],'form_id'=>$c['form_id'],'version'=>$c['version'],'issued'=>$c['issued'],'expires'=>$c['expires'],'token'=>$c['token']),admin_url('admin-post.php'));
                echo '<p><a href="'.esc_url($url).'">'.esc_html__( 'Choose a different time', 'titan-zero-scheduling-enquiries-manager' ).'</a></p>';
            }
        }
        echo '</main></body></html>';
    }
}
