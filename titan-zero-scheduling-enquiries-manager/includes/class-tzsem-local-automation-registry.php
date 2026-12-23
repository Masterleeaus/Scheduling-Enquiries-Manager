<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read only own company calendars and local settings.
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzsem-local-automation-settings.php';

final class TZSEM_Local_Automation_Registry {
    public static function render( $company ) {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'tz_sem_access' ) ||
             ! is_int( $company ) || $company < 1 || TZSEM_Scoped_Store::company_id() !== $company ) { return; }
        $labels = array( 'reminder' => __( 'Reminder emails', 'titan-zero-scheduling-enquiries-manager' ), 'followup' => __( 'Booking follow-up emails', 'titan-zero-scheduling-enquiries-manager' ), 'autocancel' => __( 'Cancel unapproved bookings', 'titan-zero-scheduling-enquiries-manager' ) );
        echo '<h2>' . esc_html__( 'Local automations: saved settings', 'titan-zero-scheduling-enquiries-manager' ) . '</h2>';
        echo '<p>' . esc_html__( 'These are the saved local settings, not delivery or scheduler guarantees. Change the existing settings from the calendar or Add-ons screen. A positive timing value and current enablement are required.', 'titan-zero-scheduling-enquiries-manager' ) . '</p>';
        echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Automation', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Saved selection', 'titan-zero-scheduling-enquiries-manager' ) . '</th><th scope="col">' . esc_html__( 'Default timing (hours)', 'titan-zero-scheduling-enquiries-manager' ) . '</th></tr></thead><tbody>';
        foreach ( $labels as $key => $label ) {
            $state = TZSEM_Local_Automation_Settings::state( $key, $company );
            $hours = TZSEM_Local_Automation_Settings::hours( $key, $company );
            echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( null === $state ? __( 'Unknown', 'titan-zero-scheduling-enquiries-manager' ) : ( $state ? __( 'Enabled in settings', 'titan-zero-scheduling-enquiries-manager' ) : __( 'Not enabled', 'titan-zero-scheduling-enquiries-manager' ) ) ) . '</td><td>' . esc_html( null === $hours ? __( 'Unknown', 'titan-zero-scheduling-enquiries-manager' ) : (string) $hours ) . '</td></tr>';
        }
        echo '</tbody></table>';
        global $wpdb;
        $forms = $wpdb->get_results( $wpdb->prepare( 'SELECT id,form_name FROM %i WHERE company_id=%d ORDER BY id LIMIT 200', $wpdb->prefix . TZSEM_Tables::FORMS, $company ), ARRAY_A );
        if ( ! is_array( $forms ) || ! empty( $wpdb->last_error ) || ! $forms ) { return; }
        echo '<h3>' . esc_html__( 'Saved timing by calendar (hours)', 'titan-zero-scheduling-enquiries-manager' ) . '</h3><div class="tzsem-table-wrap"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Calendar', 'titan-zero-scheduling-enquiries-manager' ) . '</th>';
        foreach ( $labels as $label ) { echo '<th scope="col">' . esc_html( $label ) . '</th>'; }
        echo '</tr></thead><tbody>';
        foreach ( $forms as $form ) {
            $id = (int) $form['id'];
            $link = add_query_arg( array( 'page' => 'tzsem', 'cal' => $id ), admin_url( 'admin.php' ) );
            echo '<tr><th scope="row"><a href="' . esc_url( $link ) . '">' . esc_html( $form['form_name'] ) . '</a></th>';
            foreach ( $labels as $key => $label ) {
                $hours = TZSEM_Local_Automation_Settings::hours( $key, $company, $id );
                echo '<td>' . esc_html( null === $hours ? __( 'Unknown', 'titan-zero-scheduling-enquiries-manager' ) : (string) $hours ) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
}
