<?php
/** Disposable last test only: destructive uninstall exact marker family. */
if(!defined('ABSPATH')||'true'!==getenv('TZSEM_TIMED_NOTICE_DISPOSABLE'))exit(1);
global $wpdb;require_once WP_PLUGIN_DIR.'/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-uninstaller.php';
$A='TZSEM_Timed_Notice_Attempt';$c=$A::claim(1,99999998,1,0,2000000000,2000000060,'reminder');if(!is_array($c))exit(1);
update_option('thirdparty_timed_notice_marker','retain',false);
$read=static function($k)use($wpdb){return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',$wpdb->options,$k));};
TZSEM_Uninstaller::uninstall_site(false);if(null===$read($c['key'])||'retain'!==$read('thirdparty_timed_notice_marker'))exit(1);
echo "PASS ordinary uninstall retains opaque marker for reinstallation and unrelated option\n";
TZSEM_Uninstaller::uninstall_site(true);if(null!==$read($c['key'])||'retain'!==$read('thirdparty_timed_notice_marker'))exit(1);
echo "PASS destructive uninstall deletes exact plugin marker family but not unrelated option\n";
