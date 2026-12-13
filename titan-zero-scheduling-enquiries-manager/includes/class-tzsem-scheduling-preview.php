<?php

/** Read-only administrator recurrence/occupancy planner. GPL-2.0-only. */
if(!defined('ABSPATH')){exit;}
require_once __DIR__ . '/../includes/class-tzsem-request-scalar.php';
final class TZSEM_Scheduling_Preview {
    public static function register(){add_action('admin_menu',array(__CLASS__,'menu'),20);add_action('admin_init',array(__CLASS__,'hidden_title'));}
    /** The page is registered under parent '', so WordPress cannot find its title; supply it through the global $title. */
    public static function hidden_title(){
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing value.
        if(!isset($_GET['page']) || 'tzsem-scheduling-preview'!==sanitize_key(wp_unslash($_GET['page']))){return;}
        global $title;
        $title=__('Scheduling Preview','titan-zero-scheduling-enquiries-manager');
    }
    public static function menu(){
        add_submenu_page('',__('Scheduling Preview','titan-zero-scheduling-enquiries-manager'),__('Scheduling Preview','titan-zero-scheduling-enquiries-manager'),
            'tz_sem_access','tzsem-scheduling-preview',array(__CLASS__,'page'));
    }
    private static function text($post,$tzsem_key,$default=''){
        if(!isset($post[$tzsem_key])){return $default;}
        if(!is_string($post[$tzsem_key]) || strlen($post[$tzsem_key])>8192){throw new InvalidArgumentException('invalid_input');}
        return sanitize_text_field(wp_unslash($post[$tzsem_key]));
    }
    public static function request($engine,$post){
        if(!current_user_can('tz_sem_access')){throw new InvalidArgumentException('permission_denied');}
        if(!is_array($post) || !wp_verify_nonce(self::text($post,'tz_sem_nonce'),'tzsem_schedule_preview')){throw new InvalidArgumentException('invalid_nonce');}
        $tzsem_local_form=TZSEM_Scheduling::integer(self::text($post,'form_id'),1,PHP_INT_MAX);
        $index=TZSEM_Scheduling::integer(self::text($post,'service_index'),0);
        $quantity=TZSEM_Scheduling::integer(self::text($post,'quantity'),1);
        $tzsem_local_count=TZSEM_Scheduling::integer(self::text($post,'count'),1,366);
        $interval=TZSEM_Scheduling::integer(self::text($post,'interval'),1,52);
        $field=self::text($post,'field_name');
        if($tzsem_local_form===null || $index===null || $quantity===null || $tzsem_local_count===null || $interval===null || !preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/D',$field)){throw new InvalidArgumentException('invalid_input');}
        // A WordPress capability alone does not grant access to another company's occupancy.
        if(!class_exists('TZSEM_Scoped_Store') || TZSEM_Scoped_Store::company_id() < 1 ||
            TZSEM_Scoped_Store::company_for_form($tzsem_local_form) !== TZSEM_Scoped_Store::company_id()) {
            throw new InvalidArgumentException('permission_denied');
        }
        $excluded=self::text($post,'exclude_dates');
        $rule=array('frequency'=>self::text($post,'frequency'),'count'=>$tzsem_local_count,'interval'=>$interval,
            'month_policy'=>self::text($post,'month_policy'),'exclude_dates'=>$excluded===''?array():preg_split('/[\s,;]+/',$excluded));
        $tzsem_date=self::text($post,'start_date');$time=self::text($post,'start_time');
        // Validate bounded recurrence before any database read.
        TZSEM_Scheduling::expand_dates($tzsem_date,$rule);TZSEM_Scheduling::slot($time,1);
        $original=$engine->getId();
        try{$engine->setId($tzsem_local_form);return $engine->preview_schedule($field,$index,$tzsem_date,$time,$quantity,$rule);}
        finally{$engine->setId($original);}
    }
    private static function input($name,$tzsem_label,$tzsem_value,$type='text',$min=null,$max=null){
        echo '<tr><th scope="row"><label for="tzsem-'.esc_attr($name).'">'.esc_html($tzsem_label).'</label></th><td><input class="regular-text" id="tzsem-'.esc_attr($name).'" name="'.esc_attr($name).'" type="'.esc_attr($type).'" value="'.esc_attr($tzsem_value).'"';
        if($min!==null){echo ' min="'.esc_attr($min).'"';}if($max!==null){echo ' max="'.esc_attr($max).'"';}
        echo ' required></td></tr>';
    }
    public static function page(){
        if(!current_user_can('tz_sem_access')){wp_die(esc_html__('You cannot access this preview.','titan-zero-scheduling-enquiries-manager'),'',array('response'=>403));return;}
        TZSEM_Admin_Menu::render_settings_tabs('preview');
        global $tzsem_plugin;
        if(!($tzsem_plugin instanceof TZSEM_Scheduling_Plugin)){wp_die(esc_html__('Scheduling engine is unavailable.','titan-zero-scheduling-enquiries-manager'));return;}
        $values=array('form_id'=>'1','field_name'=>'fieldname1','service_index'=>'0','start_date'=>current_time('Y-m-d'),'start_time'=>'09:00',
            'quantity'=>'1','frequency'=>'weekly','count'=>'4','interval'=>'1','month_policy'=>'skip','exclude_dates'=>'');
        $result=null;$error='';
        if(isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD']==='POST'){
            try{
                // The dedicated nonce is verified before any posted value is read; request() repeats the check and the capability test.
                if(!isset($_POST['tz_sem_nonce']) || !is_string($_POST['tz_sem_nonce']) || !wp_verify_nonce(tzsem_request_text( 'post', 'tz_sem_nonce' ),'tzsem_schedule_preview')){throw new InvalidArgumentException('invalid_nonce');}
                $result=self::request($tzsem_plugin,$_POST);
                foreach($values as$tzsem_key=>$default){$values[$tzsem_key]=self::text($_POST,$tzsem_key,$default);}
            }catch(InvalidArgumentException $exception){$error=__('The preview could not run. Check your inputs, refresh the page, or inspect the stored booking data.','titan-zero-scheduling-enquiries-manager');}
        }
        echo '<div class="wrap"><h1>'.esc_html__('Scheduling Preview','titan-zero-scheduling-enquiries-manager').'</h1>';
        echo '<p>'.esc_html__('Preview daily, weekly or monthly visits against calendar rules, recorded occupancy, capacity and service buffers. This does not create bookings, send messages or take payments.','titan-zero-scheduling-enquiries-manager').'</p>';
        echo '<div class="notice notice-info inline"><p>'.esc_html__('A clear result is not a reservation. Opening hours, blackouts, lead times, timezone conversion and simultaneous booking requests require their own checks. Times use the existing site wall-clock convention.','titan-zero-scheduling-enquiries-manager').'</p></div>';
        if($error!==''){echo '<div class="notice notice-error inline"><p>'.esc_html($error).'</p></div>';}
        echo '<form method="post">';wp_nonce_field('tzsem_schedule_preview','tz_sem_nonce');
        echo '<table class="form-table"><tbody>';
        self::input('form_id',__('Booking form ID','titan-zero-scheduling-enquiries-manager'),$values['form_id'],'number',1);
        self::input('field_name',__('Appointment field name','titan-zero-scheduling-enquiries-manager'),$values['field_name']);
        self::input('service_index',__('Service index (first service is 0)','titan-zero-scheduling-enquiries-manager'),$values['service_index'],'number',0);
        self::input('start_date',__('First date','titan-zero-scheduling-enquiries-manager'),$values['start_date'],'date');
        self::input('start_time',__('Start time','titan-zero-scheduling-enquiries-manager'),$values['start_time'],'time');
        self::input('quantity',__('Quantity','titan-zero-scheduling-enquiries-manager'),$values['quantity'],'number',1,1000000);
        self::input('count',__('Occurrences before exclusions','titan-zero-scheduling-enquiries-manager'),$values['count'],'number',1,366);
        self::input('interval',__('Repeat every N periods','titan-zero-scheduling-enquiries-manager'),$values['interval'],'number',1,52);
        $selects=array('frequency'=>array(__('Frequency','titan-zero-scheduling-enquiries-manager'),array('daily'=>__('Daily','titan-zero-scheduling-enquiries-manager'),'weekly'=>__('Weekly','titan-zero-scheduling-enquiries-manager'),'monthly'=>__('Monthly','titan-zero-scheduling-enquiries-manager'))),
            'month_policy'=>array(__('Short-month handling','titan-zero-scheduling-enquiries-manager'),array('skip'=>__('Skip months without that day','titan-zero-scheduling-enquiries-manager'),'last_day'=>__('Use the last day, keeping the original anchor','titan-zero-scheduling-enquiries-manager'))));
        foreach($selects as$name=>$tzsem_options){echo '<tr><th><label for="tzsem-'.esc_attr($name).'">'.esc_html($tzsem_options[0]).'</label></th><td><select id="tzsem-'.esc_attr($name).'" name="'.esc_attr($name).'">';
            foreach($tzsem_options[1]as$tzsem_key=>$tzsem_label){echo '<option value="'.esc_attr($tzsem_key).'"'.selected($values[$name],$tzsem_key,false).'>'.esc_html($tzsem_label).'</option>';}echo '</select></td></tr>';}
        echo '<tr><th><label for="tzsem-exclusions">'.esc_html__('Excluded dates','titan-zero-scheduling-enquiries-manager').'</label></th><td><textarea id="tzsem-exclusions" name="exclude_dates" class="large-text" rows="3">'.esc_textarea($values['exclude_dates']).'</textarea><p class="description">'.esc_html__('Optional ISO dates (YYYY-MM-DD), separated by commas or spaces. Excluded dates do not add extra visits at the end.','titan-zero-scheduling-enquiries-manager').'</p></td></tr></tbody></table>';
        submit_button(__('Preview only — do not create bookings','titan-zero-scheduling-enquiries-manager'));echo '</form>';
        if(is_array($result)){
            echo '<h2>'.esc_html__('Preview result','titan-zero-scheduling-enquiries-manager').'</h2><p>'.esc_html($result['available']?__('Calendar and recorded occupancy checks pass for this batch; nothing is reserved.','titan-zero-scheduling-enquiries-manager'):__('Conflicts or data problems require attention.','titan-zero-scheduling-enquiries-manager')).'</p>';
            $conflicts=array();$global=false;foreach($result['conflicts']as$conflict){if(isset($conflict['index'])){$conflicts[$conflict['index']]=true;}else{$global=true;}}
            echo '<table class="widefat striped"><thead><tr><th>'.esc_html__('Date','titan-zero-scheduling-enquiries-manager').'</th><th>'.esc_html__('Window','titan-zero-scheduling-enquiries-manager').'</th><th>'.esc_html__('Quantity','titan-zero-scheduling-enquiries-manager').'</th><th>'.esc_html__('Calendar and occupancy','titan-zero-scheduling-enquiries-manager').'</th></tr></thead><tbody>';
            foreach($result['appointments']as$index=>$appointment){echo '<tr><td>'.esc_html($appointment['date']).'</td><td>'.esc_html($appointment['slot']).'</td><td>'.esc_html($appointment['quant']).'</td><td>'.esc_html($global||isset($conflicts[$index])?__('Needs attention','titan-zero-scheduling-enquiries-manager'):__('Clear — not reserved','titan-zero-scheduling-enquiries-manager')).'</td></tr>';}
            echo '</tbody></table><details><summary>'.esc_html__('Structured preview (no customer details)','titan-zero-scheduling-enquiries-manager').'</summary><textarea class="large-text code" rows="12" readonly aria-label="'.esc_attr__('Structured schedule preview','titan-zero-scheduling-enquiries-manager').'">'.esc_textarea(wp_json_encode($result,JSON_PRETTY_PRINT)).'</textarea></details>';
        }
        echo '</div>';
    }
}

