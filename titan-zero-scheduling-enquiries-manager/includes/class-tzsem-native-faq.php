<?php
/**
 * Native FAQ search setup. One company, one hosted connector, no provider credentials.
 * Index building is an explicit, bounded administrator POST. Reading this page is local.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-local-business.php';
require_once __DIR__ . '/class-tzsem-scoped-store.php';
require_once __DIR__ . '/class-tzsem-tenant-storage.php';
require_once __DIR__ . '/class-tzsem-faq-authoritative-storage.php';
require_once __DIR__ . '/class-tzsem-knowledge-store.php';
require_once __DIR__ . '/class-tzsem-business-facts.php';
require_once __DIR__ . '/class-tzsem-answer-cache.php';
require_once __DIR__ . '/class-tzsem-intent-engine.php';
require_once __DIR__ . '/class-tzsem-embedding-provider.php';
require_once __DIR__ . '/class-tzsem-faq-search.php';

final class TZSEM_Native_FAQ {
    const PAGE = 'tzsem-native-faq';
    const ACTION = 'tzsem_native_faq_setup';
    const CONSENT = 'tz_sem_faq_embedding_consent';
    const INDEX_BATCH = 2;

    public static function register() {
        add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 13 );
        add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
    }

    public static function search() {
        $company = (int) TZSEM_Local_Business::id();
        $storage = new TZSEM_Scoped_Storage();
        return new TZSEM_FAQ_Search( new TZSEM_Knowledge_Store( new TZSEM_FAQ_Authoritative_Storage(), $company ), new TZSEM_Business_Facts( $storage, $company ), new TZSEM_Answer_Cache(), $storage );
    }

    private static function can_manage() {
        return current_user_can( 'manage_options' ) && current_user_can( 'tz_sem_access' );
    }

    public static function consent() {
        return true === TZSEM_Scoped_Store::get( self::CONSENT, false, (int) TZSEM_Local_Business::id() );
    }

    private static function connected() {
        if ( ! class_exists( 'TZSEM_AI_Connector' ) || ! class_exists( 'TZSEM_AI_Pairing' ) || ! class_exists( 'TZSEM_Central_Tenant' ) ) { return false; }
        $s = TZSEM_AI_Connector::status();
        if ( empty( $s['enabled'] ) || empty( $s['consent'] ) || ! in_array( 'faq.read', $s['scopes'] ?? array(), true ) ) { return false; }
        $pair = TZSEM_Central_Tenant::resolve( TZSEM_AI_Pairing::current_site_id(), TZSEM_Central_Tenant::OPERATION_HOSTED );
        return ! empty( $pair['ok'] );
    }

    public static function add_page() {
        add_submenu_page( 'tzsem', __( 'FAQ search', 'titan-zero-scheduling-enquiries-manager' ), __( 'FAQ search', 'titan-zero-scheduling-enquiries-manager' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
    }

    public static function handle() {
        if ( ! self::can_manage() ) {
            wp_die( esc_html__( 'You cannot change FAQ search settings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( self::ACTION );
        $mode = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
        $company = (int) TZSEM_Local_Business::id();
        $code = 'not_allowed';
        if ( $company > 0 ) {
            if ( 'disable' === $mode ) {
                TZSEM_Scoped_Store::update( self::CONSENT, false, $company );
                TZSEM_Scoped_Store::delete( TZSEM_FAQ_Search::VECTOR_KEY, $company );
                $code = self::consent() ? 'storage_error' : 'disabled';
            } elseif ( 'enable' === $mode && self::connected() ) {
                TZSEM_Scoped_Store::update( self::CONSENT, true, $company );
                $code = self::consent() ? 'enabled' : 'storage_error';
            } elseif ( 'index' === $mode && self::consent() && self::connected() ) {
                // Every call also passes the connector's atomic per-site budget and server admission.
                $result = self::search()->index_entries( self::INDEX_BATCH );
                $code = $result['code'];
                if ( ! self::consent() ) {
                    TZSEM_Scoped_Store::delete( TZSEM_FAQ_Search::VECTOR_KEY, $company );
                    $code = 'disabled';
                }
            }
        }
        wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'tzsem_faq_index' => $code ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public static function render() {
        if ( ! self::can_manage() ) {
            wp_die( esc_html__( 'You cannot view FAQ search settings.', 'titan-zero-scheduling-enquiries-manager' ), '', array( 'response' => 403 ) );
        }
        $progress = self::search()->index_progress();
        echo '<div class="wrap"><h1>' . esc_html__( 'FAQ search', 'titan-zero-scheduling-enquiries-manager' ) . '</h1>';
        echo '<p>' . esc_html__( 'Exact and rules-based approved answers stay local. Optional semantic search sends approved question text and eligible unmatched questions to Titan Zero; answers remain your approved text. Do not include customer details.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        /* translators: 1: Number of approved English questions indexed; 2: total number of approved English questions. Both placeholders are integer counts. */
        if ( false === ( $progress['available'] ?? true ) ) {
            echo '<p>' . esc_html__( 'FAQ storage is unavailable. Reload and check the current answers before indexing.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        } else {
        echo '<p>' . esc_html( sprintf( __( '%1$d of %2$d approved English questions indexed.', 'titan-zero-scheduling-enquiries-manager' ), $progress['indexed'], $progress['approved'] ) ) . '</p>';
        }
        if ( ! self::connected() ) {
            echo '<p>' . esc_html__( 'Connect Titan Zero and allow it to read your FAQ on the Intelligence screen first.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        }
        $notice = isset( $_GET['tzsem_faq_index'] ) && is_string( $_GET['tzsem_faq_index'] ) ? sanitize_key( wp_unslash( $_GET['tzsem_faq_index'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only status.
        $messages = array( 'partial' => __( 'Progress saved. Continue indexing when ready.', 'titan-zero-scheduling-enquiries-manager' ), 'indexed' => __( 'Index up to date.', 'titan-zero-scheduling-enquiries-manager' ), 'enabled' => __( 'Semantic search consent saved.', 'titan-zero-scheduling-enquiries-manager' ), 'disabled' => __( 'Semantic search disabled.', 'titan-zero-scheduling-enquiries-manager' ), 'proxy_unavailable' => __( 'Hosted service unavailable or allowance exhausted. Existing local answers still work.', 'titan-zero-scheduling-enquiries-manager' ), 'storage_error' => __( 'Index or settings could not be saved.', 'titan-zero-scheduling-enquiries-manager' ), 'not_allowed' => __( 'Check connection and consent before indexing.', 'titan-zero-scheduling-enquiries-manager' ) );
        if ( isset( $messages[ $notice ] ) ) { echo '<p>' . esc_html( $messages[ $notice ] ) . '</p>'; }
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
        wp_nonce_field( self::ACTION );
        if ( self::consent() ) {
            echo '<button class="button" name="mode" value="disable">' . esc_html__( 'Disable and remove index', 'titan-zero-scheduling-enquiries-manager' ) . '</button> ';
            if ( self::connected() ) { echo '<button class="button button-primary" name="mode" value="index">' . esc_html__( 'Update next index batch', 'titan-zero-scheduling-enquiries-manager' ) . '</button>'; }
        } elseif ( self::connected() ) {
            echo '<button class="button button-primary" name="mode" value="enable">' . esc_html__( 'Allow semantic FAQ search', 'titan-zero-scheduling-enquiries-manager' ) . '</button>';
        }
        echo '</form></div>';
    }
}
