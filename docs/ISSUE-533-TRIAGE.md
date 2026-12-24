# Issue #533 triage

> **Superseded product terms (23 December 2026):** this is a dated record. Product and plan names in it (for example Titan Central, Supercharged, Front Desk, or Assistant and Agent Team as plans) predate the current Titan Zero five-segment architecture. See [START_HERE.md](../START_HERE.md) for current terms.

Date: 2026-12-13. Base: PR #535 (`claude/wporg-submission-ready`, which carries #534). Fixes: PR #538.
Also read: PR #537 (Central pairing valid for 365 days). PR #536 is not used: it drops "Titan Zero" from the
plugin name, and the confirmed name is "Titan Zero Scheduling & Enquiries Manager" (16 Nov).

Every item in #533 is sorted into one of these:

| Status | Meaning |
|---|---|
| Done | Done on #534/#535, #537 or main. The evidence is named. |
| Fixed in #538 | Fixed or newly tested on the branch of PR #538. |
| Decision | Needs the owner's decision. See the decision list below; each has a recommendation. |
| Live | Needs a live provider, hosted service, pilot site or real browser. Cannot be shown on the CI site. |
| Open | Engineering work with no decision needed that is not done yet. |
| Sign-off | A closing box ("verify all acceptance requirements", "attach evidence"). It closes when the items above it close and the owner signs off. |

CI references are steps of `.github/workflows/tests.yml`. The #535 head (c4fa8be) is green on every job: PHP lint,
standalone harnesses, the WordPress runtime matrix (WP latest on PHP 8.1 to 8.4, WP 6.6 on PHP 7.4 and 8.3, MySQL 8.0),
multisite, DB integration, clean install from the zip, Plugin Check, and upgrade and downgrade from 3.0.128.

## Decisions that need the owner

Each line is one decision and the recommended answer. The owner approved them on 2026-12-13; see "Outcomes" below for what was applied and where each answer came from.

1. **Pairing secret** (#347, #457, `docs/evidence/A2.md`): send the secret back in the pairing response, or never send it and sign the response with the stored secret (main's design, test E5). Recommended: keep main's design; nothing secret crosses the wire.
2. **Legacy AI key on downgrade** (#364): keep the old `tz_sem_ai_api_key` on the site after an upgrade so a downgrade still works, or delete it. Recommended: keep it until uninstall (current behaviour, checked by the upgrade test).
3. **Legacy outbox opt-outs stored with company 0** (#358, `docs/evidence/A6.md`): START cannot clear them, so they block for ever (fails closed). Recommended: move them to company 1 on upgrade, since the plugin has one company.
4. **Licence statement**: `includes/class-tzsem-business-knowledge.php` says GPL-2.0-or-later; the plugin header and readme say GPL-2.0-only. Recommended: GPL-2.0-only in that file too, to match the declared licence.
5. **v3.0.128 release commit** (#445, `docs/evidence/A18.md`): ca912ee or 22dc106 (the trees differ in 43 files; manifests exist for both). Recommended: the commit the published 3.0.128 zip was built from; only the owner knows which zip went to customers.
6. **Guided booking times** (#441, `docs/evidence/A17.md`): no reservation source is wired, so the guided panel shows no times (fails closed). Recommended: keep guided booking off by default in 3.1.0 and build the reservation source from stored bookings next.
7. **Guided booking and cancel assistant privacy wording** (#441): approve the draft in `docs/evidence/A17.md`. Recommended: approve it as written; the assistant stores nothing.
8. **Get-started progress records** (#367 T5 to T7): consent wording, retention ("kept until cleared"), and "conversion" = first booking on or after setup. Recommended: approve all three as they stand.
9. **"Included in this plugin at no extra cost"** (#366 T4): a price claim on the Pro link. Recommended: approve; there is one free plugin and no paid build.
10. **Reports** (#365 D1 to D4, T2 to T7): D1 revenue source, D2 enquiry-to-booking link and first response, D3 who sees saved views, D4 segments. Recommended: D1 settled payments recorded by the plugin, refunds subtracted; D2 an explicit link set when a booking is made from an enquiry, first response = first logged reply; D3 administrators only; D4 by service and location only.
11. **Utilisation** (#365 T5, `docs/evidence/A8.md`): needs a location capacity field. Recommended: an optional "bookable hours per week" per location; the rate stays blank when unset.
12. **Hosted contract operations still answering 501** (#458, `docs/evidence/A4.md`): staff.list, form_fields.list, transaction.list, settings.get. Recommended: keep staff.list and transaction.list at 501 for 3.1.0; settings.get returns an allowlist (business name, time zone, hours, currency) and never secrets; form_fields.list returns name, label, type and required only.
13. **Approved agent calls count twice** toward the hourly ceiling (#411, `docs/evidence/A14.md`): once when queued, once when run. Recommended: count an approved call once. Not changed, because it loosens a safety limit.
14. **Agent executor** (#411): approved calls end as `not_implemented` locally. Recommended: execution stays with the hosted service; no local executor in 3.1.0.
15. **Bulk policy and recurring series wiring** (#363 T2, T3, `docs/evidence/A7.md`): the code and tests exist, no admin screen or REST route calls them. Recommended: leave them unwired in 3.1.0.
16. **Multi-location decisions** (#369 D1 to D4, T2, T5). Recommended: check the location again at booking commit and refuse an archived or unknown location (fail closed), as the location API already does.
17. **AI connector log retention**: default 30 days. Recommended: keep 30 days.
18. **Readme line** "This is a new plugin, not an upgrade. Do not install it over Appointment Hour Booking or Titan Front Desk". Recommended: keep it; it stops a double install.
19. **Sign-offs**: the production-readiness assessments (#364, #389, #430, #462), the named security reviewer for the legacy AI removal (#429, #430), and `docs/AGENT-GATEWAY-SECURITY-REVIEW.md`. These are the owner's to sign.
20. **Pass 03 candidate zip** (#444, #445): not in the repo. Only the owner can supply it; the three-way comparison waits on it.

## Outcomes (owner approval, 2026-12-13)

The owner said to apply these, using any answer they had given earlier first. Where an earlier answer exists it is named.

1. Pairing secret: never sent back, the reply is signed. Already the code on main. Consistent with the owner's #347 answers of 2026-11-18 and 2026-11-22 (per-site secret issued at pairing).
2. Legacy AI key: kept until uninstall. Owner decision of 2026-12-09 (commit 00447df).
3. Company-0 opt-outs: no migration added. The owner said on 2026-12-13 that no site runs the plugin yet, and opt-outs now need a company, so no company-0 rows can exist.
4. Licence: `class-tzsem-business-knowledge.php` and `class-tzsem-business-facts-answer.php` now say GPL-2.0-only.
5. Release commit: still the owner's.
6. Guided booking: off by default (already the code). The reservation source from stored bookings and holds is built (PR #545).
7. Guided booking privacy text: the A17 draft is shown under the guided panel and added to the privacy policy text.
8. Get-started records: consent wording, "kept until cleared" and the conversion definition approved as they stand.
9. Pro link: the neutral wording from A9 ("A screen in this plugin, on this site. No registration is needed.") is kept, with no price claim, because paid AI upgrades exist (owner note of 2026-11-18).
10. Reports D1 to D4: definitions approved as recommended and built in PR #547: enquiry-to-booking link, first logged reply, conversion by lead source, median first reply, saved views for administrators, customers by service and location. T4 revenue shows a note instead of a figure, because the plugin records no payments (D1 counts only payments the plugin records).
11. Utilisation: optional "bookable hours per week" per location (1 to 168), and a utilisation section in the booking report that stays blank when unset.
12. Hosted 501 operations: settings.get (business name, time zone, currency) and form_fields.list (name, label, type, required) now answer; staff.list and transaction.list stay 501.
13. Approved agent calls: counted once toward the hourly ceiling.
14. Agent executor: hosted service only; no change.
15. Bulk policy and recurring series: left unwired in 3.1.0; no change.
16. Locations: rechecked at booking commit and refused when archived or unknown (already the code).
17. AI log retention: 30 days, owner decision of 2026-11-18 on #348; the AI disclosure now reports it.
18. Readme line: kept. Matches the owner's 2026-12-13 note that this is a new submission under a new slug.
19. Sign-offs: still the owner's.
20. Pass 03 zip: still the owner's.

## Item by item

### #334
- A18 oversell through the public form: **Done**. CI step "Oversell prevention and customer cancel end to end over HTTP" (6 PASS on #535).
- B13 cancel and reschedule end to end: **Done**. Same step: customer-cancel 12 PASS, customer-reschedule 18 PASS.
- PHP, WordPress and multisite matrix: **Done**. CI runtime matrix above, including PHP 7.4.
- Threat model, tested downgrade, readiness report: threat model **Done** (`docs/THREAT-MODEL.md`, `docs/THREAT-MODEL-AND-READINESS.md`); downgrade **Done** (upgrade step, 36 PASS); readiness report **Sign-off** (decision 19).

### #358
- CI and runtime evidence for missed-call: **Done** (`docs/MISSED-CALL-EVENTS-357.md`, runtime section 1 to 9).
- Reply tests (opt-in, STOP, START, forged, replay, cross-tenant): STOP and START on the missed-call route **Fixed in #538** (they now reach the shared outbox opt-out; runtime section 10). Forged and replay **Done** (http-auth-tests.sh, replay-concurrency-test.sh). Live provider retries and double-send on a real provider **Live**.
- SMS and telephony charges: **Live**.
- Optional hosted draft for owner approval: **Live** (hosted service).
- Functional, negative, security, tenant tests: **Done** for the local paths (runtime sections, A6); provider side **Live**.
- Legacy company-0 opt-outs: **Decision** 3.

### #360, #362, #440, #451, #456, #347 closing boxes
- **Sign-off**. #362 T-items are recorded in `docs/evidence/A7.md`; #456 endpoint wiring is under #452 below.

### #363
- Breakdown placeholder: **Done** (T1 to T3 are the breakdown).
- T1 bulk policy paths: **Done** (#377, standalone footer from #460, merged).
- T2 bulk policy wiring, T3 recurring series: code and tests **Done** (A7); wiring **Decision** 15.
- Implement, test, link, verify: **Sign-off**.

### #365
- T1 lead source per enquiry: **Done** (A8, report screen).
- T2, T3, T4, T6, T7: **Done** in PR #547 (Decision 10). T4 shows a note until the plugin records payments.
- T5 utilisation: booked minutes **Done**; rate **Decision** 11.
- T8 permission and regression tests: **Done** for the new paths (A8).
- T9 and closing boxes: **Sign-off**.

### #366
- Breakdown: **Done** (A9).
- T4 Pro wording: **Decision** 9.

### #367
- Baseline, implement, test: **Done** for T1 to T4 (A9). T5 to T7 **Decision** 8.

### #368
- PR #399: **Done** (merged).
- Verify: **Sign-off**.

### #369
- T2 booking-commit check: **Decision** 16.
- T3 source diff against v3.0.128: **Done** (`docs/provenance/MULTI-LOCATION-SOURCE-DIFF-369.diff`).
- T4 migration test with location data: **Done** (upgrade step, location registry checks).
- Uninstall removes the location options: **Fixed in #538** (test proves the uninstaller prefixes cover them).
- T5 decisions: **Decision** 16.

### #371
- Live Titan account and billing: **Live**.

### #372 and #423 (the same list; #372 items moved to #423)
- In-dashboard pairing, plans, entitlements: pairing code screen **Done** (A3, #409); live plans and prices **Live**.
- Downgrade journey test: local fixtures and contract tests **Done**; hosted downgrade **Live**.
- Connect, disconnect, revoke status: **Done** (A3: status row shows only paired or not paired, no secret).
- Hosted Assistant multi-turn with real slots: **Live**.
- Hosted Agent Team role tests: **Live**.
- Migrate former Pro features: **Done** (`docs/migration/FORMER-PRO-MIGRATION-AUDIT.md`).
- Reconcile bootstrap, ledger, manifest: **Done** (`docs/provenance/`, `docs/RELEASE-BUILD.md`).
- Titan website funnel: **Live** (outside this repo).
- Plugin Check run on the single plugin: **Done** (CI Plugin Check job, 0 errors).
- #45 engineering plan: **Done** for the plugin side; pilot cost **Live**.

### #389
- A18 and B13: **Done** (see #334).
- Full authorisation review: **Done** in this pass. All 46 admin-post handlers check a capability and a nonce on entry (directly or through `guard()` / `guard_connector_request()` plus `check_admin_referer`). The public no-privilege handlers check a nonce and a token. All 18 REST routes have a permission callback: capability plus company, a `wp_rest` nonce, or a signed HMAC request. The cancel assistant endpoint is public, returns fixed text and checks an HMAC token. No defect found. Superglobal reads: `docs/evidence/P15.md` (0 unsafe).
- Privacy export and retention for legacy AI records, rollback and multisite: single site **Done**; multisite upgrade across two sites **Fixed in #538** (new CI step).
- Threat model, diff, downgrade, readiness: see #334.
- Attach evidence: **Sign-off**.

### #402
- Smart reply preview, edit and send, metering: **Done** (A11, `class-tzsem-ai-smart-reply-screen.php`); live gateway metering **Live**.
- Conversation summaries screen: **Done** (A12, `class-tzsem-ai-summary-screen.php`).
- Summary tests (export, erase, cost, sources): **Done** (A12).
- Monthly insights over HTTP: script existed but CI did not run it; **Fixed in #538** (new CI step, `monthly-insights-http-tests.sh`).
- Translation settings screen: **Done** (A12, `class-tzsem-ai-language-settings.php`).
- Multilingual runtime test: **Done** (A12).
- AI-guided setup suggestions: **Done** (A13; CI ai-guided-setup runtime 29 PASS).
- #40 breakdown: **Done** (A13).
- Setup tests (roles, step recovery, accessibility): roles and unknown-step recovery over HTTP **Fixed in #538** (`http-auth-tests.sh`); Get started link **Fixed in #538** (setup-page runtime 3c). Browser accessibility pass **Live**.
- Tests with CI evidence: **Done** (CI on #535).

### #411
- Specialist roles and hosted integration tests: **Live**.
- Approval queue: **Done** (A14).
- Executor: **Decision** 14. Double count: **Decision** 13.
- Approvals in AI Services view: local controls **Done**; hosted orchestration **Live**.

### #420
- Name-only public booking POST: script existed but skipped the POST when the calendar asks for a security code, and CI did not run it. **Fixed in #538**: it answers the security code the way a visitor does (as the oversell script does) and runs in CI.

### #428
- A18, B13: **Done**. PHP 7.4: **Done** (WP 6.6 on PHP 7.4 in the matrix).
- Reminder dispatch against a real transport: **Live**.
- Acceptance, malicious-input, tenant and outage tests (#149, #173): **Done** for the local surface (runtime suites, `docs/PRODUCTION-READINESS-REMAINING-149.md`).

### #437
- Answer Box deep link and handoff on the live page: **Live** (needs the site's booking URL filter).
- Answer Box in a real browser: **Live**.
- Shared hosted AI budget on the fallback: **Done** for the local boundary (A15, 20 PASS); hosted budget **Live**.
- Business knowledge adapter: **Done** (`docs/BUSINESS-FACTS-ADAPTER-437.md`).
- Knowledge builder XSS and editor permission over HTTP, weekly FAQ review and cost report: script existed (A16) but CI did not run it; **Fixed in #538** (new CI step, `knowledge-builder-http-tests.sh`).
- Live proxy checks: **Live**.
- CI evidence: **Done** with the step above.
- Outdated approved content: **Done** (#436, 180 days, PR #483).

### #441
- Guided booking wired to the form with confirmation: **Done** (A17); times **Decision** 6.
- Named defect: **Done** (A17, unkeyed confirmation token replaced with HMAC).
- Privacy wording and release notes: release note **Done** (`docs/GUIDED-BOOKING-440-RELEASE-NOTE.md`); wording **Decision** 7.
- Functional, negative, security, tenant tests: **Done** (A17).

### #444
- Pass 03 comparison: **Decision** 20.
- 15 removed files: **Done** (#443 closed with the owner's removals).
- External-service disclosures, consent, Plugin Check for the AI surface: **Done** (`docs/WORDPRESS-ORG-READINESS.md`, CI Plugin Check).
- AI fixtures and matrix (multisite, update, rollback): **Done** (CI matrix, upgrade steps).
- Human confirmation for booking actions: **Done** (contract write operations answer approval_required; guided booking confirmation).
- Cross-tenant, offline, over-quota, removal checks: **Done** (runtime suites, A19).
- Pilot costs and rates: **Live**.
- Tests with CI: **Done**.
- Missing CI jobs (Plugin Check, fresh install, upgrade, booking, permissions): **Done** (all are CI jobs now).
- First CI run URLs and branch protection: CI runs **Done** (PR checks); branch protection is a repository setting for the owner.
- Release gate evidence: **Sign-off**, pilot cost **Live**.

### #445
- No bundled AI execution: the owner said to leave the legacy AI removal out (2026-11-18). No action.
- AI removal acceptance: depends on the above. No action.
- Plugin Check warnings: **Done** (A18 and P1 to P15 fixed rows; CI Plugin Check job passes with 0 errors).
- Licence and provenance: provenance **Done** (`docs/PROVENANCE-RECORD.md`); GPL text byte check against gnu.org **Live** (the host is blocked from this session; LICENSE.txt sha256 edaef632cbb643e4e7a221717a6c441a4c1a7c918e6e4d56debc3d8739b233f6); licence mismatch **Decision** 4.
- SHA-256 manifests: **Done** (PR #361 merged; both v3.0.128 candidates in `docs/provenance/`); which one is the release **Decision** 5.
- Three-way merge plan with Pass 03: **Decision** 20.
- No loss of booking, cancel, reminders, logs, data, hooks, exporter, credits: **Done** (upgrade step byte-identical checks; readme Credits).
- Fresh install from the zip and the matrix: **Done** (CI clean install job, matrix).
- Readme, screenshots, WCAG, performance: readme **Done**; WCAG review and screenshots **Live** (real browser).
- Final readiness report: **Sign-off**.

### #447
- Onboarding import outage: **Done** (A19, 13 PASS).

### #450
- Setup wizard: **Done** on #534; tests for the Get started link, roles and step recovery **Fixed in #538**.

### #452 and #457
- Pairing adapter against Central: **Done** as far as the decided contract (#456 endpoint decided, #537 365-day validity); wiring the decided URL and the live run **Live**.
- Admin connect and disconnect screen: **Done** (A3, #409).
- Company UUID on hosted requests: **Live** (hosted contract).
- Pairing-code flow: **Done** locally (CI pairing tests); secret handling **Decision** 1.
- Priced cost report: **Live** (needs Titan unit prices).
- Hosted cost and token measurements: **Live**.
- Local booking with the proxy off or quota used up: **Done** (A19 outage, runtime proxy-off checks, A18 oversell through the public form).
- Plugin Check warnings: **Done** (see #445).

### #458
- Hosted downgrade data, handshake, hosted server side, live booking tool call, hosted sandbox: **Live**.
- Contract handlers: booking.list, booking.get, report.summary **Done** (A4); the four 501 operations **Decision** 12.
- Matrix for the contract route: **Done** (CI matrix runs the runtime suite, which covers the route). The service-contract HTTP script still runs only in `run-wp-runtime.sh`, because CI does not provision a contract key: **Open**.
- Hosted readiness: **Sign-off**.

### #462
- Disposable sites across versions: **Done** (CI matrix).
- Clean install and upgrade with bookings and AI history: **Done** on WP latest; the upgrade step runs on one version only: **Open** (no decision needed; it would repeat the upgrade job per matrix entry).
- End to end on the upgraded site: **Done** on a fresh site; on the upgraded site **Open** (same follow-up).
- Rollback and migrations doc: **Done** (`docs/RELEASE-3.1.0-ROLLBACK-AND-MIGRATIONS.md`).
- Automated tests: **Done**.
- Evidence and readiness: **Sign-off**.

### #463
- A18 through the public form: **Done**.
- Reschedule end to end: **Done** (customer-reschedule-http, 18 PASS).

### #504
- **Done** on #534 (A9); closing boxes **Sign-off**.

### Still owner-decided
- #364: **Decision** 2 and 19.
- #430 multisite cross-site upgrade: **Fixed in #538** (second network site seeded, upgraded and read back after the downgrade). Readiness sign-off **Decision** 19.
- #347: **Decision** 1.
- #400 T3 to T6 tests: agent-proposed defaults are recorded on #400; tests for T3 to T6 **Open**.

## Changed in PR #538

1. `addons/messaging/missed-call.addon.php`: STOP and START now also write the shared outbox opt-out and the contact record, with the same number format as the replies route. A failed write releases the signature claim and answers 503, so a provider retry is not lost. A number already opted out on the shared list is not texted.
2. `tests/runtime/runtime-tests.php` section 10, and two required checks in CI.
3. `tests/runtime/setup-page-runtime-tests.php` section 3c (Get started links the setup wizard).
4. `tests/unit/uninstall-lifecycle-test.php` (location options are removed on uninstall).
5. `tests/runtime/http-auth-tests.sh` (setup wizard: admin 2xx, subscriber 403, signed-out refused, unknown step falls back to step 1 with no raw markup).
6. `tests/runtime/public-booking-name-http-tests.sh` and its state helper: answer the security code as a visitor does.
7. CI: the name-only booking, knowledge builder and monthly insights HTTP scripts run, gated on FAIL lines, exit status and required checks.
8. `tests/runtime/upgrade-from-3.0.128.sh`: with `UPGRADE_MULTISITE=1`, a second network site is created, seeded, upgraded and read back after the downgrade. A new CI step runs it.
