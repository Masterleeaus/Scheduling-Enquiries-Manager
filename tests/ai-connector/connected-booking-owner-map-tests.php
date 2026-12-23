<?php
define('ABSPATH',__DIR__);
$options=array();
function get_option($k,$default=false){global $options;return $options[$k]??$default;}
function check($value,$label){if(!$value){fwrite(STDERR,"FAIL: $label\n");exit(1);}echo "PASS $label\n";}
require_once __DIR__.'/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-connected-booking.php';
check(TZSEM_Connected_Booking::mapping(1)===null&&TZSEM_Connected_Booking::local_write_allowed('1'),'unmapped local form still independent');
$options[TZSEM_Connected_Booking::MAP_PREFIX.'1']=array('local_company_id'=>1,'company_uuid'=>'11111111-1111-4111-8111-111111111111');
check(TZSEM_Connected_Booking::mapping(1)===$options[TZSEM_Connected_Booking::MAP_PREFIX.'1'],'owner mapping is read per form');
check(!TZSEM_Connected_Booking::local_write_allowed(1)&&TZSEM_Connected_Booking::local_write_allowed(2),'no local fallback for connected form or unrelated form impact');
$options[TZSEM_Connected_Booking::MAP_PREFIX.'1']='broken';
check(TZSEM_Connected_Booking::mapping(1)===false&&!TZSEM_Connected_Booking::local_write_allowed(1),'damaged connected mapping does not become local');
check(!TZSEM_Connected_Booking::local_write_allowed(array())&&!TZSEM_Connected_Booking::local_write_allowed(0),'invalid form identifiers refuse');
