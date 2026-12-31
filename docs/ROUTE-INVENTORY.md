# Route and menu inventory

Every way into Scheduling & Enquiries Manager on an installed site: admin screens, form and AJAX actions, REST routes, shortcodes, scheduled tasks, add-ons and role access (issue #558, box 1).

The tables below are generated on a fresh single site with the plugin active and no add-on switched on:

```
wp eval-file tools/release/route-inventory.php > /tmp/inventory.md
```

`tests/runtime/route-inventory-wp-tests.php` builds the same inventory in CI and fails when a screen, action, route, shortcode or scheduled task is added or removed without updating this file. Regenerate the tables and paste them below the line when that happens.

## What the inventory shows

- **Access:** every admin screen asks for `tz_sem_access` or `manage_options`. `tz_sem_access` is granted to administrators and to the `titan_zero_worker` and `titan_zero_manager` roles (`TZSEM_Access`). Editors, authors, contributors and subscribers get no plugin screens.
- **Screens not in the menu:** `tzsem-about` (opened from the Help screen), `tzsem-setup`, `tz-fd-smart-reply`, `tzsem-booking-portal-builder`, `tzsem-packs` and `tzsem-scheduling-preview` are opened from links on other screens. They still check the same capability. Every other screen is in the plugin's own menu, grouped after the main screen it belongs with (`TZSEM_Admin_Menu::menu_groups()`). Smart Tasks moved there from Tools; the old Tools address forwards to it.
- **Visitor entry points:** six form actions take requests from visitors who aren't signed in: `tz_sem_portal_request`, `tz_sem_portal_logout`, `tzsem_customer_cancel`, `tzsem_customer_reschedule`, `tzsem_handoff_request` and `tzsem_public_enquiry`. The two `/tzsem/v1` booking routes check a page nonce. The connected booking recovery AJAX endpoint accepts only its exact original request token and uses a short-lived encrypted envelope; it cannot create a local fallback. Every other REST route has its own permission check, listed in the table.
- **Titan Zero:** the plan, pairing and consent actions on the Intelligence screen (`tzsem_central_check_plan`, `tzsem_ai_connector_*`) contact Titan Zero only after the site is paired. On a Free site nothing in this list contacts Titan Zero; the Free egress checks for #580 cover this.
- **Add-on routes:** the Missed-Call Text-Back add-on adds the `missed-call` REST route only while it is on, so that row is marked. Regenerating on a site with add-ons off drops it; keep it.
- **Not seen here:** hooks that are added only while a particular screen loads, only during `admin_init`, or only when `is_admin()` is true. WP-CLI runs with `is_admin()` false, so the hidden `tzsem-status-update-emails` screen (opened from the Settings tab "Status update emails") is missing from the table.

---

## Admin screens

| Slug | Title | Parent | Capability |
|---|---|---|---|
| `tz-customers` | Customers | `tzsem` | `tz_sem_access` |
| `tz-fd-smart-reply` | Draft reply | `(not in the menu)` | `tz_sem_access` |
| `tz_pipeline` | Pipeline | `tzsem` | `tz_sem_access` |
| `tz_sem_addons` | Add-ons | `tzsem` | `tz_sem_access` |
| `tz_sem_bookings` | Bookings | `tzsem` | `tz_sem_access` |
| `tz_sem_calendar` | Calendar | `tzsem` | `tz_sem_access` |
| `tz_sem_enquiries` | Enquiries | `tzsem` | `tz_sem_access` |
| `tz_sem_services` | Services | `tzsem` | `tz_sem_access` |
| `tz_sem_settings` | Settings | `tzsem` | `tz_sem_access` |
| `tz_sem_support` | Help | `tzsem` | `tz_sem_access` |
| `tzsem` | Scheduling & Enquiries | `(top level)` | `tz_sem_access` |
| `tzsem-about` | About | `(not in the menu)` | `tz_sem_access` |
| `tzsem-agent-receipts` | Agent permissions | `tzsem` | `manage_options` |
| `tzsem-ai-faq-review` | FAQ suggestions | `tzsem` | `tz_sem_access` |
| `tzsem-ai-gaps` | FAQ gaps | `tzsem` | `tz_sem_access` |
| `tzsem-ai-languages` | Reply languages | `tzsem` | `manage_options` |
| `tzsem-ai-services` | Intelligence | `tzsem` | `tz_sem_access` |
| `tzsem-ai-summaries` | Conversation summaries | `tzsem` | `tz_sem_access` |
| `tzsem-booking-portal-builder` | Create & manage booking portal | `(not in the menu)` | `tz_sem_access` |
| `tzsem-booking-report` | Booking report | `tzsem` | `manage_options` |
| `tzsem-connected-booking` | Connected booking | `tzsem` | `manage_options` |
| `tzsem-customer-portal-manager` | Forms & portal | `tzsem` | `tz_sem_access` |
| `tzsem-equipment` | Equipment & rooms | `tzsem` | `tz_sem_access` |
| `tzsem-faq-answers` | FAQ answers | `tzsem` | `tz_sem_access` |
| `tzsem-get-started` | Get started | `tzsem` | `manage_options` |
| `tzsem-location-access` | Location access & policies | `tzsem` | `manage_options` |
| `tzsem-locations` | Locations | `tzsem` | `tz_sem_access` |
| `tzsem-monthly-insights` | Monthly insights | `tzsem` | `tz_sem_access` |
| `tzsem-native-faq` | FAQ search | `tzsem` | `manage_options` |
| `tzsem-packs` | Industry packs | `(not in the menu)` | `tz_sem_access` |
| `tzsem-paid-ai-workspace` | Assistant and Agent Teams | `tzsem` | `manage_options` |
| `tzsem-resources` | Workers | `tzsem` | `tz_sem_access` |
| `tzsem-scheduling-preview` | Scheduling Preview | `(not in the menu)` | `tz_sem_access` |
| `tzsem-setup` | Setup | `(not in the menu)` | `tz_sem_access` |
| `tzsem-smart-task-health` | Smart Tasks | `tzsem` | `manage_options` |
| `tzsem-staff-access` | Staff access | `tzsem` | `manage_options` |

## Form and AJAX actions

| Kind | Action | Signed-in users | Visitors | Handler |
|---|---|---|---|---|
| ajax | `tzsem_booking_recover` | yes | yes | `TZSEM_Connected_Booking_Recovery::ajax` |
| form | `tz_sem_booking_portal_save_builder` | yes | no | `TZSEM_Client_Portal::handle_save_builder` |
| form | `tz_sem_enquiry_status` | yes | no | `TZSEM_Enquiry_Review::handle_status` |
| form | `tz_sem_enquiry_triage` | yes | no | `TZSEM_Enquiry_Triage::handle_action` |
| form | `tz_sem_pipeline_action` | yes | no | `TZSEM_Pipeline_Screen::handle` |
| form | `tz_sem_portal_create_pages` | yes | no | `TZSEM_Client_Portal::handle_create_pages` |
| form | `tz_sem_portal_logout` | yes | yes | `TZSEM_Client_Portal::handle_logout` |
| form | `tz_sem_portal_request` | yes | yes | `TZSEM_Client_Portal::handle_request` |
| form | `tz_sem_service_archive` | yes | no | `TZSEM_Admin_Menu::archive_service` |
| form | `tz_sem_service_create` | yes | no | `TZSEM_Admin_Menu::create_service` |
| form | `tz_sem_service_save` | yes | no | `TZSEM_Service_Details::handle_save` |
| form | `tz_sem_service_update` | yes | no | `TZSEM_Admin_Menu::update_service` |
| form | `tz_sem_urgent_alert_setting` | yes | no | `TZSEM_Enquiry_Triage::handle_alert_setting` |
| form | `tzsem_agent_approval` | yes | no | `TZSEM_Agent_Gateway_Admin::handle_approval` |
| form | `tzsem_agent_grant` | yes | no | `TZSEM_Agent_Gateway_Admin::handle_grant` |
| form | `tzsem_agent_state` | yes | no | `TZSEM_Agent_Gateway_Admin::handle_state` |
| form | `tzsem_ai_connector_clear_events` | yes | no | `TZSEM_AI_Services_Page::handle_clear_events` |
| form | `tzsem_ai_connector_connect` | yes | no | `TZSEM_AI_Services_Page::handle_connect` |
| form | `tzsem_ai_connector_consent` | yes | no | `TZSEM_AI_Services_Page::handle_consent` |
| form | `tzsem_ai_connector_disconnect` | yes | no | `TZSEM_AI_Services_Page::handle_disconnect` |
| form | `tzsem_ai_connector_retention` | yes | no | `TZSEM_AI_Services_Page::handle_retention` |
| form | `tzsem_ai_connector_revoke` | yes | no | `TZSEM_AI_Services_Page::handle_revoke` |
| form | `tzsem_ai_entry_review` | yes | no | `TZSEM_Ai_Gap_Page::handle_review` |
| form | `tzsem_ai_faq_decide` | yes | no | `TZSEM_Ai_Faq_Suggestions::handle_decide` |
| form | `tzsem_ai_gap_merge` | yes | no | `TZSEM_Ai_Gap_Page::handle_merge` |
| form | `tzsem_ai_save_languages` | yes | no | `TZSEM_AI_Language_Settings::handle_save` |
| form | `tzsem_ai_services_local_downgrade` | yes | no | `TZSEM_AI_Services_Page::handle_local_downgrade` |
| form | `tzsem_booking_file` | yes | no | `TZSEM_Booking_Uploads::handle_download` |
| form | `tzsem_booking_photo_reconcile` | yes | no | `TZSEM_Booking_Uploads::handle_reconcile` |
| form | `tzsem_booking_report_csv` | yes | no | `TZSEM_Booking_Report_Admin::handle_csv` |
| form | `tzsem_call_lifecycle_retry` | yes | no | `TZSEM_Call_Lifecycle::handle_retry` |
| form | `tzsem_central_check_plan` | yes | no | `TZSEM_AI_Services_Page::handle_check_plan` |
| form | `tzsem_create_enquiry_page` | yes | no | `TZSEM_Client_Portal::handle_create_enquiry_page` |
| form | `tzsem_customer_cancel` | yes | yes | `TZSEM_Customer_Cancellation::handle_public_request` |
| form | `tzsem_customer_reschedule` | yes | yes | `TZSEM_Customer_Rescheduling::handle_public_request` |
| form | `tzsem_customer_save` | yes | no | `TZSEM_Customer_Admin::save` |
| form | `tzsem_dismiss_notice` | yes | no | `TZSEM_Admin_Notices::handle_dismiss` |
| form | `tzsem_enquiry_link_booking` | yes | no | `TZSEM_Enquiry_Outcomes::handle_link` |
| form | `tzsem_enquiry_log_reply` | yes | no | `TZSEM_Enquiry_Outcomes::handle_log_reply` |
| form | `tzsem_faq_answer` | yes | no | `TZSEM_FAQ_Answers_Admin::handle` |
| form | `tzsem_handoff_request` | yes | yes | `TZSEM_Human_Handoff::handle_request` |
| form | `tzsem_location_save` | yes | no | `TZSEM_Location_Admin::handle_save` |
| form | `tzsem_location_status` | yes | no | `TZSEM_Location_Admin::handle_status` |
| form | `tzsem_native_faq_setup` | yes | no | `TZSEM_Native_FAQ::handle` |
| form | `tzsem_native_insight` | yes | no | `TZSEM_Ai_Monthly_Insights::handle_native_summary` |
| form | `tzsem_pipeline_save_labels` | yes | no | `TZSEM_Pipeline_Screen::save_labels` |
| form | `tzsem_policy_bulk` | yes | no | `TZSEM_Location_Policy_Admin::handle_bulk` |
| form | `tzsem_public_enquiry` | yes | yes | `TZSEM_Lead_Intake::submit_public` |
| form | `tzsem_quote_request_share` | yes | no | `TZSEM_Quote_Request_Share::handle_save` |
| form | `tzsem_rearm_smart_tasks` | yes | no | `TZSEM_Operations_Monitor::rearm` |
| form | `tzsem_report_view_delete` | yes | no | `TZSEM_Booking_Report_Admin::handle_delete_view` |
| form | `tzsem_report_view_save` | yes | no | `TZSEM_Booking_Report_Admin::handle_save_view` |
| form | `tzsem_settings_extras_save` | yes | no | `TZSEM_Settings_Extras::handle_save` |
| form | `tzsem_setup_consent` | yes | no | `TZSEM_Setup_Page::handle_consent` |
| form | `tzsem_setup_discovery` | yes | no | `TZSEM_Setup_Page::handle_discovery` |
| form | `tzsem_setup_manual` | yes | no | `TZSEM_Setup_Page::handle_manual` |
| form | `tzsem_smart_reply_send` | yes | no | `TZSEM_AI_Smart_Reply_Screen::handle_send` |
| form | `tzsem_staff_assign` | yes | no | `TZSEM_Staff_Access_Admin::handle_assign` |
| form | `tzsem_staff_revoke` | yes | no | `TZSEM_Staff_Access_Admin::handle_revoke` |

## REST routes

| Route | Methods | Permission check |
|---|---|---|
| `/titan-zero-scheduling-enquiries-manager/v1/bookings/(?P<id>\d+)` | GET | `TZSEM_Booking_Status_API::can_read` |
| `/titan-zero-scheduling-enquiries-manager/v1/call-events` | POST | `TZSEM_Telephony_Adapter::authorise` |
| `/titan-zero-scheduling-enquiries-manager/v1/cancel-assistant` | POST | `TZSEM_Cancel_Assistant_API::authorise` |
| `/titan-zero-scheduling-enquiries-manager/v1/knowledge/answer` | GET | `TZSEM_Business_Knowledge::can_read` |
| `/titan-zero-scheduling-enquiries-manager/v1/knowledge/items` | POST | `TZSEM_Business_Knowledge::can_manage` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage` | GET | `TZSEM_Local_REST_API::can_read` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/bookings` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/bookings/(?P<id>\d+)` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/bookings/(?P<id>\d+)/status` | POST | `TZSEM_Local_REST_API::can_write` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/calendars` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/calendars/(?P<id>\d+)` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/calendars/(?P<id>\d+)/booked-slots` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/customers` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/customers/(?P<id>\d+)` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/enquiries` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/enquiries/(?P<id>\d+)` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/enquiries/(?P<id>\d+)/status` | POST | `TZSEM_Local_REST_API::can_write` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/locations` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/services` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/manage/workers` | GET | `TZSEM_Local_REST_API::can_data` |
| `/titan-zero-scheduling-enquiries-manager/v1/messaging-events` | POST | `TZSEM_Messaging_Replies::authorise` |
| `/titan-zero-scheduling-enquiries-manager/v1/resources/catalog` | GET | `TZSEM_Resource_Admin::allowed` |
| `/titan-zero-scheduling-enquiries-manager/v1/resources/preview` | POST | `TZSEM_Resource_Admin::allowed` |
| `/titan-zero-scheduling-enquiries-manager/v1/service-contract` | POST | `TZSEM_Service_Contract_REST::permit` |
| `/titan-zero-scheduling-enquiries-manager/v1/missed-call` | POST | `TZSEM_MissedCall::rest_permission` (only when the Missed-Call Text-Back add-on is on) |
| `/tzsem/v1/cancel-assistant/plan` | POST | `TZSEM_Guided_Booking_Runtime::nonce_permission` |
| `/tzsem/v1/guided-booking/step` | POST | `TZSEM_Guided_Booking_Runtime::nonce_permission` |
| `/tzsem/v1/twilio-call-status` | POST | `TZSEM_Twilio_Call_Events::authorise` |
| `/tzsem/v1/twilio-status` | POST | `TZSEM_Twilio_Status::authorise` |

## Shortcodes

| Shortcode | Handler |
|---|---|
| `[TZSEM_SCHEDULING]` | `TZSEM_Scheduling_Plugin::filter_content` |
| `[TZSEM_SCHEDULING_LIST]` | `TZSEM_Scheduling_Plugin::filter_list` |
| `[tz_sem_booking_page]` | `TZSEM_Client_Portal::booking_shortcode` |
| `[tz_sem_client_portal]` | `TZSEM_Client_Portal::portal_shortcode` |
| `[tzsem_ai_answer_box]` | `TZSEM_AI_Widget::render` |
| `[tzsem_callback_form]` | `TZSEM_Human_Handoff::shortcode` |
| `[tzsem_enquiry_form]` | `TZSEM_Lead_Intake::shortcode` |

## Scheduled tasks

- `tz_sem_acct_refresh`
- `tz_sem_ai_cascade_tick`
- `tz_sem_ai_prune_cron`
- `tz_sem_analytics_daily_rollup`
- `tz_sem_analytics_scheduled_report`
- `tz_sem_every_minute`
- `tz_sem_ical_remove_file`
- `tz_sem_pipeline_supervisor`
- `tz_sem_plans_tick`
- `tz_sem_recovery_cron`
- `tz_sem_reminders_tick`
- `tz_sem_reports_cron`
- `tzsem_addon_autocancel_run`
- `tzsem_addon_followup_send`
- `tzsem_addon_reminder_send`
- `tzsem_booking_action_dispatch_v1`
- `tzsem_booking_recovery_expire`
- `tzsem_central_entitlements_refresh`
- `tzsem_customer_event_outbox_dispatch`
- `tzsem_customer_event_outbox_wake`
- `tzsem_deliver_webhook`
- `tzsem_outbox_run`
- `tzsem_pipeline_notifications_dispatch_v1`
- `tzsem_pipeline_notifications_wake_v1`
- `tzsem_smart_task_outbox_dispatch_v1`
- `tzsem_smart_task_outbox_recovery_v1`
- `tzsem_sync_run`
- `tzsem_telephone_delivery_dispatch_v1`

## Add-ons

| Id | Name | On by default |
|---|---|---|
| `tzsem-ActivityLogsWidget` | Activity Logs | no |
| `tzsem-AutoCancelStatus` | Automatically cancel pending bookings | no |
| `tzsem-Cache` | Cache Booking Availability | no |
| `tzsem-DashboardWidget` | Dashboard Widget: Upcoming appointments | no |
| `tzsem-EmailBlacklist` | Email Blacklist | no |
| `tzsem-FollowUp` | FollowUp notifications for bookings | no |
| `tzsem-MissedCall` | Missed-Call Text-Back | no |
| `tzsem-Onboarding` | Preset Setup | no |
| `tzsem-Password` | Password for making bookings | no |
| `tzsem-Reminder` | Reminder notifications for bookings | no |
| `tzsem-SMSButton` | SMS open chat button | no |
| `tzsem-SingleDaysSelection` | Single Days Selection Interface | no |
| `tzsem-VerticalPacks` | Vertical Packs (industry presets) | no |
| `tzsem-WebHook` | WebHook | no |
| `tzsem-WhatsappButton` | WhatsApp open chat button | no |
| `tzsem-appLimit` | Limit the number of appointments per user | no |
| `tzsem-iCalExport` | iCal Export Addon | no |

## Role access

| Role | Plugin screens (`tz_sem_access`) | Administrator (`manage_options`) |
|---|---|---|
| `administrator` | yes | yes |
| `editor` | no | no |
| `author` | no | no |
| `contributor` | no | no |
| `subscriber` | no | no |
