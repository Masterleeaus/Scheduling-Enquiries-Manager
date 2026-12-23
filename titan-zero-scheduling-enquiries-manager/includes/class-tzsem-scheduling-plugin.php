<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned custom tables. Direct queries are intentional: caching these results would serve stale bookings. Values are bound with prepare() or %i placeholders; queries built from fragments are reviewed where marked.
/** Thin scheduling adapter around the retained donor engine. GPL-2.0-only. */
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-tzsem-stored-data.php';

require_once __DIR__ . '/class-tzsem-scheduling.php';
require_once __DIR__ . '/class-tzsem-calendar.php';
require_once __DIR__ . '/class-tzsem-capacity-lock.php';
require_once __DIR__ . '/class-tzsem-scoped-store.php';

class TZSEM_Scheduling_Plugin extends TZSEM_SchedulingPlugin {
    private $tzsem_invalid_selection = false;
    private $tzsem_capacity_submissions = array();

    /** Authoritative owner for this calendar; never use the visitor-selected company. */
    private function capacity_company_id() {
        $form = (int) $this->item;
        if ( $form < 1 ) { return 0; }
        return (int) TZSEM_Scoped_Store::company_for_form( $form );
    }

    /** Acquire before the registered engine's final occupancy read. */
    public function begin_capacity_reservation($tzsem_local_params) {
        global $wpdb;
        $has_apps = is_array($tzsem_local_params) && isset($tzsem_local_params['apps']) && is_array($tzsem_local_params['apps']) && count($tzsem_local_params['apps']) > 0;
        $company_id = $this->capacity_company_id();
        $nested_capacity_write = false;
        foreach ($this->tzsem_capacity_submissions as $frame) {
            if (!empty($frame['has_apps'])) { $nested_capacity_write = true; break; }
        }
        $frame = array('has_apps'=>$has_apps, 'lock'=>false, 'failed'=>false);
        if ($has_apps) {
            if ($company_id < 1) {
                $frame['failed'] = true;
            } elseif ($nested_capacity_write) {
                // A nested write on this PHP request cannot acquire a second
                // connection-scoped reservation; fail it without releasing its parent.
                $frame['failed'] = true;
            } else {
                $frame['lock'] = TZSEM_Capacity_Lock::acquire($wpdb, (int)$this->item);
                $frame['failed'] = ($frame['lock'] === false);
            }
        }
        $this->tzsem_capacity_submissions[] = $frame;
        return !$frame['failed'];
    }

    /** Release ordinary completed frames; unresolved transactions keep their lock until DB termination. */
    public function __destruct() {
        while ( ! empty( $this->tzsem_capacity_submissions ) ) {
            $this->pop_capacity_submission();
        }
    }

    /** The donor calls this after the inserted row is visible to later capacity reads. */
    public function finish_capacity_reservation($tzsem_local_params = array()) {
        $this->pop_capacity_submission();
    }

    /** A failed rollback/close is not permission to release the current capacity lock. */
    public function retain_capacity_reservation() {
        if (empty($this->tzsem_capacity_submissions)) { return; }
        $index = count($this->tzsem_capacity_submissions) - 1;
        if (is_array($this->tzsem_capacity_submissions[$index]['lock'])) {
            $this->tzsem_capacity_submissions[$index]['retain'] = true;
        }
    }

    private function pop_capacity_submission() {
        global $wpdb;
        if (empty($this->tzsem_capacity_submissions)) { return; }
        $frame = array_pop($this->tzsem_capacity_submissions);
        if (empty($frame['retain']) && isset($frame['lock']) && is_array($frame['lock'])) {
            TZSEM_Capacity_Lock::release($wpdb, $frame['lock']);
        }
    }

    /** Normalise before the parent calculates price; never silently accept a partial bad cart. */
    public function extract_appointments($tzsem_local_form, $tzsem_data, $sequence) {
        $this->tzsem_invalid_selection = false;
        try {
            if (!is_array($tzsem_data) || !is_string($sequence)) { throw new InvalidArgumentException('invalid_submission'); }
            $config=TZSEM_Scheduling::configuration($tzsem_local_form);
            $safe_form=array(); $selected_count=0;
            foreach ($tzsem_local_form as $field) {
                if (!is_object($field)) { throw new InvalidArgumentException('invalid_configuration'); }
                $copy=clone $field;
                if (!isset($field->ftype) || $field->ftype !== 'fapp') { $safe_form[]=$copy; continue; }
                $copy->services=array();
                foreach($field->services as $index=>$service){
                    $safe=clone $service;$safe->capacity=$config[$field->name]['services'][$index]['capacity'];$copy->services[$index]=$safe;
                }
                $tzsem_key=$field->name.$sequence;
                if (!isset($tzsem_data[$tzsem_key]) || $tzsem_data[$tzsem_key]==='') { $safe_form[]=$copy; continue; }
                if (!is_string($tzsem_data[$tzsem_key]) || strlen($tzsem_data[$tzsem_key])>32768) { throw new InvalidArgumentException('invalid_selection'); }
                $clean=array();
                foreach(explode(';',$tzsem_data[$tzsem_key]) as $tzsem_selection){
                    if(trim($tzsem_selection)===''){continue;}
                    if(++$selected_count>TZSEM_Scheduling::MAX_OCCURRENCES){throw new InvalidArgumentException('selection_limit');}
                    $parts=preg_split('/\s+/',trim($tzsem_selection));
                    if(count($parts)<3 || count($parts)>4){throw new InvalidArgumentException('invalid_selection');}
                    $index=TZSEM_Scheduling::integer($parts[2],0);
                    if($index===null || !isset($config[$field->name]['services'][$index])){throw new InvalidArgumentException('unknown_service');}
                    $service=$config[$field->name]['services'][$index];
                    $range=TZSEM_Scheduling::interval($parts[0],$parts[1]);
                    if($range['duration']!==$service['duration'] && !defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS')){throw new InvalidArgumentException('duration_mismatch');}
                    $quantity=TZSEM_Scheduling::quantity(isset($parts[3])?$parts[3]:1,$service['capacity']);
                    $clean[]=$parts[0].' '.$parts[1].' '.$index.' '.$quantity;
                }
                if(count($clean)===0){throw new InvalidArgumentException('empty_selection');}
                $tzsem_data[$tzsem_key]=implode(';',$clean);$safe_form[]=$copy;
            }
            return parent::extract_appointments($safe_form,$tzsem_data,$sequence);
        } catch(InvalidArgumentException $error) {
            $this->tzsem_invalid_selection=true;
            return array();
        }
    }

    /** Reject before the donor pre-insert hooks; explicit administrator blocks retain their semantics. */
    public function calendar_selection_is_valid($apps) {
        if ($this->tzsem_invalid_selection) { return false; }
        if (defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS')) { return true; }
        try { $result=TZSEM_Calendar::assess($apps,$this->scheduling_fields(),$this->get_option('date_format','mm/dd/yy')); return $result['ok']; }
        catch (InvalidArgumentException $error) { return false; }
    }

    private function scheduling_fields() {
        $decoded=json_decode($this->cleanJSON($this->get_option('form_structure',TZSEM_BOOK_DEFAULT_form_structure)));
        if(!is_array($decoded) || !isset($decoded[0]) || !is_array($decoded[0])){throw new InvalidArgumentException('invalid_configuration');}
        return $decoded[0];
    }

    /** Query every relevant date, never just the newest 2,000 submissions. No customer data is returned to the preview. */
    private function stored_appointments($apps, $skip_id=0) {
        global $wpdb;
        $company_id = $this->capacity_company_id();
        if ( $company_id < 1 ) { throw new InvalidArgumentException('unknown_calendar_owner'); }
        $dates=array();
        foreach($apps as $tzsem_app){
            $day=TZSEM_Scheduling::date($tzsem_app['date']);
            // One-day visits and up to one-day buffers can touch three adjacent dates.
            for($tzsem_offset=-3;$tzsem_offset<=3;$tzsem_offset++){$dates[$day->modify(($tzsem_offset>=0?'+':'').$tzsem_offset.' days')->format('Y-m-d')]=true;}
        }
        $stored=array();$seen=array();
        // One literal prepared query per date; results are de-duplicated by id below.
        foreach(array_keys($dates)as$tzsem_date){
            $tzsem_local_rows=$wpdb->get_results($wpdb->prepare(
                'SELECT id, notifyto, posted_data FROM %i WHERE formid=%d AND company_id=%d AND posted_data LIKE %s',
                $wpdb->prefix.TZSEM_Tables::BOOKINGS,(int)$this->item,$company_id,'%'.$wpdb->esc_like($tzsem_date).'%'
            ));
            if(!is_array($tzsem_local_rows) || !empty($wpdb->last_error)){throw new InvalidArgumentException('booking_storage_unavailable');}
            foreach($tzsem_local_rows as$row){
                $id=isset($row->id)?(int)$row->id:0;
                if($id===$skip_id || isset($seen[$id])){continue;}$seen[$id]=true;
                if(!isset($row->posted_data) || !is_string($row->posted_data)){throw new InvalidArgumentException('invalid_stored_payload');}
                // Never instantiate objects from the serialized legacy storage envelope.
                $tzsem_data=TZSEM_Stored_Data::project( $row->posted_data, array( 'apps', 'lock' ) );
                if(!is_array($tzsem_data)){throw new InvalidArgumentException('invalid_stored_payload');}
                if(!isset($tzsem_data['apps'])){continue;}
                if(!is_array($tzsem_data['apps'])){throw new InvalidArgumentException('invalid_stored_payload');}
                foreach($tzsem_data['apps']as$tzsem_app){
                    if(!is_array($tzsem_app)){throw new InvalidArgumentException('invalid_stored_appointment');}
                    if(isset($tzsem_data['lock'])){$tzsem_app['_locked']=true;}
                    // Single-slot admin blocks reserve their selected service/quantity.
                    // Bulk blocks already carry empty field/-1 service identity and
                    // are conservatively expanded across fields by assess().
                    $stored[]=$tzsem_app;
                }
            }
        }
        return $stored;
    }

    /** Non-destructive assessment for an existing booking. Never invokes insert rollback. */
    public function assess_existing_appointment($apps, $booking_id) {
        $id=TZSEM_Scheduling::integer($booking_id,1,PHP_INT_MAX);
        if ($id===null || !is_array($apps) || count($apps)!==1) { throw new InvalidArgumentException('invalid_appointments'); }
        $fields=$this->scheduling_fields();
        $calendar=TZSEM_Calendar::assess($apps,$fields,$this->get_option('date_format','mm/dd/yy'));
        if (!$calendar['ok']) { return $calendar; }
        $baseline=TZSEM_Scheduling::assess($apps,array(),$fields);
        if (!$baseline['ok']) { return $baseline; }
        return TZSEM_Scheduling::assess($apps,$this->stored_appointments($apps,$id),$fields);
    }

    /** Recheck approval against current service identity, calendar rules, siblings and all live reservations. */
    public function assess_status_approval( array $changed, array $occupied, $booking_id ) {
        try {
            if ( ! $changed || ! $occupied || count( $occupied ) > TZSEM_Scheduling::MAX_OCCURRENCES ) { return false; }
            $fields = $this->scheduling_fields();
            $map = TZSEM_Scheduling::configuration( $fields );
            foreach ( $occupied as $app ) {
                $field = $app['field'] ?? null;
                $index = TZSEM_Scheduling::integer( $app['serviceindex'] ?? null, 0 );
                if ( ! is_string( $field ) || null === $index || ! isset( $map[$field]['services'][$index] ) ) { return false; }
                $service = $map[$field]['services'][$index];
                if ( ! isset( $app['sid'] ) || ! is_scalar( $app['sid'] ) || (string) $app['sid'] !== $service['sid'] ) { return false; }
                if ( '' === $service['sid'] && ( $app['service'] ?? null ) !== $service['name'] ) { return false; }
            }
            if ( ! TZSEM_Calendar::assess( $changed, $fields, $this->get_option( 'date_format', 'mm/dd/yy' ) )['ok'] ) { return false; }
            return TZSEM_Scheduling::assess( $occupied, $this->stored_appointments( $occupied, (int) $booking_id ), $fields )['ok'];
        } catch ( Throwable $error ) { return false; }
    }

    private function rollback_failed_capacity_check($is_double_check) {
        global $wpdb;
        $delete_id = TZSEM_Scheduling::integer($is_double_check, 1, PHP_INT_MAX);
        $company_id = $this->capacity_company_id();
        if ($delete_id !== null && $company_id > 0) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id=%d AND formid=%d AND company_id=%d',
                $wpdb->prefix . TZSEM_Tables::BOOKINGS, $delete_id, (int)$this->item, $company_id));
        }
    }

    /** Serialize supported booking checks through the matching database write. */
    public function performAdvancedDoubleBookingVerification($tzsem_local_params, $sequence='_1', $is_double_check=false) {
        global $wpdb;
        $submission = !empty($this->tzsem_capacity_submissions);
        $lock = false;
        $standalone = false;

        if ($this->capacity_company_id() < 1 || $this->tzsem_invalid_selection || !is_array($tzsem_local_params)) {
            $this->rollback_failed_capacity_check($is_double_check);
            if ($submission) { $this->pop_capacity_submission(); }
            return false;
        }
        if (!isset($tzsem_local_params['apps'])) {
            $this->rollback_failed_capacity_check($is_double_check);
            if ($submission) { $this->pop_capacity_submission(); }
            return false;
        }
        if (!is_array($tzsem_local_params['apps'])) {
            $this->rollback_failed_capacity_check($is_double_check);
            if ($submission) { $this->pop_capacity_submission(); }
            return false;
        }
        if (count($tzsem_local_params['apps']) === 0) {
            $this->rollback_failed_capacity_check($is_double_check);
            if ($submission) { $this->pop_capacity_submission(); }
            return false;
        }

        if ($submission) {
            $index = count($this->tzsem_capacity_submissions) - 1;
            $frame = $this->tzsem_capacity_submissions[$index];
            if (empty($frame['has_apps']) || !empty($frame['failed']) || !is_array($frame['lock'])) {
                $this->rollback_failed_capacity_check($is_double_check);
                $this->pop_capacity_submission();
                return false;
            }
            $lock = $frame['lock'];
        } else {
            $lock = TZSEM_Capacity_Lock::acquire($wpdb, (int)$this->item);
            if ($lock === false) {
                $this->rollback_failed_capacity_check($is_double_check);
                return false;
            }
            $standalone = true;
        }

        $ok = false;
        try {
            $fields = $this->scheduling_fields();
            $custom_duration = defined('TZSEM_HOUR_BLOCK_TIMES_PROCESS');
            $baseline = $custom_duration ? array('ok'=>true) :
                TZSEM_Calendar::assess($tzsem_local_params['apps'], $fields, $this->get_option('date_format','mm/dd/yy'));
            if ($baseline['ok']) {
                $baseline = TZSEM_Scheduling::assess($tzsem_local_params['apps'], array(), $fields, $custom_duration);
            }
            if ($baseline['ok']) {
                $skip = TZSEM_Scheduling::integer($is_double_check, 1, PHP_INT_MAX);
                $stored = $this->stored_appointments($tzsem_local_params['apps'], $skip === null ? 0 : $skip);
                $result = TZSEM_Scheduling::assess($tzsem_local_params['apps'], $stored, $fields, $custom_duration);
                $ok = $result['ok'];
            }
        } catch (InvalidArgumentException $error) {
            $ok = false;
        }

        $delete_id = TZSEM_Scheduling::integer($is_double_check, 1, PHP_INT_MAX);
        $company_id = $this->capacity_company_id();
        if (!$ok && $delete_id !== null && $company_id > 0) {
            // Roll back only the row belonging to the verified calendar and its company.
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id=%d AND formid=%d AND company_id=%d',
                $wpdb->prefix . TZSEM_Tables::BOOKINGS, $delete_id, (int)$this->item, $company_id));
        }

        // A normal registered submission keeps the lock until the donor's
        // post-insert action. Direct checks and inherited post-insert checks are
        // read/check operations, so release immediately.
        if ($standalone) {
            TZSEM_Capacity_Lock::release($wpdb, $lock);
        } elseif (!$ok || $delete_id !== null) {
            $this->pop_capacity_submission();
        }
        return $ok;
    }

    /** Read-only batch preview used by the administrator planner; no booking/email/payment writes. */
    public function preview_schedule($field_name, $service_index, $start_date, $start_time, $quantity, $rule) {
        $fields=$this->scheduling_fields();$map=TZSEM_Scheduling::configuration($fields);
        $index=TZSEM_Scheduling::integer($service_index,0);
        if(!is_string($field_name) || !isset($map[$field_name]) || $index===null || !isset($map[$field_name]['services'][$index])){throw new InvalidArgumentException('unknown_service');}
        $service=$map[$field_name]['services'][$index];
        $slot=TZSEM_Scheduling::slot($start_time,$service['duration']);
        $dates=TZSEM_Scheduling::expand_dates($start_date,$rule);$apps=array();
        foreach($dates as$tzsem_date){$apps[]=array('field'=>$field_name,'serviceindex'=>$index,'date'=>$tzsem_date,'slot'=>$slot,
            'quant'=>TZSEM_Scheduling::quantity($quantity,$service['capacity']),'cancelled'=>'');}
        $stored=$this->stored_appointments($apps);
        $result=TZSEM_Calendar::assess($apps,$fields,$this->get_option('date_format','mm/dd/yy'));
        if($result['ok']){$result=TZSEM_Scheduling::assess($apps,$stored,$fields);}
        return array('appointments'=>$apps,'available'=>$result['ok'],'conflicts'=>$result['conflicts'],
            'availability_scope'=>'calendar_rules_occupancy_and_buffers','creates_bookings'=>false);
    }
}

