=== Titan Zero Scheduling & Enquiries Manager ===
Contributors: titan0
Tags: booking, appointments, calendar, scheduling, booking form
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.1.0
License: GPL-2.0-only
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Local bookings, enquiries, calendars and Smart Tasks for cleaning businesses. Optional Titan Zero hosted services.

== Description ==

Scheduling & Enquiries Manager gives reception staff a standalone WordPress booking workspace with local business context, customer records and service catalogue. Optional Titan Zero integrations extend those capabilities. No other plugin, quotes or invoices are needed for booking.

Built for cleaning businesses, including residential, office, bond and specialist cleaning. Set services, hours, durations and capacity; customers choose available slots.

Main features

* Booking form with calendars, working hours, service durations and capacity limits

* Booking page and client portal, created from Settings. The pages use your theme's layout. Clients sign in with their email address to see and change or cancel their upcoming bookings

* Admin calendar and appointment list, with status changes and CSV export

* Email notifications, customer reminders, follow-ups and customer cancellation or rescheduling

* Built-in catalogue of 23 cleaning-service presets, with example services and reference answers. Review and edit every answer and price before installation. Existing and custom presets remain available for compatible setups.

* Optional separately configured local third-party SMS gateway integration (not a Titan Zero subscription feature)

* Dashboard widget with upcoming appointments

* Personal data exporter for the WordPress Export Personal Data tool

New installations do not offer missed-call automation. Existing enabled legacy missed-call integrations and their saved settings remain available on supported upgrades. Optional WhatsApp/SMS form buttons, signed booking-event HTTPS webhooks and booking activity logging are managed separately in Add-ons.

This free GPL plugin requires no paid upgrade or licence key. Availability reminders appear only on plugin screens and can be snoozed for 30 days; necessary operational warnings may appear elsewhere.

Built-in presets contain examples; review services, answers and prices before publishing. Local setup needs no Workspace.

== Installation ==

1. Upload the titan-zero-scheduling-enquiries-manager folder from the submission ZIP to /wp-content/plugins/, or install the plugin from the Plugins screen in WordPress.

   For an existing installation, back up the database and plugin files first. Follow the migration FAQ below; do not overwrite unrelated plugins or assume an automatic update across different plugin folders.

2. Activate Titan Zero Scheduling & Enquiries Manager. No other Titan Zero plugin, account or licence key is needed. Bookings, customers, calendars, rules and reports all work on your own site. Optional local communication links and separately configured gateways are not required for booking. New setup does not configure missed-call automation. Hosted AI is optional and subject to separate verification, consent and entitlement; see External services.

3. Open Scheduling & Enquiries Manager in the WordPress admin menu and enter your business details and services. You can configure its local customers, calendars, service durations and capacity without Workspace.

4. Create a calendar, then publish its booking form on a page or post. The publishing interface explains the options.

5. Optional: go to Settings, then Booking page and client portal, and click Create or update pages. This creates a booking page and a client portal as normal WordPress pages, which you can add to your menu.

== Frequently Asked Questions ==

= Does this plugin require another Titan Zero plugin? =

No. Scheduling & Enquiries Manager has native business, customer and service storage. Workspace is an optional integration, not an installation dependency.

= Do I need an account or a licence key? =

No.

= Do my customers need an account to use the client portal? =

No. They enter the email address they booked with, and we send them a sign-in link. The link works once and expires after 20 minutes. Signing in lasts 2 hours. Cancel and reschedule links expire after 14 days or sooner if the booking changes or closes.

= Can the client portal be cached? =

Exclude the portal page (and any other page containing its shortcode), requests carrying the `tz_sem_portal_session` cookie, and any URL containing the `tz_sem_portal_login` query parameter (including the home page) from page, reverse-proxy and CDN caches; purge previously cached portal pages. Configure all server, reverse-proxy and CDN access logs to omit or redact the sign-in token from the query string. The plugin sends private, no-store responses, but an upstream cache that serves a page before WordPress runs must be configured separately.

Sign-in links (20 minutes) and sessions (2 hours) stop working at expiry; routine cleanup removes their local database records. New identities never enter a shared object cache. Previous sign-in links and sessions stop working after this update, so customers must request a fresh link. Older cache-only identity records cannot be enumerated by WordPress and expire in their original time windows.

= Does it send my customers' data anywhere? =

Only to the services listed under External services below, and only when you turn them on and enter their details. Without those, bookings stay in your WordPress database.

= Are the prices in the setup presets real? =

No. They are examples. You can edit each price, and each answer, before the preset is installed. Set your own rates before you publish a booking form.

= Does this version use AI? =

Local deterministic Smart Tasks and approved knowledge rules run on your own site: enquiry triage, urgency and spam signals, answers from your own approved FAQ and business details, and suggested replies for staff to review. They do not send anything to an outside service.

Standalone Free uses no Titan-hosted customer-data processing, telemetry, remote licence checks or inference. Optional separately connected processing requires verified scope, explicit consent and applicable entitlement and budget; see the disclosures below.

= Will my bookings be removed if I delete the plugin? =

No. Uninstalling clears the plugin's scheduled tasks and keeps your bookings and settings. It also deletes the calendar invitation files the plugin created. To delete the plugin's tables and settings as well, add define( 'TZ_DELETE_DATA_ON_UNINSTALL', true ) to wp-config.php before you delete the plugin.

= Can I upgrade from an earlier plugin? =

Controlled migration from the supported 3.0.128 legacy predecessor package to 3.1.0 has been tested with retained data on fresh disposable copies, including rollback. Back up your site and verify your installed plugin version and folder before deciding how to install; this is not a promise of a WordPress automatic update across different slugs. Appointment Hour Booking and unrelated forks have no automatic import tool. Do not overwrite them or delete their original records.

= Can I accept booking photos? =

Photo-free booking and enquiries work without a photo store. To enable local booking photos, an administrator must configure a dedicated private directory (`TZSEM_PRIVATE_UPLOAD_ROOT`) outside the webroot, WordPress installation and uploads tree, with no public server alias. New photo submissions are refused without verified private storage. Existing public-root photo stores require deliberate migration and verification before use. See the [photo storage, privacy and migration guide](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/blob/8ff33bf4734b13c65b2e83940f77ca86b6d68a80/docs/PHOTO-STORAGE-RELEASE-GATE.md).

= Do my saved booking-form designs still work after upgrading? =

Yes. The twelve bundled designs now use JSON metadata (templates/01 to templates/12, config.json) instead of the old config.ini files. Their IDs, CSS and thumbnails are unchanged, so existing selections still resolve.

= What are the smart admin wizards? =

The Add Booking, Customers, Services, Workers, Equipment/Rooms and Locations forms show their fields step by step when JavaScript is on. Smart fill never saves a value until you submit the form.

= Where do I get help? =

Email support@titanzero.io for support.

= Where do I report a security problem? =

Email support@titanzero.io. Please do not post exploit details publicly until a fix is available.

== Hosted AI ==

Standalone rules, booking and enquiry tools need no Titan Zero account or hosted AI. Paid architecture: https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/579. Separate activation tests are required; do not rely on unverified hosted capabilities.

Optional Titan Zero hosted services use one company subscription across the paired WordPress site and native app. The planned business-size catalogue is Free — Smart Tasks, Solo Operator, Small Team, Large Team and Multi-Location / Multi-Site. Assistant and Team are the existing signed hosted capability levels, not separate subscriptions; specific paid features, checkout and segment mapping require separate verification and approval. No prices or included AI allowance are stated here. Managed or explicitly selected BYOK funding requires an owner-configured monthly company budget and request limits in Titan Zero. Local workflows remain usable without a subscription or at budget exhaustion. Optional non-voice communications are customer-funded and directly billed; phone, voice reception and missed-call automation are excluded from the Titan Zero subscription. Legacy local third-party gateway integrations are separate. Pairing, consent, entitlement, expiry, downgrade and disconnect apply; no local feature is paid-locked.

Terms: https://titanzero.io/scheduling-enquiries-terms/
Privacy: https://titanzero.io/privacy/

== External services ==

Services below are optional and administrator-configured. By default nothing goes to the plugin author; public pages load no external scripts, fonts or images. Titan Zero services are items 6–9.

1. Existing legacy local SMS gateway and phone-system integration (retained for already-enabled upgrades; no new activation through the plugin; not included in Titan Zero subscriptions)

   What it is: an SMS gateway and phone system that you choose. The gateway address must be HTTPS. Your phone system or gateway sends missed-call and incoming-text events (such as STOP) to this site's webhook, signed with a secret the plugin generates (HMAC-SHA256, in the X-TZFD-Timestamp and X-TZFD-Signature headers). Events more than five minutes old, or repeated, are refused.

   Sent: after a missed call, the caller's phone number and one text with the booking link, to the gateway address and with any authentication header you entered. A caller who replies STOP, UNSUBSCRIBE, END, CANCEL or QUIT gets no more texts until they reply START.

   Terms and privacy: those of the gateway and phone system you use. The plugin includes neither.

   Purpose: texting a caller back after a missed call.

2. Web page for service import (optional, setup wizard)

   What it is: an HTTPS page with a price list that you name in the setup wizard.

   Sent: one ordinary web request for that page when you press Next, with the usual request details such as your site's IP address. No customer data is sent. The page owner's terms and privacy policy apply.

   Purpose: suggesting services from an existing price list.

3. Webhook endpoint (optional)

   What it is: an HTTPS address and a signing secret (at least 32 characters) that you enter in the webhook add-on settings.

   Sent: a JSON message for each booking event, signed with HMAC-SHA256. A new booking sends the booking ID, form ID and name, and for each appointment its ID, service, date, time slot, duration, price, quantity and status. A status change sends the booking ID and new status. Customer names, email addresses and phone numbers are not included by default. A failed delivery is retried, up to 5 attempts over about 80 minutes. The receiving service's terms and privacy policy apply.

   Purpose: notifying another system when bookings change.

4. WhatsApp and SMS links (not a connection)

   The optional buttons below the booking form are wa.me and sms: links that open the visitor's own app, where the visitor can edit the message before sending it. This site does not contact WhatsApp. Terms: https://www.whatsapp.com/legal/terms-of-service Privacy: https://www.whatsapp.com/legal/privacy-policy

5. Twilio SMS (optional, off by default)

   What it is: Twilio, a messaging provider, used only when TZSEM_TWILIO_SMS_ENABLED is true in wp-config.php and the Twilio account SID, auth token and sender number are defined there.

   Sent: for an approved text to a recipient who has consented, the recipient's phone number, the sender number and the message (up to 1,200 characters), to api.twilio.com. If TZSEM_TWILIO_STATUS_CALLBACK_URL is defined, Twilio sends delivery reports to this site's tzsem/v1/twilio-status endpoint, which checks Twilio's signature.

   Terms: https://www.twilio.com/legal/tos Privacy: https://www.twilio.com/legal/privacy

   Purpose: sending approved missed-call and escalation texts.

6. Titan Zero account pairing (optional, off until you enter a pairing code)

   What it is: Titan Zero (titanzero.pro), the business platform run by the plugin author. An administrator explicitly submits a pairing code on AI Services before separate hosted-data consent.

   Sent: to https://titanzero.pro/api/tzfd/pair, this site's ID, a one-time value and the pairing code. To check the hosted plan, it sends the site ID, site key and a one-time value to https://titanzero.pro/api/tzfd/entitlements: once an hour while a paid plan is verified, and on a Free site only when an administrator pairs it or presses Check plan now. No customer or booking data is sent. Replies must be signed for this site. The TZSEM_SUPERCHARGED_URL (or older TZSEM_CENTRAL_URL) or TZSEM_AI_PAIRING_ENDPOINT constant can set another address.

   Kept on this site: paired company, pairing dates, site key and last plan check. Pairing validity defaults to 365 days (configurable 1 hour–400 days). Expired pairing cannot authorize requests; saved details remain until disconnected, replaced or revoked. The pairing code is not stored.

   How to stop it: press Disconnect on the AI Services screen. If Titan Zero stops accepting the site, the plugin removes the pairing at the next plan check and says so.

   Terms: https://titanzero.io/scheduling-enquiries-terms/ Privacy: https://titanzero.io/privacy/

   Purpose: linking the site to a Titan Zero account and matching its hosted plan.

7. Titan Zero hosted AI service (optional, off until paired and consented)

   What it is: the Titan Zero hosted AI service (titanzero.pro), run by the plugin author, used only after pairing (item 6) and after an administrator ticks at least one type of data. The target uses managed funding or an explicitly selected customer-owned provider account (BYOK) under the same owner-configured Titan Zero company budget. The plugin holds no model provider key and contacts no model provider itself. Paid availability requires separate verification.

   Sent: for each request, the site ID, the feature name, the consent given and the request, signed with this site's key. Existing connector code supports scoped FAQ and paid feature request envelopes. Paid-only admission and installed end-to-end verification are release requirements; no hosted FAQ fallback for standalone Free. Only consented data may be sent. Pattern screening can miss identifiers: do not enter personal or customer information. Text is capped at 2,000 characters, requests at 16 KB and paid requests at 30 per minute.

   Kept on this site: a log of each request's feature, result and time (never its content) for 30 days by default (1 to 365 days can be set, or the log cleared), and monthly usage counts.

   How to stop it: press Revoke consent, or Disconnect to also remove the pairing. Consent is asked again after a new pairing or a change to the consent text. If the service replies, signed with this site's key, that the site is no longer paired, the plugin removes the pairing, site key, consent and cached plan.

   Terms: https://titanzero.io/scheduling-enquiries-terms/ Privacy: https://titanzero.io/privacy/

   Purpose: answering questions that the local rules cannot, and the paid hosted services.

8. Titan Zero hosted service contract (optional, off unless an administrator stores a contract key)

   What it is: a signed route (/wp-json/titan-zero-scheduling-enquiries-manager/v1/service-contract) for an independently configured hosted service. Pairing, AI consent or plan alone do not authorize it; an administrator separately stores a contract key and permitted data areas.

   Sent: only the allowed areas: services (name, description, price, duration, tax flag), locations (name, time zone, status), bookings (booking and form number, date, times, service and status, without customer names or contact details), daily booking counts, booking form fields and a few settings (business name, time zone, currency). Quote requests, enquiry contact details, booking answers and customer photos are not shared by this contract. Staff can review quote requests locally. Each request must be signed, fresh and used once. Requests to change bookings are refused.

   How to stop it: delete the contract key or the allowed data areas. Legacy quote sharing settings can be cleared on the AI Services screen.

   Terms: https://titanzero.io/scheduling-enquiries-terms/ Privacy: https://titanzero.io/privacy/

   Purpose: letting separately authorized hosted services read this site's data.

9. Titan Zero connected booking forms (optional, off unless explicitly configured)

   What it is: Titan Zero (titanzero.pro) stores bookings for forms explicitly mapped to a Titan Zero calendar on the Connected booking setup screen. An administrator pairs the site at the canonical origin, receives a separate connected-booking grant, reads the signed catalogue and reviews an empty local form before saving its mapping. Legacy wp-config.php mappings remain supported. Other forms stay local.

   Sent: when the administrator reads the catalogue, the site sends its signed site identity to https://titanzero.pro/api/tzfd/v1/booking-catalogue. When a visitor requests times on a mapped form, the site sends signed calendar/service identifiers and the requested date range to https://titanzero.pro/api/tzfd/v1/booking-availability; no customer records are sent on these read paths. When a visitor books on a mapped form, to https://titanzero.pro/api/tzfd/v1/bookings, the calendar, service, start and end time, and the customer's name and the email address and/or phone number when supplied, signed with this site's key. This site keeps no booking for that form.

   How to stop it: revoke the connected-booking grant or disconnect. Connected forms do not fall back to local bookings; reconcile any outstanding and historical native bookings before remapping. For browser recovery, the tab stores only a random token. WordPress keeps the encrypted original request in a non-autoloaded option, recoverable for 30 minutes. Deletion is scheduled at expiry, with later cleanup if cron is delayed. If confirmation was lost, recover the original booking in that tab. Missing or expired recovery does not imply failure; contact the business before another request. Mention it in your privacy policy first.

   Terms: https://titanzero.io/scheduling-enquiries-terms/ Privacy: https://titanzero.io/privacy/

   Purpose: taking bookings into a Titan Zero calendar.

== Privacy ==

Local bookings, customer details and settings stay in WordPress. Standalone Free needs no account or licence key and sends no telemetry. Pairing (item 6) exchanges site identity before separate hosted AI data consent (item 7). Service-contract reads (item 8) require a separately configured key and scopes. Connected booking (item 9) requires a grant and explicit form mapping. The plugin adds these disclosures to WordPress's suggested privacy policy text.

The WordPress export and erase tools cover the bookings, enquiries, local customer records, text and callback records, queued reminders and emails, and client-portal sign-in links and sessions that match an email address. Staff contacts and the phone-number opt-out list are not erased by that tool. Booking data stays when the plugin is deactivated or deleted, unless you add the constant described in the FAQ.

The client portal stores short-lived local database identities (20-minute links and 2-hour sessions), with hashed bearer tokens. Your site's mail sends the links. Exact-email privacy erasure removes these records; see the portal FAQ for legacy expiry, cache exclusions and query redaction.

The IP address of each booking request is stored by default. To stop this, turn off "Store user's IP address?" under Settings, Booking rules.

== Credits ==

Scheduling & Enquiries Manager includes GPLv2 code derived from Appointment Hour Booking 1.5.98 by CodePeople (https://wordpress.org/plugins/appointment-hour-booking/) and is not endorsed by CodePeople. Upstream authorship is credited in LICENSE.txt, UPSTREAM.txt and THIRD-PARTY-NOTICES.txt.

Bundled third-party scripts and their source:

* Papa Parse 5.7.0 (MIT), the CSV parser used by the admin builder: https://github.com/mholt/PapaParse (js/tzsemform-admin-fields/00_jquery.parse.min.js)

* Chart.js 4.6.1: https://github.com/chartjs/Chart.js (js/chart.js)

* rrule 2.8.1: https://github.com/jkbrzt/rrule (tzsem-calendar/js/rrule.js, browser build). The same file includes a Microsoft tslib block (permissive licence); see THIRD-PARTY-NOTICES.txt section 5a.

* jQuery UI 1.14.2 Cupertino theme CSS (css/cupertino) and date picker language files (js/languages), dual licensed MIT or GPL 2: https://jqueryui.com/

* jQuery Validation 1.22.1 (MIT), with local changes listed in THIRD-PARTY-NOTICES.txt: https://github.com/jquery-validation/jquery-validation (js/jquery.validate.js)

* Form data is projected to a plain data model by js/tzsem-form-json.js and encoded with native JSON.stringify. The historical inherited serializer was retired; see THIRD-PARTY-NOTICES.txt for provenance.

* Calendar (tzsem-calendar/js/jquery.calendar.js) and form builder (js/tzsemform-admin.js): inherited from the upstream 1.5.98 package. These two files are shipped in readable form. See UPSTREAM.txt for the package hash.

== License ==

This plugin is licensed under the GNU General Public License, version 2 (GPLv2). The full licence text is in LICENSE.txt. The third-party components and their licences are listed in THIRD-PARTY-NOTICES.txt.

== Source code ==

The complete source is in this plugin folder under GPLv2. Nothing is obfuscated or encrypted.

* PHP, CSS and the plugin's own scripts are shipped as readable source.
* js/tzsemform-public.js, js/chart.js and js/tzsemform-admin-fields/00_jquery.parse.min.js are built or minified. Their readable copies are in js/src (tzsemform-public.src.js, chart.src.js and 00_jquery.parse.src.js).
* tzsem-calendar/js/jquery.calendar.js, js/tzsemform-admin.js and js/jquery.validate.js were minified upstream and are shipped in readable form. See UPSTREAM.txt.
* To rebuild js/tzsemform-public.js, run "npm ci" and then "npm run build:public" in the js/src folder (Node.js 18 or later and the PHP command line). "npm run check:public" checks that the shipped file matches without changing it.
* Chart.js (js/chart.js) is the official chart.umd.js build of Chart.js 4.6.1: https://github.com/chartjs/Chart.js
* Other third-party libraries and their source links are listed under Credits.

== Support ==

Support: support@titanzero.io

== Changelog ==

= 3.1.0 =
* Branding: every admin screen, message, help page, image, email and the translation template now use the name Scheduling & Enquiries Manager. The admin menu label is Scheduling & Enquiries.
* Internal names: the plugin folder, main file and text domain are now titan-zero-scheduling-enquiries-manager. Code prefixes, option names, database tables, hooks, shortcodes and script handles use tzsem (was tzfd), tz_sem (was tz_fd) and scheduling (was front desk). The API class for other Titan Zero plugins is TZ_Scheduling_Enquiries (was TZ_FrontDesk). The second fire of each hook under its pre-rename name is removed, so each hook fires once. Settings and tables saved under the earlier names are copied once on activation and are not deleted. The request headers and routes shared with the hosted Titan Zero services keep their earlier names.
* Missed-call webhook: a repeated signed request is refused atomically. The signature claim is a single INSERT IGNORE on the unique option name, so two identical requests arriving together cannot both be accepted. Expired claims are removed as they are found.
* Guided booking (off by default) now offers times from the site's own stored bookings, for the current company only. If any stored booking cannot be read, no times are offered.
* Reports: link an enquiry to the booking made from it and log the first reply. The booking report shows conversion by lead source, the median time to first reply and customers by service and location, and administrators can save report views.
* Free sends nothing to Titan Zero: hosted FAQ answers, FAQ search and suggestions, monthly insights, reply drafts and translations need a paid plan, Smart Task completions stay on the site, and a Free site no longer checks its plan on a schedule. On-site features are unchanged.
* Smart setup, three screens, is the one setup path. The detailed steps are now optional business details.
* Hosted AI pairing: if Titan Zero ends the pairing, the plugin removes it and sends nothing more. The AI Services screen shows the pairing's state and expiry, and moving the site to another Titan Zero company needs a tick to confirm.
* Minor version bump from 3.0.128 (owner release decision, issue #163). The version now differs from the previous release, so upgrade checks prove a real version change.

* Removed since 3.0.128 (issue #434, owner decision: removals are allowed and are listed here). Code that calls or loads any of the names below must be updated. Most come from the legacy AI removal (issue #360) and the Workspace picker and receptionist removals. The list is generated by tools/release/removed-api-diff.sh.
* Removed files (15): addons/assistant/ai-assistant.addon.php, addons/assistant/index.html, addons/core/installer.addon.php, css/tzfd-smart-wizards.css, includes/class-tzfd-ai-conversation-integrity.php, includes/class-tzfd-ai-governor.php, includes/class-tzfd-ai-image-input.php, includes/class-tzfd-ai-options.php, includes/class-tzfd-ai-provider-dispatch.php, includes/class-tzfd-receptionist-schema.php, includes/class-tzfd-smart-wizards.php, includes/class-tzfd-workspace-site-ajax.php, js/inline/ai-assistant.js, js/inline/core-addons-installer.js, js/tzfd-smart-wizards.js.
* Removed classes (17): TZFD_AIAssistant, TZFD_AI_Conversation_Integrity, TZFD_AI_Governor, TZFD_AI_Image_Input, TZFD_AI_Options, TZFD_AI_Provider_Dispatch, TZFD_AI_Store, TZFD_AI_Tools, TZFD_AI_WP_Client, TZFD_Receptionist_Schema, TZFD_Setup_Wizard, TZFD_Smart_Wizards, TZFD_Workspace_Site_Ajax, TZ_FrontDesk, TZ_UI_Core, TZ_UI_Front_Desk, TZ_UI_Front_Desk_Reads.
* Removed hooks and AJAX actions (9): titan_zero_front_desk_workspace_attachment_failed, tz_fd_ai_provider, tz_fd_ai_prune_cron, tzfd_ai_budget_uncertain_usage_v1, tzfd_ai_reserve_provider_budget_v1, tzfd_ai_settle_provider_budget_v1, wp_ajax_tz_fd_test_provider, wp_ajax_tzfd_wizard_suggestions, wp_ajax_tzfd_workspace_customer_sites.
* Removed functions and methods (114): ai_company, ai_configured, ajax_test_provider, assets, authorise_photo_view, build_system_prompt, bump_usage, chat, check_chat_nonce, cleanup_legacy_settings, connectors_url, count_rows, current_receptionist, decrypt, detect_services, discard_photo_upload, encrypt, enqueue_assets, enqueue_wizard_assets, fallback_extract, fallback_reply, filter_suggestions, find_by_user_key, flash_key, get_provider, get_state, handle_step_post, heuristic_slots, humanize_tool, ip_hash, is_list, knowledge_for_prompt, local_probe_path, mark_completed, messages, migrate_legacy_photos, move_legacy_photo, nudge_if_not_setup, photo_signature, populateSites, post_raw, price, private_photo_path, provider_test_passed, public_draft, rate_ok, record_provider_test, refreshWorkspaceSites, register_rest, render_conversation_log, render_floating_widget, render_overview, render_wizard, report_uncertain, resolve_provider, rest_message, rest_photo, rest_photo_view, rest_positive_id, rest_scalar_string, same_file, save_ai_setup, save_business, save_done, save_none, schemas, secret_matches, settle, shortcode_widget, site_pays_provider, state_key, step_ai_setup, step_business, step_done, step_mode, step_url, step_welcome, syncWorkspaceSite, titan_zero_front_desk_get_captcha, titan_zero_front_desk_translate_legacy_value, tool_availability, tool_escalate, tool_finalize, tool_price, tool_set_customer, tool_set_service, tz_fd_activate, tz_fd_boot, tz_fd_clear_scheduled_events, tz_fd_hour_autoptimize_filter_js_exclude, tz_fd_hour_exclude_js_from_combination, tz_fd_hour_exclude_js_from_minification, tz_fd_hour_litespeed_cache_optimize_js_excludes, tz_fd_hour_register_block_category, tz_fd_hour_register_dynamic_block, tz_fd_hour_sbp_fix_conflict, tz_fd_hour_tp_disable_filter, tz_fd_js_to_php_time, tz_fd_loading_add_ons, tz_fd_mysql_to_php_time, tz_fd_php_to_js_time, tz_fd_php_to_mysql_time, tz_fd_seed_form_for_member, tz_fd_stats_get_daily, tz_fd_stats_get_monthly, tz_fd_stats_get_weekly, tz_fd_unschedule_all_events, tz_fd_workspace_ready, update_draft, update_messages, upgrade_url, valid_values, verify_photo_url, widget_markup.
* Removed constants: none.

= 3.0.128 =
* Missed-call webhook: the plugin generates the inbound secret and shows it once. Each request is signed with HMAC-SHA256 over its timestamp and raw body, and is refused when it is more than five minutes off or repeated. The X-TZFD-Secret header is removed.
* Personal data erase deletes the booking records that match the requested email address. Client-portal sign-in links and sessions for that address are removed as before.
* Add Booking: the Workspace location picker and its lookup endpoint are removed.
* Vertical packs no longer write FAQ rows. The AI Receptionist tables are removed from this version.
* Celebrant pack: the Marriage Act line is removed from the compliance guidance.
* Minimum WordPress version is 6.6. Tested on WordPress 6.6.2 and 7.1.4.
* Removed the AI booking assistant and the AI setup wizard from this version. Bookings, customers, reminders and reports work without AI. Earlier AI settings and stored chats are kept, not deleted.
* Setup wizard: clearer spacing on every step, plain-language policy questions, one question per row, and a booking page choice.
* Verticals: improved service types, questions and answers for all 65 bundled packs. Unverified facts are now placeholders for the owner to complete.
* Compliance guidance corrected for three packs.

= 3.0.127 =
* Booking submissions are saved under the company that owns the calendar. Requests are refused when the calendar has no valid owner or the active company does not match it.
* Booking-form messages and assistant conversations are limited to the current company's records.
* Chat assistant: photos from a rejected message are deleted from storage, the per-conversation photo limit is enforced before a file is stored, and the site-wide chat bubble no longer appears on any page.
* AI usage records use the token counts reported by the provider when they are available.
* Vertical pack setup keeps saved answers when a details field is left blank, and finishing setup requires the details step.
* Reminders are re-queued after a customer reschedule or a status change.
* Renaming a service is refused when another service in the same calendar already uses that name, before any change is saved.
* Call event storage failures are shown as an administrator notice rather than retried on every page load.
* Client-portal sign-in links are matched to the exact email address.

= 3.0.95 =
Add-on settings now require authorised POST and nonce validation instead of state-changing GET links; selected add-ons are checked against available licensed IDs; administrative writes enforce an aggregate parsed-data byte budget even without a Content-Length header.

= 3.0.93 =
* Verify calendar CRUD database writes; restrict misleading success notices and fail closed on calendar read errors.

= 3.0.92 =
* Restricted industry pack mutations to validated POST requests and rejected malformed request values.
* Prevented forged settings-saved notifications.

= 3.0.71 =
* Complete standalone customer address and notes creation/editing; safely upgrade existing local customer tables.
* Include chosen existing customer in the booking review summary.

= 3.0.28 =
- Customer event staging now refuses non-InnoDB booking tables and fails closed if transactional storage cannot be verified.
* Verify booking/form association before transactional customer-event staging; do not write cross-booking queue events.

= 3.0.24 =

* Harden staging integration probe failure cleanup and collision resistance (development tool only).

= 3.0.22 =

* Verify the queued booking belongs to its form before background notification hooks execute; quarantine mismatches and retry transient lookup failures.

= 3.0.20 =

* Reject malformed required customer rescheduling emails during transaction staging, before booking commit.

= 3.0.19 =
* Correct earlier customer notification retry wake scheduling and recovery on cron registration failures.
* Continue scheduled customer notification processing promptly when more than 50 companies have ready work.

= 3.0.16 =
* Retry transient owner-lookup failures without emitting notification hooks or mail; confirmed tenant mismatches remain blocked.

= 3.0.15 =
* Enforce verified form ownership for interactive dispatch, schedule deferred retries and continue capped background batches.

= 3.0.14 =
* Stage customer cancellation and rescheduling lifecycle hooks transactionally in a tenant-scoped outbox, with bounded retries and crash recovery.
* Require InnoDB storage for customer booking mutations and event staging; release advisory capacity locks on all paths.
* Customer rescheduling email remains direct delivery and is not yet covered by provider-level durable delivery.

= 3.0.11 =
* Capped retrying pipeline notification hooks at eight attempts; operator-scoped recovery and company failure counts. Live provider and database validation remains pending.

= 3.0.10 =
* Customer cancellation now joins the per-form capacity mutex shared with booking intake, approval and rescheduling; stale cancellation writes remain compare-and-swap protected.

= 3.0.5 =
* Explicit request-source validation, identifier-bound SQL, native duplicate-event handling, nullable inbox references and MariaDB regressions.
* Call-event transactions require InnoDB, including the completion outbox when installed. Unsupported storage is refused before writing.

= 3.0.1 =
* Updated Chart.js, protected export entry points and missing-dependency activation, corrected translation and SQL/output checks, and included reproducible build inputs.
* Private export and photo files now fail closed when restrictive permissions cannot be set.

= 3.0 =
* Clean activation notice when Workspace is inactive; slot-holds table installed on activation.

= 2.1.3 =

* Webhook routes (Twilio status and telephony call events) check their signature in the permission step, before the callback runs. They are registered by Scheduling & Enquiries Manager itself; Workspace is optional.
* Fixed: online bookings were saved without their company, so their reminders and follow-ups were never scheduled. They now take the company of the calendar's booking form.

* Use Scheduling & Enquiries Manager as the only shipped source for built-in vertical packs. Custom registered and company-scoped uploaded packs remain supported.

* Readme and help text: corrected the plugin folder name, the uninstall constant (TZ_DELETE_DATA_ON_UNINSTALL) and the product names used for booking features. Compatibility modules are now described accurately.

* Booking form, dashboard widget, status update emails and personal-data labels now name Titan Zero Front Desk where they describe bookings.

* Client portal: a sign-in link can be used only once, even when two requests use it at the same time.

* Cancel and reschedule pages: messages are escaped once, and missing saved-time fields no longer cause PHP notices.

* Public booking form: the captcha value is URL-encoded before the availability pre-check.

= 2.1.1 =

* Use the selected Workspace vertical packs' emergency and urgent indicators in AI receptionist context and rule-based fallback classification, while retaining general safety cues and human escalation.

= 2.1.0 =

* Historical note (superseded in 3.0.52): Scheduling & Enquiries Manager formerly required Workspace; local infrastructure is now introduced.

* Quotes, invoices, payments, coupons and the customer list moved out to Titan Zero Quotes, Titan Zero Invoicing and Scheduling & Enquiries Manager.

* Booking status changes for paid bookings go through TZ_FrontDesk::set_booking_status(), called by Titan Zero Invoicing. Scheduling & Enquiries Manager no longer stores a paid flag.

* Read-only TZ_FrontDesk API: bookings_for_customer, booking_exists and booking_form.

* The generic webhook route (titan-zero-front-desk/v1/webhook/{slug}) and the booking.payment_update_attempted event were removed.

* Table, option, hook and REST names moved from tzfd_ to tz_fd_.

= 2.0.54 =

* Count coupon redemptions by exact stored code so overlapping reference prefixes cannot consume one another's usage quotas; existing codes containing # remain supported.

* Bound legacy calendar access-list decoding by input size and nesting depth.

= 2.0.53 =

* Apply each calendar's user access list to the Services screen, dedicated service creation and service address/location updates.

* Hide calendars the current user cannot manage from the service catalog and creation targets.

* Sync the selected time into the required booking field before the form builder's jQuery validation runs.

* Increase contrast for muted text across Scheduling & Enquiries Manager screens.

= 2.0.52 =

* Reconcile an existing unallocated payment to a matching invoice without deleting or re-entering the payment.

* Allow an unlinked payment to be assigned to a selected invoice; keep booking-linked allocations within their booking and calendar.

* Replace payment deletion with a reasoned, timestamped void that records the WordPress user ID and reopens invoice balances.

* Update payment help and privacy information for the new reconciliation and audit behavior.

= 2.0.51 =

* Keep grouped navigation in the Scheduling & Enquiries Manager workspace and remove duplicate top-level WordPress admin menu groups.

* Remove the separate WordPress menu list from the Scheduling & Enquiries Manager sidebar.

= 2.0.50 =

* Group the Scheduling & Enquiries Manager sidebar into Dashboard, Customers, Schedule, Money, Business Resources, AI, Add-ons and Settings.

* Link each section parent to its primary screen, show that section's pages when it is active, and route the Schedule parent to the calendar.

= 2.0.49 =

* Distinguish database read failures from valid empty results in the calendar, service, customer, quote, pipeline, invoice, payment, dashboard and client-portal screens.

* Preserve saved portal calendar settings and stop page creation when calendar reads fail.

* Report calendar lookup failures in WordPress personal-data export and erasure checks instead of treating them as missing tables.

= 2.0.48 =

* Show an explicit warning when invoice booking-payment reference totals cannot be read, instead of making a database failure look like no payments.

* Keep text truncation and admin initials working when the optional PHP mbstring extension is unavailable.

* Raise label, helper, field and disabled-control contrast across Scheduling & Enquiries Manager admin screens.

* Label legacy admin booking appointment fields as service selection and permit multiple service/time entries on that form.

* Synchronize selected booking times from the calendar widget state immediately after selection and again before validation/submission.

= 2.0.47 =

* Keep text truncation and admin initials working when the optional PHP mbstring extension is unavailable.

* Raise label, helper, field and disabled-control contrast across Scheduling & Enquiries Manager admin screens.

* Label legacy admin booking appointment fields as service selection and permit multiple service/time entries on that form.

* Synchronize selected booking times from the calendar widget state immediately after selection and again before validation/submission.

= 2.0.46 =

* Improve label, helper, field and disabled-control contrast throughout Scheduling & Enquiries Manager admin screens.

* Rename legacy admin booking appointment labels to “Choose service” and allow multiple service/time entries on the admin booking form.

* Synchronize selected calendar slots from widget state immediately after selection and before form validation/submission.

= 2.0.45 =

* Strictly validate typed amounts, accepting correctly grouped values and the configured currency code or symbol while rejecting malformed text, invalid grouping, excess decimal places and non-scalar input. Quote prices and calculated totals must fit their decimal columns.

* Bound payment amounts to the database column range and prevent failed payment reads from being shown as zero totals or an empty payment list.

* Reserve limited coupon uses before saving the discounted booking and remove the reservation when the booking insert is known to have failed.

* Recover escaped calendar JSON safely and show an unavailable message instead of calling the missing legacy JSON class.

= 2.0.44 =

* Serialized invoice payment allocations and invoice edits, status changes, deletion and payment removal with a shared per-invoice lock.

* Reconciled invoice balances from recorded payment allocations, made database read failures fail closed, and blocked voiding invoices with recorded payments.

* Added a service creation form that preserves calendar data and detects concurrent calendar edits.

* Checked the selected portal calendar on both page creation routes; the server-side booking selection and capacity checks remain in the submit path.

* Added direct invoice and payment navigation, repaired resource permissions and loaded portal builder styles on both admin routes.

* Serialized coupon usage checks with redemption writes to enforce usage limits across concurrent bookings.

= 2.0.4 =

* Fixed the Scheduling & Enquiries Manager sidebar icon data URI so WordPress admin reliably displays the receptionist SVG icon.

= 2.0.3 =

* Fixed admin stylesheet screen detection without reading GET parameters.

* Changed the pipeline action invocation to a literal, plugin-prefixed hook name.

* Updated AI privacy-policy wording to describe WordPress AI Client connectors.

= 2.0.2 =

* Migrated AI requests to the native WordPress AI Client. Provider credentials and model routing are managed by WordPress Settings → Connectors; Titan no longer collects provider keys or calls AI vendor APIs directly.

* Updated the setup wizard and AI settings to direct administrators to WordPress Connectors and compatible provider connector plugins.

* Removed legacy front-end code paths that printed script and stylesheet tags inside booking forms. Assets are enqueued through WordPress.

* Enqueued the settings and quote-print stylesheets through WordPress rather than printing styles in page content.

* Updated the minimum WordPress version to 7.0 for the native AI Client and Connectors APIs.

= 2.0.1 =

* Removed the custom CSS editor. Saved custom CSS is no longer output on any page. Saved settings are kept.

* Added nonce and permission checks to admin actions and to public requests that change data.

* Moved inline scripts and styles into script and style files that WordPress loads.

* Removed the upgrade card and the "Powered by AI" line from the booking assistant.

* Updated Chart.js to 4.6.1.

* Documented each external service, including Cerebras, and included readable source for the minified scripts.

* Help page: the list of Settings tabs no longer names Custom CSS or Styles.

* Uninstall removes chat photos and invitation files from the plugin's own uploads folder, and chat photos that version 2.0.0 saved in the uploads root. Other files in uploads are not touched.

* Calendar feed: each date range is cached separately, so a different range no longer shows an earlier one.

* Scheduling & Enquiries Manager admin pages check the edit_pages capability before they open.

* Updated jQuery Validation to 1.22.1.

* Calendar feed and public availability return only the bookings inside the requested date range.

* iCal feed: a daylight saving setting of No is respected, and cancelled and rejected bookings are left out of the attachment.

* Quote links: an unknown or wrong link returns the same 403 response.

* Report screen: removed the Export to CSV button, which had no action.

* Report and admin export forms check a nonce before they change anything.

* Quote approval is refused for drafts, declined or expired quotes, and quotes past their valid-until date.

* Quote PDFs no longer show internal notes, and declined or expired quotes no longer show the approval block.

* The dashboard delete link was removed. It did nothing.

* iCal feed: Australia and New Zealand daylight saving dates are corrected to the Southern Hemisphere rules.

= 2.0.0 =

* New brand graphics throughout: Help page feature cards and workflow overview, Preset Setup flow, trade pack banners, status tags, screen heading icons and the WordPress.org banner and icon.

* Renamed to Titan Zero Front Desk.

* Major release. Adds a client portal (one-time sign-in links, view, change or cancel bookings and quotes), a booking page created as normal WordPress pages, a restructured Scheduling & Enquiries Manager menu, a booking pipeline run by agents with staff approval, and calendar event editing in a new browser tab.

* Safer scripts and Plugin Check fixes, including escaped output on the pipeline screen.

= 1.0.6 =

* Request custom changes, Request Custom Modifications and Free Support now open an email to support@titanzero.io. The Help links pointed to the vendor help site.

= 1.0.5 =

* Safer scripts: the booking form and calendar scripts no longer use eval(). Behaviour is unchanged.

* Direct-access guards added to the two rule classes.

* Readme and package checked against the WordPress.org plugin guidelines.

= 1.0.3 =

* Add-on files are grouped into folders: core, bookings, messaging, quotes and assistant. Core loads first, because it holds the base class the others extend.

* The add-on file list is built by its own class, TZFD_Addon_Loader, which has tests. Folders not on the list are never loaded.

* No change for customers or settings. Every add-on loads and works as before.

= 1.0.2 =

* Booking pipeline restructured into agents. Intake is a worker. The booking check, slot check and approver are specialists. The pipeline manager holds the automatic approval setting and can reject escalated bookings. An orchestrator runs them in order.

* Each agent may only do what its tier allows. A lower-tier agent cannot call a higher one. The tier boundaries are covered by tests.

* The supervisor runs the same steps as a new booking, so bookings it retries are checked the same way.

* No change to what customers see. Bookings are still saved as pending, checked, then approved by staff, or automatically when automatic approval is on.

= 1.0.1 =

* New Pipeline screen under Scheduling & Enquiries Manager. Bookings from the AI assistant are saved to the calendar as pending requests and checked before staff approve them.

* Booking manager checks each request: a valid date and time, not in the past, a service, a name, a contact, and a slot length that stays within one day.

* Jobs check confirms the slot is still free before approval, using the calendar's own capacity lock.

* Staff can approve, reject, or ask for another check. Every state change is logged for review.

* A supervisor runs hourly to retry bookings left in processing and to flag any that stall.

* Fixed: AI assistant bookings were saved as drafts only. They are now created in the calendar.

* Fixed: a slot that is taken now returns a clear message to the assistant so it can offer another time.

= 1.0.0 =

* First WordPress.org release. Independent GPLv2 fork of Appointment Hour Booking 1.5.98 by CodePeople.

* Setup routes: industry presets (65 vertical packs) and an AI setup wizard. Every answer and price is reviewed before anything is installed.

* Quotes built from a job description, with print-ready quote pages and optional PDF export through a rendering service you configure.

* Coupons with expiry dates and usage limits.

* Optional AI booking assistant using WordPress Connectors, and missed-call text-back using a configured SMS gateway.

* Optional webhook for signed booking events, WhatsApp and SMS buttons.

* Add-on settings: every add-on has a settings block on the Add-ons page.

* AI provider credentials are managed in WordPress Settings → Connectors.

* Customers can cancel or move a booking from the link in their email, when the form's copy-to-customer option is on.

* Booking page and client portal, created from Settings. Clients sign in with an emailed one-time link to see and change their bookings and quotes.

* Status update emails go to the customer when an administrator changes a booking's status.

* Every add-on in this version is free.

== Upgrade Notice ==

= 3.0.127 =
Booking submissions are now saved under the company that owns the calendar, and a calendar with no valid owner refuses submissions. Check that each calendar has an owner after upgrading. The site-wide chat bubble no longer appears on any page.
