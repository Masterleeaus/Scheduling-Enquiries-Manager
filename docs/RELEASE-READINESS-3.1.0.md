# 3.1.0 release readiness report and threat model (#533, for #543)

> Engineering evidence updated 2026-12-23. The original candidate tables and measured diff are retained as history, not proof for a different ZIP. The safe follow-up below does not activate paid sales, managed AI, quote handoff, voice expansion or the default-off local waitlist. The implemented Free boundary remains local; the owner-approved shared managed-plan policy needs its separate implementation and release gates. Current photo containment and data-rights gates are in [PHOTO-STORAGE-RELEASE-GATE.md](PHOTO-STORAGE-RELEASE-GATE.md).

Recorded 2026-12-23 by agent 5 (Claude). This is an engineering record of the Free plugin release candidate. It is not
owner acceptance, WordPress.org approval, a security audit or a release. Jason's own steps (accept #609, the release
go-ahead and the WordPress.org submission) stay with him.

It replaces, for 3.1.0, the November records in `THREAT-MODEL.md`, `THREAT-MODEL-AND-READINESS.md` and
`RELEASE-READINESS-340.md`. Those stay as history.

## 1. Earlier candidates (historical)

| Item | Value |
|---|---|
| Source commit | `9516416` (main after PR #622) |
| Version | 3.1.0 (plugin header, `readme.txt` Stable tag, release metadata check 17/17) |
| Requires | WordPress 6.6, PHP 7.4. Tested up to 7.2 |
| Licence | GPL-2.0-only. `LICENSE.txt` sha256 `edaef632cbb643e4e7a221717a6c441a4c1a7c918e6e4d56debc3d8739b233f6` |
| Candidate ZIP, CI builder (`tools/release/build-zip.sh`) | sha256 `e2882b3a530606cc8c6c1b5070de5a8116f7543ade81bd1c38b6a18590bb44b9` |
| Same ZIP rebuilt locally from `9516416` | sha256 `e2882b3a…bb44b9`, identical to CI |
| ZIP from the documented builder (`scripts/build-package.sh`) | sha256 `7d070628e6f553ed8b09594817700cc7fa04b16efc3916e6909c6f64487bb959` at `9516416` (old builder settings); it now gives the CI builder's hash, see open item 3 |
| Files in the ZIP | 814, one top folder `titan-zero-scheduling-enquiries-manager/`, `unzip -t` clean, no tests, docs, scripts, `.md`, `.sh`, `.yml` or `node_modules` |
| CI run | [Tests run 51206440593](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51206440593): 22 of 22 jobs passed |
| Candidate with this PR's photo upload fix (head `f2b9ccb`) | ZIP sha256 `8763613973d894326b29e766b10383b041b4b3569d18c05badbccedbfc24f60f`, [run 51212263075](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51212263075): 22 of 22 jobs, Plugin Check 0 errors and 0 warnings |

The earlier CI builder stamped a fixed file time. Reproduction must also use the same ZIP timezone and tooling. Confirmed after the historical merge: on
main `3159113` the [clean-install job](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51215255297/job/158192427728)
printed the same `8763613973d894326b29e766b10383b041b4b3569d18c05badbccedbfc24f60f` (upgrade checks 93 passed, 0
failed), and a local build of `3159113` matched in the same environment. That historical hash is superseded by the newer source.

The two builders pack the same 814 files with identical content (checked with `diff -r` on both extracted trees). Their
archive hashes differ because they stamp different file times (fixed 2026-01-01 against the commit time) and use
different compression levels. CI installs, browser-tests and Plugin-Checks the archive from `tools/release/build-zip.sh`,
so that archive and its hash are the candidate. See open item 3.

## 2. Current engineering evidence and release gates

### Historical verified main 3344334, refreshed 2026-12-24 by agent 5 (Claude)

Main `3344334` (after #657, #671, #672, #674, #678 and #679), [Tests run 51553126998](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51553126998): 22 of 22 jobs passed.

| Check | Result on `3344334` |
|---|---|
| Release ZIP (`tools/release/build-zip.sh`, `TZ=UTC`, default fixed time) | sha256 `42210e9f17d07787d4d7407a0234b0e8798d5ace23734ff58a2dc624ca806b6f`, 827 files. The [clean-install job](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51553126998/job/159330257200), the [Plugin Check job](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51553126998/job/159330257260) and a local build printed the same hash |
| Plugin Check | 0 errors, 0 warnings (the 8 static advisories listed below were among the 19 warnings cleared by #671) |
| Clean install of that ZIP, fresh and upgraded | Upgrade 3.0.128 → 3.1.0 → 3.0.128: 97 passed, 0 failed, 0 gaps. Oversell 6/0, customer cancel 13/0, customer reschedule 21/0 |
| PHP debug log | Every WordPress job (7 runtime, 5 multisite, screen check) runs with `WP_DEBUG_LOG` and now fails on any PHP fatal or warning from the plugin (#662, #672, #674). In this run all 13 logged 0 plugin entries: no fatal, warning, notice or deprecation |

This records the exact earlier source; it is not the current release ZIP. The ZIP hash changes with every plugin change, so the release takes its hash from the clean-install job of the exact run it ships.

### Subsequent verified candidate evidence (24 December)

- Exact production `04b078f1` ZIP `b007dd75bed7026ee9a5f1bfa1f80dcfd0482e89e38ac5c75400425813087576` passed expanded [fresh and upgraded diagnostics 51547456655](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51547456655): 22/22 hosted jobs, 47 screens each with zero findings, upgraded/back 462/462 with zero gap, clone external WordPress/Titan/DNS/IPv4/IPv6 attempts zero, and zero PHP warnings/fatals/notices/deprecations. This does not certify later production source.
- #678 and #679 respectively passed all 22 jobs plus Smart browser and actual Plugin Check 0 errors/0 warnings. All seven installed configurations on #679 passed 55 setup and 6 independent-connection lock-loss checks, including no recreation of revoked history.
- #680 exact source `66b42e23` merged into `eff5aef`, [Tests 51553256764](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51553256764) 22/22; exact ZIP `dfd57551dbe700091ec88842e90adf606b031c3c4c2837c989d107f025d6f73b` printed by both clean-install and Plugin Check, report 0 errors/0 warnings. Seven real WordPress configurations each portal CSRF22/0 and IP21/0 (301 checks); independent database winner/stale loser, no mail or HTTP.
- #682 exact refreshed source `3683fcdb` merged as `c0826f89` with no file difference. [Tests 51559033015](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51559033015) passed 22/22; Plugin Check reported 0 errors/0 warnings, and screen-check reported 47 screens with zero findings. The clean-install job and [Smart setup browser 51559033000](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51559033000) recorded ZIP `ad93887be82d7b1bee78697dbc96b3b2d127466dc6efa21acf3c33a26b0d5e78`; upgrade/back passed 97/97, zero gaps. The generated bundle matched its source and both real local form-builder loader browser fixtures passed with zero browser network attempts or JS errors. This removes the uncertain inherited executable serializer and restores mapped notices; it is not an independent legal audit or final expanded/connected certification.
- #683 follow-up updates disclosure wording and shared UTC archive normalization. Repository main `8ff33bf4734b13c65b2e83940f77ca86b6d68a80` is the earlier exact Free source verified below; its result remains historical for the current archive.

### Earlier exact standalone and connected Free engineering evidence (historical archive; native-wide/deployment/release pending)

Exact repository source `8ff33bf4734b13c65b2e83940f77ca86b6d68a80`, diagnostic head
`caa16cc34501a016a5c843c9106494feb42c74ae`. The diagnostic differs from source by nine CI/test paths only;
no packaged source differs. [Tests 51564687778](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51564687778)
completed 22/22, including the following exact archive verification.

| Gate | Observed result |
|---|---|
| Earlier repository source and exact package SHA-256/member count | SHA-256 `c821dafb3ea3ef58e92b489fcd4383860427a85a3ccd0bc5675ab2266693f2f1`, 828 members |
| Hosted clean-install/upgrade and full matrix; actual Plugin Check | 22/22; [Plugin Check 0 errors/0 warnings](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51564687778/job/159370317031) on the same ZIP |
| Reproducibility under UTC and Australia/Melbourne; build wrapper and provenance/source checks | [Cross-timezone and wrapper check](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51564687778/job/159370317101) printed the same ZIP SHA-256; earlier exact serializer removal/source and packaged notice checks retained |
| Expanded same-ZIP fresh/upgraded installed Free journeys | [Job 159370317156](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51564687778/job/159370317156) PASS both stages: portal CSRF 22/0 each, seven no-JS setup opt-in/clear markers each with zero observed browser external requests, 47 screens/0 findings each, PHP fatal/warning/notice/deprecated 0 each, original stage DB unchanged each. Upgrade 3.0.128 → 3.1.0 → 3.0.128: 471 passed, 0 failed, 0 gaps |
| External network isolation in both installed Free clone stages | Zero external WordPress/Titan HTTP/transport attempts, zero DNS UDP/TCP and zero non-loopback IPv4/IPv6 rejected attempts. Loopback fixture/core/CLI control traffic is separate, not described as zero all HTTP. This is isolated disposable verification, not live-site traffic certification |
| Exact plugin/native signed connected booking catalogue, submission and recovery; no local fallback for an unresolved connected request; standalone Free works independently after disconnect | [Diagnostic #477 run 51571337490, job 159390532096](https://github.com/Masterleeaus/Titan-Zero/actions/runs/51571337490/job/159390532096) PASS against the identical ZIP and native source pin below |
| Native-wide launch/deployment and real hosting/photo operator prerequisites | Pending separately; no deployment or live verification |
| Owner release decision and WordPress.org submission | Not performed; one explicit release decision after the remaining applicable prerequisites, not per-task approval |

**Exact connected Free diagnostic.** Native repository main `5390aac563831475b65c6ecffa83a4ef0a3989b3`,
diagnostic `095ca37d235abca730406ca70eb9ba0bf2b7d579` (only four CI/test paths from native main), plugin
`8ff33bf4734b13c65b2e83940f77ca86b6d68a80`. Both source refs were still current when verified. The hosted
loopback diagnostic rebuilt and installed SHA-256 `c821dafb3ea3ef58e92b489fcd4383860427a85a3ccd0bc5675ab2266693f2f1`,
identical to the standalone Free acceptance archive. Actual disposable WordPress and native PostgreSQL verification:

- Exact ZIP public browser rendered controls, selected the offered slot and reloaded (no submission in that browser subcheck).
- Actual WordPress HTTP sent one signed-shaped unconfirmed request without a native receiver; no local booking was written.
- Actual administrator signed Free pairing and reviewed form mapping; public POST with deliberately lost reply recovered via AJAX. Exactly one scoped native booking and receipt remained after exact retry; replay and revocation were refused, with no local booking row or mail attempt.
- After disconnect, the unmapped local form created and rescheduled once, the mapped form was retained, no WordPress HTTP/Titan transport attempt occurred and the native receipt was unchanged.

The diagnostic restricted the PHP/browser fixture UID to loopback using OS egress controls, and the native
Node writer used a test-only loopback fetch guard. No model or provider call or production data was used;
this is not an unrestricted global OS/network-counter certification, live connection or paid admission proof.

Standalone and connected Free repository/package engineering acceptance were verified at these exact historical pins; they do not certify the newer readme archive or current native source.
Native-wide launch, hosting/deployment and live operator prerequisites remain separate and pending. Paid
sales, managed AI, Stripe settlement, quote sharing, provider acceptance and other held optional capabilities
remain outside this Free proof. One explicit owner release decision and submission steps still remain;
no live deployment, WordPress.org approval or public release is claimed.

### Current exact standalone and connected Free engineering evidence (native-wide/deployment/release pending)

Repository source `1e5cfc5fe1f4757bf82b1143de090b76dec7397e`, plugin tree `2f02a16ec717e832b59e0f1af58539d3d26d5243`, and test-only head
`7e4060ac9a2235de66d74fb4feb64b6854b2574c` (11 CI/test paths only with identical packaged plugin tree). Current 3.1.0 ZIP SHA-256
`8cf0ab5882f2890af5b283a00218593470ea0d2ff51279270fffcc773622375b`. The only packaged change since the prior connected proof is readme wording:
controlled 3.0.128 migration versus unrelated forks, no promise of cross-slug auto-update, and private photo-storage
operator guidance. Consent, paid disclosures, runtime and version are unchanged.

| Gate | Observed result |
|---|---|
| Complete exact hosted matrix | [Tests 51576921048](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51576921048): 22/22 passed |
| Same exact ZIP and actual Plugin Check | [Expanded clean-install/upgrade job 159410599326](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51576921048/job/159410599326) and [Plugin Check job 159410599343](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51576921048/job/159410599343): same SHA-256, 0 errors/0 warnings |
| Fresh and upgraded standalone installation | Each clone passed the required local suites, no-JavaScript owner setup POST/opt-in/off/clear, 47 screens/0 findings, zero PHP fatal/warning/notice/deprecated, and original source DB unchanged |
| Actual Answer Box (#627) | Each clone seeded an approved local FAQ using its real owner authority and tracked booking/enquiry pages; no-JavaScript keyboard approved answer, mobile/tablet width, uncertain/sensitive question refusal, actual tracked booking/enquiry link navigation, zero observed external browser requests |
| Network-denied standalone Free | 20 measured clone phases each reported zero external WordPress/Titan attempts; DNS UDP/TCP and IPv4/IPv6 non-loopback rejected attempts zero, separate loopback core/CLI controls not counted as external |
| Upgrade and rollback | 3.0.128 → 3.1.0 → 3.0.128: 478 passed, 0 failed, 0 gaps. No unsolicited background WP-Cron in the deterministic upgraded HTTP fixture; temporary cron configuration restored absent |
| Current exact plugin/native connected Free | [Diagnostic #477 run 51581508237, job 159424423341](https://github.com/Masterleeaus/Titan-Zero/actions/runs/51581508237/job/159424423341) PASS against the same new ZIP and current native source pin below; earlier c821 evidence remains historical |
| Hosting/operator, native-wide and release gates | Separate; private photo storage, actual production deployment, paid/Stripe/provider/quote activation and WordPress.org submission not performed |

#627 is closed within this bounded local acceptance; the optional guided panel remains disabled by default and
no new settings switch or activation was introduced.

**Current exact connected Free diagnostic.** Native repository main `f6d98dbd49071e4dc023415ce85201f564310590`, diagnostic
`9f6747cd43bc58873eabd0a63ffe9d98288f9354`, plugin main `1e5cfc5fe1f4757bf82b1143de090b76dec7397e`. Both repository source refs were still current when verified.
The hosted [diagnostic #477](https://github.com/Masterleeaus/Titan-Zero/actions/runs/51581508237/job/159424423341) rebuilt and installed SHA-256
`8cf0ab5882f2890af5b283a00218593470ea0d2ff51279270fffcc773622375b`, identical to the current standalone Free archive. Four actual disposable installed stages passed:

- `INSTALLED_WP_PUBLIC_BROWSER_READY`: exact ZIP form rendered controls, selected an offered slot and reloaded; no submission or CAPTCHA interaction in that browser subcheck.
- `INSTALLED_WP_TRANSPORT_OK`: actual WordPress HTTP sent one signed-shaped request; it remained unconfirmed and wrote no local booking. This subcheck had no native PostgreSQL receiver.
- `INSTALLED_WP_NATIVE_PG_PUBLIC_OK`: actual owner signed Free pairing and reviewed mapping, public POST with lost response then recovery AJAX. Exactly one scoped native booking and receipt after exact retry; replay/revocation denied; no local booking rows or mail attempts.
- `INSTALLED_WP_POST_DISCONNECT_LOCAL_OK`: unmapped local booking created and rescheduled once, mapped form retained, zero WordPress HTTP/Titan transport attempts, native receipt unchanged.

The PHP/browser fixture UID used scoped OS loopback-only egress controls and the native Node writer used a test-only
loopback fetch guard. This is not unrestricted global all-process OS/network-counter certification, production
connection, provider, model, paid, Stripe or quote-sharing proof. Standalone and connected Free engineering
acceptance are verified at these exact pins; native-wide launch, live hosting/operator prerequisites and public
submission remain separate. One explicit owner release decision remains separate from routine engineering verification.

### Earlier follow-up evidence (historical; superseded for the current ZIP)

**Not launched.** PR #633 merged to main `afce33f0ab29d16ca6e53f9f37d8c079342d7830`,
tree `ee494feb117b5a1793ae8ad995427bfb593b1abc`. Its exact hosted [Tests run 51258624226](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51258624226)
passed 22/22 and [Smart setup browser run 51258624230](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51258624230) passed.
The already-merged #640 paid-no-voice boundary test is retained byte-for-byte. The later safe follow-up remains a
separate candidate requiring its own hosted checks and review.

- **Consent wording resolved on main.** The localized default enquiry statement in `includes/class-tzsem-lead-intake.php`
  is the owner's approved wording: “I agree that this business may use the details I provide to receive, manage and
  respond to my enquiry, including contacting me about it. This does not sign me up for marketing.” The existing
  consent checkbox and owner override remain, and the configured WordPress privacy policy is linked when available.
  This is enquiry consent, not marketing enrollment.
- **Photo containment and privacy export updated.** Local photo booking refuses without a verified dedicated storage
  directory configured outside the webroot, WordPress installation and uploads tree. Connected photo submissions refuse
  rather than silently discard attachments. Genuine PHP uploads are copied and verified privately without general
  media-upload filters. An uncertain database or receipt outcome retains recoverable bytes instead of reporting success.
  The WordPress privacy exporter includes bounded verified original Base64 bytes and digest. Scoped erase and opt-in
  uninstall fail closed when storage cannot be safely erased. Existing public-root stores require deliberate
  administrator remediation and verified no-public-alias configuration; see the photo-storage release gate.
- **Plugin Check evidence.** The merged #633 report contained five missing translator-comment errors and eight
  warnings (report-only CI). The independently repeated comment-only correction on the same official Plugin Check
  2.2.0 scanner changed five errors to zero; the eight existing warnings were unchanged. Four further translator
  comments in the follow-up's dormant waitlist source were added after the same i18n sniff reproduced those errors.
  The repeat sniff on all 23 changed PHP source paths reported zero errors. The complete official Plugin Check
  2.2.0 scan of the final UTC package identified below then reported **0 ERROR, 8 WARNING**. The warning identities
  are unchanged from the comment-only baseline: booking-upload request-method/input/nonce static advisories and
  connected-booking admin's scoped direct-query/no-cache advisories. They remain visible for release review.
  This report is engineering evidence, not WordPress.org acceptance or submission.
- **Safe follow-up, locally verified.** Runtime-equivalent tree `75a86e4260e2b58d1adbac4fd04d8616c0155eee`
  passed a fresh installed WordPress/MariaDB ordered regression (68 steps, 1,347 PASS lines, zero failing steps),
  including automatic-cancellation timer and exact-revision races, admin/invoicing approval receipts, accepted-mail
  outcome accounting, photo privacy, and destructive opt-in uninstall (last, on the disposable site). All 122
  standalone harness files and 11 additional harness files passed with native PHP 8.4, including SQLite privacy;
  PHP 7.4.33 parsed all 550 PHP files without errors. Actual 3.0.128 → 3.1.0 → 3.0.128 single-site
  upgrade/downgrade with customer journeys passed 78/78, and the two-site network passed 69/69; no gaps.
  Synthetic paid tenant cost simulation passed 12/12; no
  actual model, mail, telephony or external provider calls were made. The local waitlist is held **off by default**:
  there is no new public action or owner offering route without explicit configuration opt-in. The disposable
  fixture verified both disabled and enabled behavior, restored the default, and proved existing lawful records
  remain exportable/erasable without affecting another customer. It is not a launch announcement.
- **Exact package.** With `TZ=UTC` and the default fixed source timestamp, both normal builders and a repeat
  build produced SHA-256 `754b73525a118d7fc2338b77358a484b0d5eacdf220dcfc6e6978a814764e197`.
  The official scan uses that UTC ZIP. The reproducible-package check found no development files and included
  the required license/provenance notices. Info-ZIP timestamps are timezone-dependent: a separate repeat in the
  inherited AEDT environment was byte-identical within that environment but had a different ZIP hash
  (`313febfb5f155a8e8a091820cc69647adda3d133f9a223e955c779283bcba3ad`). Do not compare package hashes
  across timezones or claim cross-timezone byte reproducibility. The docs-only readiness update is outside the
  packaged plugin folder and does not change its ZIP bytes.

At that historical follow-up, the hosted matrix and eight then-existing advisory warnings were pending.
The eight advisories were subsequently superseded by #671 and the later exact 0-error/0-warning reports above.
The current standalone and connected Free source/package evidence is above. Native-wide launch,
deployment/hosting/privacy prerequisites and the owner's release decision/WordPress.org submission remain pending. No public approval,
production deployment, paid sales activation or managed/voice/quote activation is claimed.

## 3. Historical evidence on the earlier candidate (run 51206440593)

| Area | Result |
|---|---|
| PHP syntax, 7.4, 8.1, 8.3 (all plugin and test files) | pass |
| Standalone unit and contract harnesses, PHP 7.4, 8.1, 8.3 | pass, every suite 0 failed |
| WordPress runtime, single site: WP 6.6 on PHP 7.4 and 8.3; latest WP on PHP 8.1 to 8.4 (MariaDB 10.11) and PHP 8.3 (MySQL 8.0) | 7 of 7 jobs pass |
| WordPress multisite runtime: WP 6.6 on PHP 8.3; latest WP on PHP 8.1 to 8.4 | 5 of 5 jobs pass (latest WP, PHP 8.3: 1026 passed, 0 failed, 4 skipped) |
| Upgrade from 3.0.128 to 3.1.0 and back, then the customer journeys on the upgraded site | pass on every runtime job (69 to 93 checks per job, 0 failed, 0 gaps) |
| Clean install of the candidate ZIP inside a network-denied namespace: fresh and 3.0.128-upgraded browser booking, consented enquiry and customer reschedule, plus the stale paired-Free cron check (#608) | pass, zero outbound attempts. Oversell 6/0, cancel 12/0, reschedule 18/0, upgrade 93/0 |
| Free Smart Tasks, cron and privacy export make no outbound attempt (#580, #542, PR #618) | pass |
| Photo uploads (#623): unit 35 checks, WordPress runtime suite | pass |
| DB integration (MariaDB 10.11) | pass |
| Screen check at five widths and by keyboard, 44 screens (#558, PR #622) | report-only, ran; fixes from it merged in #622 |
| Plugin Check on that historical candidate ZIP | **1 ERROR, 0 WARNING** (the historical upload implementation was subsequently replaced; see current evidence in section 2) |

Opt-in uninstall wipe runs last on each site in its own process. Branch protection on `main` could not be read from this
session.

## 4. Threat model

### What is protected

- Bookings and their posted data: name, contact details, notes, service address, and now customer photos.
- Customer records, scoped by company id.
- Calendar capacity (oversell protection) and retained waitlist records; new local waitlist entry/offering is held off by default.
- Customer links: cancel, reschedule and portal sign-in links, and portal sessions.
- Staff actions: bookings, settings, staff access, exports, Smart Tasks.
- Secrets: missed-call inbound secret and any optional Twilio or hosted-service credential, held server side.

### Who can reach the plugin

- Anonymous visitors: booking page, enquiry form, photo upload on supported local booking forms with verified
  private storage, cancel and reschedule links, portal sign-in, guided booking step. New local waitlist visitor
  entry is not registered by default; quote handoff is separately gated.
- Customers holding a link or a portal session.
- Logged-in WordPress users: staff, administrators, subscribers.
- Outside systems, only where the owner sets them up: signed missed-call and SMS callbacks, Twilio status callbacks,
  the signed service contract route. Free sends nothing to Titan Zero.

### Threats and controls

| Entry point | Threat | Control | Evidence on the candidate |
|---|---|---|---|
| Public enquiry form | Spam, forged company, repeat submits | Nonce, honeypot, consent required, one enquiry per address per company per minute, company must resolve | `tests/unit/test-rate-limit.php`; clean ZIP consented enquiry |
| Public booking form | Two customers take one slot | Per-calendar capacity lock, occupancy recounted under the lock, `slot_taken` refusal | oversell-http 6/0; slot-holds 5/0 |
| Photo upload (new, #623) | Script or oversized file uploaded; photo read by someone else; folder listing exposes photos | JPEG, PNG and WebP only, checked by content and extension, up to 5 files of 5 MB per supported multiple-file field. Genuine PHP uploads are copied and hash-verified in a dedicated configured non-webroot store. A definite pre-commit failure permits scoped discard; uncertain booking/receipt outcomes retain bytes for review. Staff reads require booking capability, nonce bound to booking/file and business scope; served as attachment with `nosniff` and sandbox CSP. No new public-root intake or generic media hooks. | `tests/unit/booking-uploads-tests.php` (35); `tests/runtime/booking-uploads-wp-tests.php` |
| Cancel and reschedule links | Forged or replayed link, change to another booking, move into a taken slot | HMAC token bound to booking id, e-mail, version and expiry; POST nonce; compare-and-swap; shared capacity lock | customer-cancel-http 12/0, customer-reschedule-http 18/0 |
| Customer portal and retained waitlist records | Session switch, one client reading another's bookings, forged requests | New sign-in ends the older session; 2-hour sessions; reads by session e-mail and company; CSRF checks. New waitlist visitor/owner offering routes absent by default; privacy rights remain. | portal-csrf-wp and local disabled/enabled waitlist fixture |
| Customer records | Cross-company read | Exact integer company match | `tests/unit/test-customer-record-exposure.php` |
| Admin screens, admin-post, REST | Subscriber or anonymous reads or changes data | Capability and nonce on every admin-post handler; `permission_callback` on every REST route; refusals answer 403 | HTTP auth tests; staff-access-runtime 33/0; `test-rest-ajax-authz-inventory.php` |
| Signed callbacks (missed-call, Twilio, telephony) | Forged or replayed request | HMAC in the permission step, five-minute window, one atomic claim per signature | concurrent replay test; webhook adversarial tests |
| Free hosted calls | Free site sends data to, or costs, Titan Zero | Free makes no Titan Zero call; Smart Tasks, cron and export are local | #618 zero-egress tests; clean ZIP job under network denial |
| Downgrade or lost entitlement | Paid features keep running, or Free breaks | Only a cached verified entitlement opens paid paths; Free never depends on them | upgrade and downgrade on every runtime job |
| Onboarding web and CSV import | SSRF, oversized fetch, bad file | `wp_safe_remote_get`, size limit, user-facing error | onboarding-import-outage 43/0 |
| Uninstall | Data removed without consent | Wipe only with the opt-in | uninstall-wipe-check |

### Known gaps, not blocking unless Jason says so

- Deployment administrators must verify the configured private photo location cannot be reached through any web-server alias.
  Random names or `.htaccess`/`web.config` alone are not sufficient. Existing public-root stores require deliberate
  scoped migration; no automatic deletion or migration is claimed.
- Photo upload checks content with `getimagesize`, not a full image re-encode.
- Unmatched staged bytes without a confirmed booking cannot automatically be attributed to a customer or erased:
  the operator must reconcile evidence and retention. The exact stored receipt is used for confirmed booking review.
- Local photo storage does not go through general WordPress media upload hooks. Hosting capacity and actual
  private storage permissions/limits must be verified, including on a multisite installation.

- No rate limit on the public guided-booking step or the cancel-assistant route. Neither makes a remote call.
- The outgoing webhook keeps its version 1 signature, which does not cover the timestamp; receivers should check the
  version 2 header.
- Live providers (SMS, mail transport, telephony) are not called in CI, by design.
- The plugin header Description leads with "missed-call text-back", while the readme short description says "Local
  bookings, enquiries, calendars and Smart Tasks" and describes SMS as a legacy optional integration. Worth aligning.

## 5. Tested downgrade and rollback

The hosted #633 runtime jobs upgraded a seeded 3.0.128 site (bookings and AI history) to 3.1.0, ran the customer journeys on the
upgraded site, then went back to 3.0.128. A two-site network ran the same. The separate follow-up must pass its own upgrade matrix. Rollback and migrations are documented in
`RELEASE-3.1.0-ROLLBACK-AND-MIGRATIONS.md`.

## 6. Open items

1. Historical cumulative ZIP Plugin Check had 0 errors and eight advisory warnings; those were superseded
   by #671 and later verified 0/0 reports, including the current exact Free archive above. The expanded standalone
   Free gate passed, as did the current exact 8cf0 connected diagnostic. The earlier c821 result remains historical. Native-wide/deployment gates remain.
   Plugin Check is report-only, not WordPress.org approval.
2. The enquiry consent wording is resolved on main; do not restore a placeholder or shorten the approved statement.
3. Both package entry points use the same builder. The #683 UTC-normalization follow-up proved
   cross-timezone reproduction for the earlier package; current exact hash and matching clean-install/Plugin Check are above.
4. Existing public-root photo migration, no-public-alias verification, private storage retention and unresolved
   receipt handling are operator gates. Keep photo intake fail-closed where those prerequisites are absent.
5. Branch protection on `main` is not asserted by this evidence.
6. Owner acceptance and release go-ahead (#609/#543), then WordPress.org submission. Those have not been performed.
   Managed AI, higher-risk quote handoff, unsupported voice and default-off waitlist activation are separate
   launch decisions, not part of this safe follow-up.

## 7. Historical measured diff from 3.0.128 (#389; earlier candidate only)

Measured with `bash tools/release/measured-diff.sh` on `6a3cb6c`. The base is the v3.0.128 release ZIP read from git
history (`22dc106^:titan-zero-trades-front-desk-3.0.128-r16.zip`, sha256
`2d3aadafd2583798f11b4a987668ab12a129c185d4c0352dcb60efd3d9cf8c9e`), the same base the upgrade test installs. The
candidate is the 3.1.0 ZIP (`87636139…24f60f`). The entry-point and call-site counts skip lines that start with a
comment marker, so they count code only.

| Measure | 3.0.128 | 3.1.0 |
|---|---:|---:|
| Files in the ZIP | 720 | 814 |
| PHP files | 227 | 317 |
| PHP lines | 40,678 | 62,487 |
| REST routes registered | 9 | 14 |
| admin-post hooks | 13 | 26 |
| Logged-out (`nopriv`) hooks | 5 | 6 |
| admin-ajax hooks | 3 | 0 |
| Outbound HTTP call sites (`wp_remote_*`, `wp_safe_remote_*`) | 4 | 8 |

Between the two: 305 files unchanged, 216 renamed (mostly the `tzfd` to `tzsem` and folder rename, some with edits),
115 changed in place, 178 added, 84 deleted; 58,013 lines added and 25,663 removed.

What the security-relevant changes come to:

- Every REST route has a `permission_callback` and every admin-post handler checks a capability and a nonce, or a
  signed token for the logged-out ones (inventory test `tests/unit/test-rest-ajax-authz-inventory.php`, HTTP auth tests).
  The new logged-out surface is the customer portal and photo upload on the public form; both are in the threat model
  above.
- admin-ajax is no longer used.
- The 8 outbound call sites belong to optional paths: Titan Zero pairing (admin action), plan check and hosted
  connector (paid only), connected booking (explicitly connected forms), Twilio and the SMS gateway, signed outgoing
  webhooks and the onboarding web import. On a Free site none of them runs by default; the zero-egress tests (#618)
  and the network-denied clean-install job show no outbound attempt.
- The 114 functions and methods removed with the legacy AI code are listed in `changelog.txt`.
