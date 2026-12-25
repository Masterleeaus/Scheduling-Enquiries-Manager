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

// In-memory options and scoped form row. No WordPress database or transport.
define('ARRAY_A','ARRAY_A');
require_once __DIR__.'/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-tables.php';
function maybe_unserialize($value){return unserialize($value);}
class Reviewed_Form_Fixture {
 public $options='wp_options';public $prefix='wp_';public $last_error=''; public $row;public $map;public $queries=[];
 function prepare($query,...$args){return array($query,$args);}
 function get_var($query){return serialize($this->map);}
 function get_row($query,$format){$this->queries[]=$query;return $query[1][1]===7&&$query[1][2]===1?$this->row:null;}
}
$fixture=new Reviewed_Form_Fixture();
$structure=array(array(array('ftype'=>'fapp','name'=>'fieldname1','services'=>array(array('idx'=>'service-a','duration'=>60,'capacity'=>1))),array('ftype'=>'ftext','name'=>'fieldname2')));
$row=array('form_structure'=>json_encode($structure),'cu_user_email_field'=>'email');
$mapping=array('local_company_id'=>1,'field'=>'fieldname1','services'=>array('service-a'=>'33333333-3333-4333-8333-333333333333'),'form_revision'=>TZSEM_Connected_Booking::form_revision($row));
$fixture->row=$row;$fixture->map=$mapping;
$durations=null;check(TZSEM_Connected_Booking::validated_mapping($fixture,7,$durations)===$mapping&&$durations===array('service-a'=>60),'exact reviewed map unchanged with separate duration');
check(strpos($fixture->queries[0][0],'company_id=%d')!==false,'form lookup company scoped');
$fixture->row['cu_user_email_field']='changed';check(TZSEM_Connected_Booking::validated_mapping($fixture,7,$durations)===false&&$durations===null,'changed revision denies');
$fixture->row=null;check(TZSEM_Connected_Booking::validated_mapping($fixture,7,$durations)===false,'missing scoped row denies');
$bad=$mapping;$bad['field']='wrong';check(TZSEM_Connected_Booking::reviewed_durations($row,$bad)===false,'wrong field denies');
$bad=$mapping;$bad['services']['unused']='44444444-4444-4444-8444-444444444444';check(TZSEM_Connected_Booking::reviewed_durations($row,$bad)===false,'unreviewed local service denies');
foreach(array('fapp','ffile') as $fieldType){$modified=$structure;$modified[0][]=array('ftype'=>$fieldType,'name'=>'extra');$badRow=$row;$badRow['form_structure']=json_encode($modified);check(TZSEM_Connected_Booking::reviewed_durations($badRow,$mapping)===false,'unsupported extra field denies');}
// A legacy explicit operator mapping can omit revision but must still read the exact current form.
$legacy=$mapping;unset($legacy['form_revision']);define(TZSEM_Connected_Booking::FORMS,array(7=>$legacy));$fixture->row=$row;
check(TZSEM_Connected_Booking::validated_mapping($fixture,7,$durations)===$legacy&&$durations===array('service-a'=>60),'explicit legacy map with exact scoped row preserves raw map');
$fixture->row=null;check(TZSEM_Connected_Booking::validated_mapping($fixture,7,$durations)===false,'legacy no scoped form unavailable');
echo "CONNECTED_BOOKING_REVIEWED_DURATION_TESTS_OK\n";
