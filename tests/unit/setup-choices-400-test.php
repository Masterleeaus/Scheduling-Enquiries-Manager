<?php
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DevelopmentFunctions -- standalone CLI harness: prints plain test text to a terminal, never HTML.
/**
 * Functional and negative checks for issue #400 T3 to T6 (setup choices and smart reply facts).
 *   T3 greeting written at the first customer contact, never replacing one, never invented
 *   T4 optional opening hours: missing until set, never assumed
 *   T5 confirmed enquiry tags in one per-site list
 *   T6 smart reply facts from approved (published) knowledge builder entries only; a draft is blocked without them
 * T1 is in ai-setup-review-test.php and the first T3 to T5 checks are in ai-setup-steps-test.php; this file adds the
 * negative paths those do not cover, and T6. The WordPress paths (public enquiry handler, setup wizard writes, the
 * knowledge builder store) are in tests/runtime/setup-choices-400-wp-tests.php.
 * Pure PHP with WordPress stubs. No database, no network. Run from the repository root:
 *   php tests/unit/setup-choices-400-test.php
 */
require_once __DIR__ . '/wp-stubs.php';
require_once __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-free-services.php';
$tzsem_ai_dir = __DIR__ . '/../../titan-zero-scheduling-enquiries-manager/includes/ai-assist/';
foreach ( array( 'class-tzsem-ai-locale.php', 'class-tzsem-ai-hosted-client.php', 'class-tzsem-ai-smart-reply.php', 'class-tzsem-ai-smart-reply-meter.php', 'class-tzsem-ai-smart-reply-screen.php' ) as $tzsem_file ) {
	require_once $tzsem_ai_dir . $tzsem_file;
}

$GLOBALS['s400_pass'] = 0;
$GLOBALS['s400_fail'] = 0;
function s400_ok( $name, $cond ) {
	if ( $cond ) { $GLOBALS['s400_pass']++; return; }
	$GLOBALS['s400_fail']++;
	echo 'FAIL: ' . $name . "\n";
}

$S  = 'TZSEM_Ai_Setup_Check';
$SR = 'TZSEM_AI_Smart_Reply_Screen';
$GLOBALS['tzsem_test_options'] = array();

/* ---------------- T3: greeting at first contact ---------------- */
s400_ok( 'T3 a name made only of markup gives no greeting', null === $S::first_contact_greeting( '', '<b></b>' ) );
s400_ok( 'T3 a saved greeting of only spaces is replaced at first contact', is_string( $S::first_contact_greeting( "  \t ", 'Sample Co' ) ) );
$long = str_repeat( 'Long Name ', 40 );
$g    = (string) $S::first_contact_greeting( '', $long );
s400_ok( 'T3 the business name in the greeting is capped', strlen( $g ) < strlen( $long ) && strlen( $g ) <= 120 + strlen( 'Hello, thanks for contacting . How can we help you today?' ) );
s400_ok( 'T3 a script in the business name never reaches the greeting', false === stripos( (string) $S::first_contact_greeting( '', 'Acme<script>alert(1)</script>' ), '<script' ) );
$review = $S::review( array( 'business_name' => 'Sample Co', 'services' => array( 'Gutter cleaning' ), 'greeting' => '', 'hours_configured' => true ) );
s400_ok( 'T3 the review offers no greeting to confirm', ! in_array( 'greeting', array_column( $review['suggestions'], 'type' ), true ) );
s400_ok( 'T3 a missing greeting never closes the AI gate', true === $review['gate']['allowed'] );
$plan = $S::plan_apply( array( 'business_name' => 'Sample Co', 'services' => array( 'Gutter cleaning' ), 'greeting' => '', 'hours_configured' => true ), array( 'greeting' ) );
s400_ok( 'T3 a greeting id posted to the review is not applied', array() === $plan['faqs'] && 'not_offered' === ( $plan['skipped']['greeting'] ?? '' ) );

/* ---------------- T4: optional opening hours ---------------- */
$base = array( 'business_name' => 'Sample Co', 'services' => array( 'Gutter cleaning' ), 'greeting' => '', 'connector_available' => false );
foreach ( array( 'absent' => null, 'false' => false, 'zero' => 0, 'empty string' => '' ) as $label => $value ) {
	$st = $base;
	if ( null !== $value ) { $st['hours_configured'] = $value; }
	s400_ok( 'T4 hours count as missing when hours_configured is ' . $label, in_array( 'hours', $S::ai_gate( $st )['missing'], true ) );
}
$hours_item = array_values( array_filter( $S::missing( $base ), static function ( $i ) { return 'hours' === $i['key']; } ) );
s400_ok( 'T4 the hours hint says none are assumed', 1 === count( $hours_item ) && false !== strpos( $hours_item[0]['hint'], 'None are assumed' ) );
$sugs = $S::suggestions( array_merge( $base, array( 'hours_configured' => false ) ) );
s400_ok( 'T4 no suggestion carries hours or times', 0 === preg_match( '/\d|\b(am|pm|monday|open)\b/i', wp_json_encode( array_column( $sugs, 'value' ) ) ) );
$enabled = $S::enable_ai( array_merge( $base, array( 'hours_configured' => false ) ), true, 1700000000 );
s400_ok( 'T4 AI cannot be turned on while hours are missing, even with confirmation', false === $enabled['ok'] && in_array( 'hours', $enabled['missing'], true ) );

/* ---------------- T5: enquiry tags in one per-site list ---------------- */
$GLOBALS['tzsem_test_options'] = array();
$many = array();
for ( $i = 1; $i <= 12; $i++ ) { $many[] = 'Tag ' . $i; }
$tag_s = array( 'type' => 'tags', 'value' => $many, 'source' => 'services' );
$r = $S::store_confirmed_tags( $tag_s, array( 'confirmed' => true, 'value' => $many ) );
s400_ok( 'T5 one confirmation stores at most MAX_TAGS tags', true === $r['ok'] && $S::MAX_TAGS === count( $S::saved_tags() ) );
$GLOBALS['tzsem_test_options'] = array();
$r = $S::store_confirmed_tags( $tag_s, array( 'confirmed' => true, 'value' => array( '<b></b>', '!!!', '   ' ) ) );
s400_ok( 'T5 tags with nothing usable store an empty list', true === $r['ok'] && array() === $S::saved_tags() );
$GLOBALS['tzsem_test_options'] = array();
$r = $S::store_confirmed_tags( $tag_s, array( 'confirmed' => true, 'value' => array( '<b>Gutter</b> Cleaning', array( 'nested' ) ) ) );
s400_ok( 'T5 markup is removed before a tag is made, and a non-text tag is dropped', array( 'gutter-cleaning' ) === $S::saved_tags() );
$GLOBALS['tzsem_test_options'] = array();
$r = $S::store_confirmed_tags( $tag_s, array( 'confirmed' => false, 'value' => array( 'gutter' ) ) );
s400_ok( 'T5 confirmed=false is refused like a missing confirmation', false === ( $r['ok'] ?? true ) && array() === $S::saved_tags() );
$GLOBALS['tzsem_test_options'] = array( $S::TAGS_OPTION => 'not-a-list' );
s400_ok( 'T5 a corrupt stored value reads as no tags', array() === $S::saved_tags() );
$GLOBALS['tzsem_test_options'] = array( $S::TAGS_OPTION => array( 'gutter', '', 7 ) );
s400_ok( 'T5 empty entries are dropped when the list is read', array( 'gutter', '7' ) === $S::saved_tags() );
$GLOBALS['tzsem_test_options'] = array();
$S::store_confirmed_tags( $tag_s, array( 'confirmed' => true, 'value' => array( 'gutter' ) ) );
s400_ok( 'T5 the list is one site option, not one per company', array( $S::TAGS_OPTION ) === array_keys( $GLOBALS['tzsem_test_options'] ) );

/* ---------------- T6: smart reply facts from approved knowledge builder entries ---------------- */
s400_ok( 'T6 the fact source ids are business_name and opening_hours', array( 'business' => 'business_name', 'hours' => 'opening_hours' ) === $SR::FACT_SOURCES );
$none = $SR::facts_from_entries( array() );
s400_ok( 'T6 no entries give two empty facts', array( 'business' => '', 'hours' => '' ) === $none );
$blocked = TZSEM_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $none, 'acknowledge' );
s400_ok( 'T6 a draft with no approved facts is blocked', 'blocked' === $blocked['status'] && 'missing_approved_facts' === $blocked['reason'] && '' === $blocked['body'] );

$biz   = array( 'id' => 'kb-1', 'question' => 'What is your business name?', 'answer' => 'Sparkle Cleaners.', 'sources' => array( 'business_name' ), 'updated' => 100 );
$hours = array( 'id' => 'kb-2', 'question' => 'When are you open?', 'answer' => 'Mon-Fri 8am-5pm', 'sources' => array( 'opening_hours' ), 'updated' => 100 );
$both  = $SR::facts_from_entries( array( $biz, $hours ) );
s400_ok( 'T6 published entries supply the business name and hours', array( 'business' => 'Sparkle Cleaners', 'hours' => 'Mon-Fri 8am-5pm' ) === $both );
$draft = TZSEM_AI_Smart_Reply::build( array( 'name' => 'Sam Lee', 'enquiry' => 'Can you clean my windows?' ), $both, 'acknowledge' );
s400_ok( 'T6 with both facts the local draft is built', 'draft' === $draft['status'] && false !== strpos( $draft['body'], 'Sparkle Cleaners' ) && false !== strpos( $draft['body'], 'Mon-Fri 8am-5pm' ) );
s400_ok( 'T6 the draft does not end the hours with a double full stop', false === strpos( $draft['body'], '..' ) );

$only_biz = $SR::facts_from_entries( array( $biz ) );
s400_ok( 'T6 business name alone leaves hours empty', 'Sparkle Cleaners' === $only_biz['business'] && '' === $only_biz['hours'] );
s400_ok( 'T6 a draft with hours missing is blocked', 'blocked' === TZSEM_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $only_biz, 'acknowledge' )['status'] );
$only_hours = $SR::facts_from_entries( array( $hours ) );
s400_ok( 'T6 a draft with the business name missing is blocked', 'blocked' === TZSEM_AI_Smart_Reply::build( array( 'name' => 'Sam', 'enquiry' => 'Hi' ), $only_hours, 'acknowledge' )['status'] );

$draft_entry = array_merge( $hours, array( 'status' => 'draft' ) );
s400_ok( 'T6 an entry that is not published never supplies a fact', '' === $SR::facts_from_entries( array( $biz, $draft_entry ) )['hours'] );
$archived = array_merge( $biz, array( 'status' => 'archived' ) );
s400_ok( 'T6 an archived entry never supplies a fact', '' === $SR::facts_from_entries( array( $archived ) )['business'] );
$other_source = array_merge( $hours, array( 'sources' => array( 'service_area', 'opening-hours', 'OPENING_HOURS' ) ) );
s400_ok( 'T6 an entry without the exact source id supplies nothing', array( 'business' => '', 'hours' => '' ) === $SR::facts_from_entries( array( $other_source ) ) );
$bad_shapes = array( 'text', null, array(), array( 'answer' => 'x', 'sources' => 'business_name' ), array( 'sources' => array( 'business_name' ) ), array( 'answer' => '<b></b>', 'sources' => array( 'business_name' ) ) );
s400_ok( 'T6 malformed or empty entries are ignored', array( 'business' => '', 'hours' => '' ) === $SR::facts_from_entries( $bad_shapes ) );

$older = array_merge( $hours, array( 'answer' => 'Mon-Sat 7am-6pm', 'updated' => 50 ) );
$newer = array_merge( $hours, array( 'answer' => 'Tue-Sun 9am-4pm', 'updated' => 200 ) );
s400_ok( 'T6 the most recently updated entry wins', 'Tue-Sun 9am-4pm' === $SR::facts_from_entries( array( $older, $newer, $hours ) )['hours'] );
$dual = array( 'answer' => 'Sparkle Cleaners', 'sources' => array( 'business_name', 'opening_hours' ), 'updated' => 1 );
s400_ok( 'T6 one entry can supply both facts only when it cites both ids', array( 'business' => 'Sparkle Cleaners', 'hours' => 'Sparkle Cleaners' ) === $SR::facts_from_entries( array( $dual ) ) );

$markup = array( 'answer' => "<script>alert(1)</script>Sparkle\x07  <b>Cleaners</b>", 'sources' => array( 'business_name' ), 'updated' => 1 );
$clean  = $SR::facts_from_entries( array( $markup ) )['business'];
s400_ok( 'T6 markup and control bytes are removed from a fact', false === strpos( $clean, '<' ) && false === strpos( $clean, "\x07" ) && false !== strpos( $clean, 'Cleaners' ) );
$huge = array( 'answer' => str_repeat( 'a', 5000 ), 'sources' => array( 'opening_hours' ), 'updated' => 1 );
s400_ok( 'T6 a long answer is capped', $SR::MAX_FACT_CHARS === strlen( $SR::facts_from_entries( array( $huge ) )['hours'] ) );

// The send core refuses a send while a fact is missing, before anything is queued.
$queued = array();
$queue  = function ( $email, $body ) use ( &$queued ) { $queued[] = $email; return 'ref'; };
$fetch  = function ( $company, $id ) { return array( 'id' => $id, 'company_id' => $company, 'name' => 'Sam', 'email' => 'sam@example.test', 'enquiry' => 'Hi' ); };
$caps   = array( 'tz_sem_access' => true );
$res    = $SR::send_for( $caps, true, 1, 5, 'Hello Sam, thanks.', $only_biz, $fetch, $queue );
s400_ok( 'T6 send is blocked while the hours fact is missing, nothing queued', 'blocked' === $res['status'] && array() === $queued );
$res    = $SR::send_for( $caps, true, 1, 5, "Hello Sam,\n\nThank you for contacting Sparkle Cleaners.", $both, $fetch, $queue );
s400_ok( 'T6 send is queued once both facts are approved', 'queued' === $res['status'] && array( 'sam@example.test' ) === $queued );

// The profile and the setup hours setting are not read: facts_for() reads only knowledge builder entries.
$src = (string) file_get_contents( $tzsem_ai_dir . 'class-tzsem-ai-smart-reply-screen.php' );
$fn  = substr( $src, (int) strpos( $src, 'public static function facts_for(' ) );
$fn  = substr( $fn, 0, (int) strpos( $fn, 'public static function facts_from_entries(' ) );
s400_ok( 'T6 facts_for reads the knowledge builder, not the profile or the hours setting', false !== strpos( $fn, 'TZSEM_Ai_Knowledge_Builder::published' ) && false === strpos( $fn, 'tz_sem_business_profile' ) && false === strpos( $fn, 'tz_sem_ai_opening_hours' ) );
s400_ok( 'T6 facts_for with no company gives two empty facts', array( 'business' => '', 'hours' => '' ) === $SR::facts_for( 0 ) );

echo 'Passed: ' . $GLOBALS['s400_pass'] . "\n";
echo 'Failed: ' . $GLOBALS['s400_fail'] . "\n";
exit( 0 === $GLOBALS['s400_fail'] ? 0 : 1 );
