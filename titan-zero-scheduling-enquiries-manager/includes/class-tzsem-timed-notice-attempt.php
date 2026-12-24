<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Local delivery ownership uses exact fresh MySQL bytes, not cached options.
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** One local, opaque mail-attempt marker per booking appointment window. No email, payload or remote call. */
final class TZSEM_Timed_Notice_Attempt {
    const PREFIX = 'tzsem_timed_notice_attempt_v1_';

    public static function register() { add_action( 'tzsem_item_deleted', array( __CLASS__, 'forget_deleted_booking' ), 10, 1 ); }

    private static function key( $company,$booking,$form,$index,$start,$end,$type ) {
        if ( ! is_int($company) || $company<1 || ! is_int($booking) || $booking<1 || ! is_int($form) || $form<1 || ! is_int($index) || $index<0 ||
             ! is_int($start) || ! is_int($end) || $start<1 || $end<=$start || ! in_array($type,array('reminder','followup'),true) ) { return ''; }
        return self::PREFIX . $booking . '_' . $company . '_' . hash('sha256',$company.':'.$booking.':'.$form.':'.$index.':'.$start.':'.$end.':'.$type);
    }
    private static function valid( $claim ) {
        return is_array($claim) && is_string($claim['key']??null) && preg_match('/^'.self::PREFIX.'[1-9][0-9]*_[1-9][0-9]*_[a-f0-9]{64}$/D',$claim['key']) &&
            is_string($claim['raw']??null) && preg_match('/^pending:[a-f0-9]{32}$/D',$claim['raw']);
    }
    private static function flush( $key ) { wp_cache_delete($key,'options');wp_cache_delete('notoptions','options'); }

    /** True insert-once; a lost acknowledgement never allows handoff. */
    public static function claim( $company,$booking,$form,$index,$start,$end,$type ) {
        global $wpdb;$key=self::key($company,$booking,$form,$index,$start,$end,$type);
        if ( ''===$key || ! is_object($wpdb) ) { return false; }
        try {
            $raw='pending:'.bin2hex(random_bytes(16));
            $n=$wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (option_name,option_value,autoload) VALUES (%s,%s,%s)',$wpdb->options,$key,$raw,'no'));
            if ( 1!==$n || ! empty($wpdb->last_error) ) { return false; }
            self::flush($key);return array('key'=>$key,'raw'=>$raw);
        } catch ( Throwable $ignored ) { return false; }
    }
    public static function owned( $claim ) {
        global $wpdb;
        if ( ! self::valid($claim) ) { return false; }
        try {
            $raw=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s LIMIT 1',$wpdb->options,$claim['key']));
            return empty($wpdb->last_error)&&$raw===$claim['raw'];
        } catch ( Throwable $ignored ) { return false; }
    }
    /** Clear only when we know transport was never accepted, or never called. */
    public static function rejected( $claim ) {
        global $wpdb;
        if ( ! self::valid($claim) ) { return false; }
        try {
            $n=$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name=%s AND BINARY option_value=BINARY %s',$wpdb->options,$claim['key'],$claim['raw']));
            if(1!==$n||!empty($wpdb->last_error)){return false;}self::flush($claim['key']);return true;
        }catch(Throwable $ignored){return false;}
    }
    /** A known accepted handoff becomes immutable; unconfirmed update leaves a pending blocker. */
    public static function accepted( $claim ) {
        global $wpdb;
        if ( ! self::valid($claim) ) { return false; }
        try {
            $n=$wpdb->query($wpdb->prepare('UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s',$wpdb->options,'accepted:'.substr($claim['raw'],8),$claim['key'],$claim['raw']));
            if(1!==$n||!empty($wpdb->last_error)){return false;}self::flush($claim['key']);return true;
        }catch(Throwable $ignored){return false;}
    }
    /** Remove exact owned markers only after a real booking deletion. Booking IDs are site-table unique. */
    public static function forget_deleted_booking( $booking ) {
        global $wpdb;
        if ( ! is_int($booking) || $booking<1 || ! is_object($wpdb) ) { return false; }
        try {
            $exists=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d LIMIT 1',$wpdb->prefix.TZSEM_Tables::BOOKINGS,$booking));
            if ( ! empty($wpdb->last_error) || null!==$exists ) { return false; }
            $prefix=self::PREFIX.$booking.'_';
            // Inspect exact bounded-format names; no blanket prefix deletion of unrelated options.
            $keys=$wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s',$wpdb->options,$wpdb->esc_like($prefix).'%'));
            if(!is_array($keys)||!empty($wpdb->last_error)){return false;}
            $ok=true;
            foreach($keys as $key){
                if(!is_string($key)||!preg_match('/^'.$prefix.'[1-9][0-9]*_[a-f0-9]{64}$/D',$key)){continue;}
                $n=$wpdb->delete($wpdb->options,array('option_name'=>$key),array('%s'));
                if(false===$n||!empty($wpdb->last_error)){$ok=false;}else{self::flush($key);}
            }
            return $ok;
        }catch(Throwable $ignored){return false;}
    }
}
