# Guided booking, cancel/reschedule assistant and lead urgency

Scope: issue #336 (remaining work from #287). All three features are deterministic. None calls a hosted AI model. The guidance rules themselves do not store customer text; the booking form stores the confirmed booking as usual. The optional panel uses a local GET query, so site operators should account for their own access logs.

## Guided booking step

- Code: `includes/class-tzsem-guided-booking.php` (rules, step logic, confirmation token, submit gate) and `includes/class-tzsem-guided-booking-runtime.php` (REST entry point).
- Route: `POST /wp-json/tzsem/v1/guided-booking/step`, parameters `text` and optional `service_id`.
- Behaviour: detects intent with fixed rules. Cancel, reschedule and rebook wording is checked before booking wording, so "reschedule my appointment" never starts a new booking. Returns one of `handoff`, `fallback`, `choose_service`, `confirm_service` or `show_availability`. Service IDs come only from the owner's list.
- Service list: supplied by the `tzsem_guided_booking_services` filter, records of `id`, `name`, `duration_minutes`. The default is empty. With no list, a booking request gets the fallback message and no service is invented. The resource catalogue stores service IDs only, with no names or durations, so the filter is the current source.
- Mounted form integration: `TZSEM_Guided_Booking_Form::boot()` registers the panel on `tzsem_the_form`, and the existing booking handler calls its gate before saving. The panel is **off by default**; the `tzsem_guided_booking_enabled` option/filter is explicit configuration, not mandatory onboarding. The standard booking form works without it. The panel uses a local company-scoped catalogue and the owner-supplied service list; where the service finder is used together, the IDs must agree. The company-scoped reservation snapshot reads stored bookings and active slot holds; an incomplete snapshot refuses times rather than inventing availability. A first guided submit shows confirmation, not a write. Only the existing booking writer can commit after the gate verifies the choice/token.

## Cancel/reschedule assistant

- Code: `includes/class-tzsem-cancel-reschedule-assistant.php`.
- Route: `POST /wp-json/tzsem/v1/cancel-assistant/plan`, parameter `text`.
- Behaviour: classifies the message and returns policy text and a message. A cancel or reschedule request gets the "use the secure link we emailed you" step. Cancel-and-rebook gets a hand-off to staff. Plain enquiries get `not_applicable`. The route never looks up a booking and never returns a change action. A phone number in the text does not authorise anything.
- Policy hours: the `tzsem_cancel_policy` filter (`cancel_notice_hours`, `reschedule_notice_hours`, integers 0 to 8760). Without valid values the text asks the customer to contact the business.
- Ownership: checked by the existing signed-link flows (`TZSEM_Customer_Cancellation`, `TZSEM_Customer_Rescheduling`), not by this stateless guidance route. The guidance route cannot itself cancel or reschedule anything; use the existing signed customer workflow.

## Lead urgency

- Code: `includes/class-tzsem-enquiry-triage-rules.php` and `includes/class-tzsem-enquiry-triage.php`.
- Rules: explicit urgent phrases, complaints, callback requests and expiring dates within 14 days. Negated phrases ("not urgent") do not count.
- Priority override: an administrator can mark an enquiry urgent or not urgent. The override wins over the rule result in both directions. The precedence is `TZSEM_Enquiry_Triage_Rules::effective_urgency()`.
- Alerts: off unless the WordPress administrator explicitly opts in through Enquiries. The versioned `tzsem_urgent_alert_admin_consent_v1` marker records the exact enabled state; legacy `tz_sem_urgent_alert_enabled=1` remains retained but is not administrator consent. Sites upgrading from the old setting must reconfirm; an explicit administrator disable revokes the versioned marker and clears the legacy scalar for rollback safety. Workers and managers retain operational triage access but not sitewide mail configuration. At most one alert per company per 900 seconds (throttle in `alert_decision()`).

## Privacy and consent

- Both REST routes are read-only and write nothing. Their responses are sent with `Cache-Control: private, no-store`. This does not make an operator’s upstream URL/access logs private.
- Both routes need a valid REST nonce (`X-WP-Nonce`, action `wp_rest`). Logged-out visitors can obtain one, so the public booking page can use the routes without a login. Anonymous calls without the nonce are refused.
- Responses contain fixed copy, owner-supplied service names and IDs, and owner-supplied policy hours. Customer text is never echoed back.
- Urgent alerts are opt-in by the administrator. The exact authoritative consent marker is re-read just before the existing mail handoff; a changed/revoked marker suppresses the attempt and does not retry. A mail already admitted immediately before a concurrent administrator change cannot be recalled. An old scalar, malformed marker or unavailable storage never authorizes a new alert.

## Release and backout

- No database schema changes. The administrator confirmation uses the versioned local option described above; it is created only on explicit administrator save. This version never silently mutates a legacy scalar on upgrade. Rolling back to an earlier build that still interprets an ambiguous legacy `1` could restart unverified alerts. Before such a rollback, the site administrator must explicitly disable alerts in the current build (which revokes the versioned marker and sets the legacy scalar to `0`), and verify the saved off state.
- Configuration backout: keep the optional guided panel switched off. The ordinary booking form remains; the REST and form wiring are separate code paths, so removing the REST registration alone does not remove the mounted panel.
- Filters default to empty, so an installation without owner configuration shows fallback and contact wording only.
- The priority-override refactor keeps the stored `urgency_override` values (`urgent`, `normal`, empty). Existing rows need no migration.

## Tests

- `tests/unit/guided-booking-flow-test.php`: intent, step logic, runtime routes (functional, negative, tenant and injection, privacy, nonce permission), cancel assistant entry point.
- `tests/unit/cancel-reschedule-assistant-tests.php` and `tests/unit/guided-booking-test.php`: existing coverage. The submit gate checks cover tampering, missing token, slot taken, unavailable snapshot, tenant mismatch, a token replayed from another company, an off-grid slot, a service swap and a malformed company scope (31 checks).
- Runtime (WordPress) checks cover the submit gate and form wiring: `tests/runtime/guided-booking-runtime-tests.php` and `guided-booking-form-runtime-tests.php`. Both ran in the #647 installed suite (30 and 26 passed, respectively), including cancellation/reschedule handoff. The guided form uses the owner-approved privacy notice recorded in #533 decision 7 (2026-12-13).
- `tests/unit/enquiry-triage-rules-test.php`: negation, throttle, alert consent and priority override precedence.
- CI: `.github/workflows/tests.yml` runs the unit suite and mounted `*-runtime-tests.php` files. The separate exact release candidate still requires #543 certification.
