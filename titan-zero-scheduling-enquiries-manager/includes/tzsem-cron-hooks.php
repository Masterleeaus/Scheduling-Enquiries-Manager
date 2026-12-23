<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Cron hooks the plugin schedules. Shared by the deactivation handler in
 * titan-zero-scheduling-enquiries-manager.php and by uninstall.php, so both stop the same events.
 * Add every new wp_schedule_event / wp_schedule_single_event hook here.
 */
return array(
    // Transactional notification and booking queues; both retry wakes and recovery jobs.
    'tzsem_booking_action_dispatch_v1',
    'tzsem_customer_event_outbox_dispatch',
    'tzsem_customer_event_outbox_wake',
    'tzsem_pipeline_notifications_dispatch_v1',
    'tzsem_pipeline_notifications_wake_v1',
    'tzsem_smart_task_outbox_dispatch_v1',
    'tzsem_smart_task_outbox_recovery_v1',
    'tzsem_telephone_delivery_dispatch_v1',
    'tzsem_outbox_run',
    'tzsem_booking_recovery_expire',
    'tzsem_addon_reminder_send',
    'tzsem_addon_followup_send',
    'tzsem_addon_autocancel_run',
    'tzsem_deliver_webhook',
    'tzsem_sync_run',
    'tzsem_central_entitlements_refresh',
    'tz_sem_acct_refresh',
    'tz_sem_ai_cascade_tick',
    'tz_sem_ai_prune_cron',
    'tz_sem_ical_remove_file',
    'tz_sem_analytics_daily_rollup',
    'tz_sem_analytics_scheduled_report',
    'tz_sem_every_minute',
    'tz_sem_pipeline_supervisor',
    'tz_sem_plans_tick',
    'tz_sem_recovery_cron',
    'tz_sem_reminders_tick',
    'tz_sem_reports_cron',
);
