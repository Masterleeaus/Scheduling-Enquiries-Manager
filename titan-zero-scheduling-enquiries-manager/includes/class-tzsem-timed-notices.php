<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-tzsem-addon-support.php';
require_once __DIR__ . '/class-tzsem-stored-data.php';
require_once __DIR__ . '/class-tzsem-local-automation-settings.php';
require_once __DIR__ . '/class-tzsem-timed-notice-attempt.php';
require_once __DIR__ . '/class-tzsem-capacity-lock.php';
require_once __DIR__ . '/class-tzsem-connected-booking.php';

/**
 * Schedules and sends one email per appointment at a fixed offset from the
 * appointment start (reminders) or end (follow-ups). Used by the reminder and
 * follow-up add-ons. GPL-2.0-only.
 *
 * Events are scheduled when a booking is saved. Each event re-checks the
 * booking when it fires, so cancelled or still-pending appointments are skipped.
 */
final class TZSEM_Timed_Notices {
    const LEGACY_GRACE = 300;
    const FRESH_GRACE = 86400;

    private static function booking_row( $booking,$company ) {
        global $wpdb;
        $r=$wpdb->get_row($wpdb->prepare('SELECT id,formid,notifyto,posted_data FROM %i WHERE id=%d AND company_id=%d',$wpdb->prefix.TZSEM_Tables::BOOKINGS,$booking,$company));
        return is_object($r)&&empty($wpdb->last_error)&&is_string($r->posted_data??null)&&is_string($r->notifyto??null)?$r:null;
    }

    /** Current persisted appointment/due identity. HMAC prevents event args exposing customer fields. */
    private static function notice_context( $row,$company,$booking,$index,$key ) {
        if ( ! is_object($row) || ! in_array($key,array('reminder','followup'),true) ||
             (int)$row->id!==$booking || TZSEM_Scoped_Store::company_for_form((int)$row->formid)!==$company ||
             ! TZSEM_Local_Automation_Settings::enabled($key,$company) ) { return null; }
        $hours=TZSEM_Local_Automation_Settings::hours($key,$company,(int)$row->formid);
        // Match the existing settings writer's numeric bound. Never overflow a timestamp.
        if ( ! is_int($hours)||$hours<=0||$hours>100000 ) { return null; }
        $data=TZSEM_Stored_Data::decode_booking($row->posted_data);
        if ( ! is_array($data)||array_key_exists('lock',$data)||! is_array($data['apps'][$index]??null) ) { return null; }
        $app=$data['apps'][$index];$tz=wp_timezone();
        $start=TZSEM_Addon_Support::slot_boundary($app['date']??'',$app['slot']??'','start',$tz);
        $end=TZSEM_Addon_Support::slot_boundary($app['date']??'',$app['slot']??'','end',$tz);
        if ( false===$start||false===$end||$end->getTimestamp()<=$start->getTimestamp() ) { return null; }
        $due='reminder'===$key?$start->getTimestamp()-$hours*HOUR_IN_SECONDS:$end->getTimestamp()+$hours*HOUR_IN_SECONDS;
        if ( ! is_int($due)||$due<=0 ) { return null; }
        $revision=hash_hmac('sha256',wp_json_encode(array($company,$booking,(int)$row->formid,$index,$key,$start->getTimestamp(),$end->getTimestamp(),$due,
            hash('sha256',$row->posted_data),hash('sha256',$row->notifyto))),wp_salt('nonce'));
        return array('data'=>$data,'app'=>$app,'start'=>$start,'end'=>$end,'due'=>$due,'revision'=>$revision,'hours'=>$hours,'form'=>(int)$row->formid);
    }

    private static function due_now( array $c,$key,$scheduled_due,$revision ) {
        $legacy=null===$scheduled_due&&null===$revision;
        if ( ! $legacy && ( ! is_int($scheduled_due)||$scheduled_due!==$c['due']||! is_string($revision)||! preg_match('/^[a-f0-9]{64}$/D',$revision)||! hash_equals($c['revision'],$revision) ) ) { return false; }
        $now=time();$grace=$legacy?self::LEGACY_GRACE:self::FRESH_GRACE;
        if ( $now<$c['due']||$now-$c['due']>$grace ) { return false; }
        return 'reminder'===$key?$now<$c['start']->getTimestamp():$now>$c['end']->getTimestamp();
    }

    /** Prior accepted mail outcomes survive upgrade; their reporting state is not a mail resend signal. */
    private static function prior_reminder( $company,$booking,array $c,$index ) {
        global $wpdb;
        if ( ! class_exists('TZSEM_Smart_Task_Outbox')||! TZSEM_Smart_Task_Outbox::schema_ready() ) { return null; }
        $window=hash('sha256',$c['form'].':'.$index.':'.$c['start']->getTimestamp().':'.$c['end']->getTimestamp());
        $key='booking:reminder:'.$booking.':'.$window;
        $row=$wpdb->get_row($wpdb->prepare('SELECT task_type,task_key,identity_hash,manual_seconds,human_seconds FROM %i WHERE company_id=%d AND identity_hash=%s LIMIT 1',TZSEM_Smart_Task_Outbox::table(),$company,hash('sha256',$company.':booking.reminder_delivered:'.$key)),ARRAY_A);
        if(!empty($wpdb->last_error)){return null;}
        if(null===$row){return false;}
        return is_array($row)&&'booking.reminder_delivered'===$row['task_type']&&$key===$row['task_key']&&0===(int)$row['manual_seconds']&&0===(int)$row['human_seconds']?true:null;
    }


    /**
     * Schedule one event per appointment in a freshly saved booking.
     *
     * @param array  $tzsem_local_params     Pre-insert/process parameters (itemnumber, formid, apps).
     * @param string $tzsem_key        Add-on key, used for settings lookup.
     * @param string $hook       Cron hook to fire.
     * @param string $anchor     'start' or 'end' of the appointment.
     * @param int    $direction  -1 for before the anchor, +1 for after it.
     * @param array  $defaults   Settings defaults (must include 'hours').
     * @param int    $company_id 0 uses the request's company. Pass the booking's company when no request context exists.
     * @return int Number of events scheduled. Event args: booking id, appointment index, company id.
     */
    public static function schedule_booking( array $tzsem_local_params, $tzsem_key, $hook, $anchor, $direction, array $defaults, $company_id = 0 ) {
        if ( defined( 'TZSEM_HOUR_BLOCK_TIMES_PROCESS' ) ) { return 0; }
        $booking_id = isset( $tzsem_local_params['itemnumber'] ) ? (int) $tzsem_local_params['itemnumber'] : 0;
        $formid     = isset( $tzsem_local_params['formid'] ) ? (int) $tzsem_local_params['formid'] : 0;
        if ( $booking_id < 1 || ! isset( $tzsem_local_params['apps'] ) || ! is_array( $tzsem_local_params['apps'] ) ) { return 0; }
        // Cron runs later with no user or company, so the company is written into each event now.
        $company = (int) $company_id > 0 ? (int) $company_id : ( class_exists( 'TZSEM_Scoped_Store' ) ? TZSEM_Scoped_Store::company_id() : 0 );
        if ( $company < 1 || $formid < 1 ||
             TZSEM_Scoped_Store::company_for_form( $formid ) !== $company ||
             ! TZSEM_Local_Automation_Settings::enabled( $tzsem_key, $company ) ) { return 0; }

        // Queue from the committed stored row, never pre-insert payload or a stale hook argument.
        $row=self::booking_row($booking_id,$company);
        if ( null===$row||(int)$row->formid!==$formid ) { return 0; }
        $data=TZSEM_Stored_Data::decode_booking($row->posted_data);
        if(!is_array($data)||!is_array($data['apps']??null)){return 0;}
        $now=time();$scheduled=0;
        foreach(array_keys($data['apps']) as $index){
            if(!is_int($index)||$index<0){continue;}
            $c=self::notice_context($row,$company,$booking_id,$index,$tzsem_key);
            if(null===$c||$c['due']<=$now+60){continue;}
            if(wp_schedule_single_event($c['due'],$hook,array($booking_id,$index,$company,$c['due'],$c['revision']))){++$scheduled;}
        }
        return $scheduled;
    }

    /**
     * Remove every queued event for one booking on a hook. Used before a booking's time or status changes,
     * so an event for the old slot cannot fire. Matches on the booking id and company in the event args.
     *
     * @return int Number of events removed.
     */
    public static function clear_booking( $hook, $booking_id, $company_id ) {
        $booking_id = (int) $booking_id;
        $company_id = (int) $company_id;
        if ( $booking_id < 1 || $company_id < 1 || ! function_exists( '_get_cron_array' ) ) { return 0; }
        $removed = 0;
        foreach ( _get_cron_array() as $timestamp => $hooks ) {
            if ( ! is_array( $hooks ) || ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) { continue; }
            foreach ( $hooks[ $hook ] as $event ) {
                $args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
                if ( isset( $args[0], $args[2] ) && (int) $args[0] === $booking_id && (int) $args[2] === $company_id ) {
                    if ( wp_unschedule_event( (int) $timestamp, $hook, $args ) ) { $removed++; }
                }
            }
        }
        return $removed;
    }

    /**
     * Send the notice for one appointment if it is still due.
     *
     * @param string $tzsem_key             Add-on key.
     * @param int    $booking_id      Booking row ID.
     * @param int    $index           Appointment index within the booking.
     * @param array  $allowed_status  Statuses that may receive this notice ('' = Approved).
     * @param array  $defaults        Settings defaults including subject and body templates.
     * @param int    $company_id      Company the booking belongs to, from the cron event args. Required.
     * @return bool True when an email was handed to wp_mail.
     */
    public static function deliver( $tzsem_key, $booking_id, $index, array $allowed_status, array $defaults, $company_id = 0, $scheduled_due = null, $revision = null ) {
        global $wpdb;
        $booking_id=(int)$booking_id;$index=(int)$index;$company_id=(int)$company_id;
        if($booking_id<1||$index<0||$company_id<1||!is_object($wpdb)||!in_array($tzsem_key,array('reminder','followup'),true)){return false;}
        $row=self::booking_row($booking_id,$company_id);
        $c=self::notice_context($row,$company_id,$booking_id,$index,$tzsem_key);
        if(null===$c||!self::due_now($c,$tzsem_key,$scheduled_due,$revision)||!in_array(TZSEM_Addon_Support::appointment_status($c['app']),$allowed_status,true)){return false;}
        $email=sanitize_email($row->notifyto);
        if(!is_email($email)||'BLOCKED@BY.ADMIN'===strtoupper($email)){return false;}
        // Preserve the canonical capacity -> authority ordering of local status/reschedule writers.
        // Do not hold a DB transaction across mail; the attempt is durably committed first.
        $capacity=TZSEM_Capacity_Lock::acquire($wpdb,$c['form']);if(false===$capacity){return false;}
        $authority=TZSEM_Connected_Booking::lock_local_forms($wpdb,array($c['form']));
        if(false===$authority){TZSEM_Capacity_Lock::release($wpdb,$capacity);return false;}
        try {
            $fresh=self::booking_row($booking_id,$company_id);$current=self::notice_context($fresh,$company_id,$booking_id,$index,$tzsem_key);
            if(null===$current||$current['revision']!==$c['revision']||!self::due_now($current,$tzsem_key,$scheduled_due,$revision)||!in_array(TZSEM_Addon_Support::appointment_status($current['app']),$allowed_status,true)){return false;}
            if('reminder'===$tzsem_key && false!==self::prior_reminder($company_id,$booking_id,$current,$index)){return false;}
            $settings=TZSEM_Addon_Support::form_settings_for_job($tzsem_key,$current['form'],$company_id,$defaults);
            if(!isset($settings['hours'])||!is_numeric($settings['hours'])||(int)$settings['hours']!==$current['hours']){return false;}
            $values=array('booking_id'=>$booking_id,'formname'=>is_string($current['data']['formname']??null)?$current['data']['formname']:'',
                'service'=>is_string($current['app']['service']??null)?$current['app']['service']:'','date'=>wp_date(get_option('date_format'),$current['start']->getTimestamp(),wp_timezone()),
                'start'=>wp_date(get_option('time_format'),$current['start']->getTimestamp(),wp_timezone()),'end'=>wp_date(get_option('time_format'),$current['end']->getTimestamp(),wp_timezone()));
            $subject=TZSEM_Addon_Support::single_line(TZSEM_Addon_Support::fill_template($settings['subject'],$values));
            $body=TZSEM_Addon_Support::fill_template($settings['body'],$values);
            $claim=TZSEM_Timed_Notice_Attempt::claim($company_id,$booking_id,$current['form'],$index,$current['start']->getTimestamp(),$current['end']->getTimestamp(),$tzsem_key);
            if(false===$claim){return false;}
            // Re-read committed bytes and current scoped timing after the durable claim,
            // immediately before mail. A deletion or changed policy is not a send grant.
            $again=self::notice_context(self::booking_row($booking_id,$company_id),$company_id,$booking_id,$index,$tzsem_key);
            if(null===$again||$again['revision']!==$current['revision']||!self::due_now($again,$tzsem_key,$scheduled_due,$revision)||!TZSEM_Timed_Notice_Attempt::owned($claim)){
                TZSEM_Timed_Notice_Attempt::rejected($claim);return false;
            }
            try{$accepted=wp_mail($email,$subject,$body,array('Content-Type: text/plain; charset=UTF-8'));}
            catch(Throwable $ignored){return false;} // Uncertain handoff: retain opaque pending marker; no automatic retry.
            if(false===$accepted){TZSEM_Timed_Notice_Attempt::rejected($claim);return false;}
            if(true!==$accepted){return false;}
            // Never replay a known accepted handoff if persistence or reporting is unavailable.
            TZSEM_Timed_Notice_Attempt::accepted($claim);
            if('reminder'===$tzsem_key&&''===($current['app']['cancelled']??null)){
                require_once __DIR__.'/class-tzsem-booking-outcome-tasks.php';
                try{TZSEM_Booking_Outcome_Tasks::accepted_reminder($company_id,$booking_id,$current['form'],$index,$current['start']->getTimestamp(),$current['end']->getTimestamp());}
                catch(Throwable $ignored){/* Local acceptance is not confirmed delivery. */}
            }
            return true;
        }catch(Throwable $ignored){return false;}
        finally{TZSEM_Connected_Booking::unlock_forms($wpdb,$authority);TZSEM_Capacity_Lock::release($wpdb,$capacity);}
    }

    /** Rebuild only from the current committed company-owned booking. */
    public static function refresh_booking( $key,$hook,$anchor,$direction,array $defaults,$booking,$company ) {
        self::clear_booking($hook,$booking,$company);
        $row=self::booking_row((int)$booking,(int)$company);
        if(null===$row){return 0;}
        $data=TZSEM_Stored_Data::decode_booking($row->posted_data);
        if(!is_array($data)||!is_array($data['apps']??null)){return 0;}
        return self::schedule_booking(array('itemnumber'=>(int)$booking,'formid'=>(int)$row->formid,'apps'=>$data['apps']),$key,$hook,$anchor,$direction,$defaults,(int)$company);
    }
}
