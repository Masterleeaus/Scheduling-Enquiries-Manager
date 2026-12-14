<?php
/**
 * WordPress runtime checks for the smart reply owner screen (issue #402).
 * Disposable test site only: wp --allow-root eval-file smart-reply-screen-wp-tests.php (not shipped in the plugin).
 * Uses the real enquiry table, the real company-scoped usage option and the real page renderer. No hosted service is called,
 * and no mail is sent: the reply is only queued in the outbox.
 */
$GLOBALS['srw_pass'] = 0; $GLOBALS['srw_fail'] = 0;
function srw_check( $name, $ok, $detail = '' ) {
    if ( $ok ) { $GLOBALS['srw_pass']++; } else { $GLOBALS['srw_fail']++; }
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( '' !== $detail ? ' -- ' . $detail : '' ) . "\n";
}

global $wpdb;
$company = (int) TZSEM_Scoped_Store::company_id();
$other   = $company + 1000;
srw_check( 'company resolves for the test site', $company > 0, 'company=' . $company );
$tag = substr( md5( uniqid( '', true ) ), 0, 8 );

// Approved facts for this company, so drafts and sends are not blocked by missing facts. Since #400 T6 they come only
// from published knowledge builder entries (sources business_name and opening_hours); the site's own entries are kept
// aside and put back at the end.
if ( ! class_exists( 'TZSEM_Ai_Knowledge_Builder' ) ) {
    require_once WP_PLUGIN_DIR . '/titan-zero-scheduling-enquiries-manager/includes/class-tzsem-ai-knowledge-builder.php';
}
wp_set_current_user( 1 );
$srw_kb_orig = get_option( TZSEM_Ai_Knowledge_Builder::OPTION, null );
$srw_facts   = array(
    array( 'id' => 'business_name', 'text' => 'Sparkle ' . $tag, 'approved' => true ),
    array( 'id' => 'opening_hours', 'text' => 'Mon-Fri 8am-5pm', 'approved' => true ),
);
$srw_kb_ok = true;
foreach ( array( array( 'What is the name of your business?', 'Sparkle ' . $tag, 'business_name' ), array( 'What are your opening hours?', 'Mon-Fri 8am-5pm', 'opening_hours' ) ) as $srw_e ) {
    $srw_saved = TZSEM_Ai_Knowledge_Builder::save_draft( $company, null, $srw_e[0], $srw_e[1], array( $srw_e[2] ), time(), 1 );
    $srw_pub   = ! empty( $srw_saved['ok'] ) ? TZSEM_Ai_Knowledge_Builder::publish( $company, $srw_saved['id'], $srw_facts, time(), 1 ) : array();
    if ( empty( $srw_pub['ok'] ) ) { $srw_kb_ok = false; }
}
srw_check( 'facts: business name and opening hours published as knowledge entries', $srw_kb_ok );

$own_id = TZSEM_Lead_Intake::receive( array( 'company_id' => $company, 'name' => 'Owner ' . $tag, 'email' => 'owner-' . $tag . '@example.test', 'enquiry' => 'Own enquiry ' . $tag ) );
$oth_id = TZSEM_Lead_Intake::receive( array( 'company_id' => $other, 'name' => 'Other ' . $tag, 'email' => 'other-' . $tag . '@example.test', 'enquiry' => 'Other enquiry ' . $tag ) );
srw_check( 'test enquiries stored for both companies', $own_id > 0 && $oth_id > 0, 'own=' . $own_id . ' other=' . $oth_id );

// ---- Tenant isolation on the real table ----
$own = TZSEM_AI_Smart_Reply_Screen::find_enquiry( $company, $own_id );
srw_check( 'read: own company reads its enquiry', is_array( $own ) && 'Owner ' . $tag === $own['name'] );
srw_check( 'read: other company id reads as not found', null === TZSEM_AI_Smart_Reply_Screen::find_enquiry( $company, $oth_id ) );
srw_check( 'read: own id under other company reads as not found', null === TZSEM_AI_Smart_Reply_Screen::find_enquiry( $other, $own_id ) );

$queued = array();
$queue  = function ( $email, $body ) use ( &$queued ) { $queued[] = $email; return 'queued'; };
$facts  = TZSEM_AI_Smart_Reply_Screen::facts_for( $company );
$caps   = array( 'tz_sem_access' => true );
$res    = TZSEM_AI_Smart_Reply_Screen::send_for( $caps, true, $company, $oth_id, 'Hello there.', $facts, array( 'TZSEM_AI_Smart_Reply_Screen', 'fetch_enquiry' ), $queue );
srw_check( 'send: other company enquiry is not found, nothing queued', 'not_found' === $res['status'] && array() === $queued );

// ---- Real send path: queued through the outbox, company-scoped ----
$body = "Hello Owner,\n\nThank you for contacting Sparkle " . $tag . ". We have your enquiry and will reply shortly.\n\nOur hours: Mon-Fri 8am-5pm.";
$res  = TZSEM_AI_Smart_Reply_Screen::send_for( $caps, true, $company, $own_id, $body, $facts, array( 'TZSEM_AI_Smart_Reply_Screen', 'fetch_enquiry' ),
    function ( $email, $text ) { return (string) TZSEM_Outbox::queue( 'email', $email, $text, 0, 'smart_reply' ); } );
srw_check( 'send: own enquiry queued through the outbox', 'queued' === $res['status'] && '' !== ( $res['ref'] ?? '' ), json_encode( $res ) );
$rows = TZSEM_Addon_Records::list_kind( TZSEM_Outbox::ADDON, TZSEM_Outbox::KIND_MESSAGE, 500 );
$found = false;
foreach ( $rows as $row ) {
    if ( ( $row['payload']['to'] ?? '' ) === 'owner-' . $tag . '@example.test' && ( $row['payload']['source'] ?? '' ) === 'smart_reply' ) { $found = true; }
}
srw_check( 'send: queued record exists with the stored address and source', $found );

// ---- Metering on the real company-scoped option ----
$store = new TZSEM_AI_Smart_Reply_Option_Usage_Store();
$period = '2099-01';
TZSEM_Scoped_Store::delete( TZSEM_AI_Smart_Reply_Meter::USAGE_KEY, $company );
srw_check( 'meter: first unit taken', true === $store->reserve( $company, $period, 2 ) );
srw_check( 'meter: second unit taken', true === $store->reserve( $company, $period, 2 ) );
srw_check( 'meter: third unit refused at the limit', false === $store->reserve( $company, $period, 2 ) && 2 === $store->used( $company, $period ) );
srw_check( 'meter: other company not affected', 0 === $store->used( $other, $period ) );
$store->release( $company, $period );
srw_check( 'meter: release gives one unit back', 1 === $store->used( $company, $period ) );
TZSEM_Scoped_Store::delete( TZSEM_AI_Smart_Reply_Meter::USAGE_KEY, $company );

// ---- Page output: the other company's enquiry is never shown ----
wp_set_current_user( 1 );
$_GET['enquiry'] = (string) $oth_id;
ob_start();
TZSEM_AI_Smart_Reply_Screen::render_page();
$html = (string) ob_get_clean();
srw_check( 'page: other company enquiry shows not found', false !== strpos( $html, 'Enquiry not found.' ) && false === strpos( $html, 'Other ' . $tag ) );
$_GET['enquiry'] = (string) $own_id;
ob_start();
TZSEM_AI_Smart_Reply_Screen::render_page();
$html = (string) ob_get_clean();
srw_check( 'page: own enquiry shows a draft with a send form and the nonce field', false !== strpos( $html, 'name="confirm_send"' ) && false !== strpos( $html, 'name="tzsem_smart_reply_nonce"' ) );
srw_check( 'page: draft text includes the approved business name', false !== strpos( $html, 'Sparkle ' . $tag ) );
unset( $_GET['enquiry'] );

// The send action is registered for admin-post, and nothing schedules a send.
srw_check( 'hooks: send action is registered for admin-post only', false !== has_action( 'admin_post_' . TZSEM_AI_Smart_Reply_Screen::SEND_ACTION ) );
srw_check( 'hooks: no cron hook sends smart replies', ! wp_next_scheduled( 'tzsem_smart_reply_auto_send' ) );

if ( null === $srw_kb_orig ) {
    delete_option( TZSEM_Ai_Knowledge_Builder::OPTION );
} else {
    update_option( TZSEM_Ai_Knowledge_Builder::OPTION, $srw_kb_orig, false );
}

echo 'Summary: ' . $GLOBALS['srw_pass'] . ' passed, ' . $GLOBALS['srw_fail'] . " failed\n";
