# 3.1.0 release readiness report and threat model (#533, for #543)

> Historical candidate report: the exact run/hash evidence below describes the earlier 3.1.0 candidate, not the consolidated candidate. Current commercial scope is customer-funded AI only (BYOK), Assistant A$79/month, Agent Team A$199/month AUD, no included AI calls or usage credits; paid sales stay closed pending separate release approval. Current photo containment and data-rights gates are in [PHOTO-STORAGE-RELEASE-GATE.md](PHOTO-STORAGE-RELEASE-GATE.md).

Recorded 2026-12-23 by agent 5 (Claude). This is an engineering record of the Free plugin release candidate. It is not
owner acceptance, WordPress.org approval, a security audit or a release. Jason's own steps (accept #609, the release
go-ahead and the WordPress.org submission) stay with him.

It replaces, for 3.1.0, the November records in `THREAT-MODEL.md`, `THREAT-MODEL-AND-READINESS.md` and
`RELEASE-READINESS-340.md`. Those stay as history.

## 1. Candidate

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

The CI builder stamps a fixed file time, so its hash depends only on the plugin files. Confirmed after the merge: on
main `3159113` the [clean-install job](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/actions/runs/51215255297/job/158192427728)
printed the same `8763613973d894326b29e766b10383b041b4b3569d18c05badbccedbfc24f60f` (upgrade checks 93 passed, 0
failed), and a local build of `3159113` matches. That hash is the release candidate unless the plugin folder changes.

The two builders pack the same 814 files with identical content (checked with `diff -r` on both extracted trees). Their
archive hashes differ because they stamp different file times (fixed 2026-01-01 against the commit time) and use
different compression levels. CI installs, browser-tests and Plugin-Checks the archive from `tools/release/build-zip.sh`,
so that archive and its hash are the candidate. See open item 3.

## 2. Verdict

Close to ready. Two items block the release and one needs Jason's word:

1. **Blocker, fixed in this PR:** Plugin Check reports 1 ERROR row on the candidate (0 warnings):
   `Generic.PHP.ForbiddenFunctions.Found`, `move_uploaded_file()` in `includes/class-tzsem-booking-uploads.php` line 293.
   It appeared with the photo upload change (#623): the run on `31843d9` had 0 errors, the run on `81b3fbf` has 1. The
   CI job is report-only, so it stayed green. This PR moves the file with `wp_handle_upload()` (which still requires a
   real HTTP upload), adds runtime checks that a non-uploaded file is refused (M1) and that a real multipart HTTP upload is staged byte
   for byte in the private folder with no public copy (U1 to U5, `tests/runtime/booking-uploads-http-tests.sh`), and
   makes the job print ERROR rows. The first fix passed the upload array by value, a fatal error the M1 check caught on
   every WordPress job; it is corrected.
   Because this changes the shipped code, the candidate ZIP hash changes once this PR merges; the final hash is the
   one the clean-install job prints on that merge.
2. **Blocker, Jason's answer:** the public enquiry form's consent line still reads
   `[PLACEHOLDER - pending owner review] I agree that my details may be used to reply to this enquiry.`
   (`includes/class-tzsem-lead-intake.php`). The coordinator has asked Jason for the wording.
3. **Jason's decision:** customer photos are listed in a privacy export by name, type and size, but the photo files
   themselves are not included. Erase and delete remove the files.

Everything else below passes on the candidate or is outside the Free release.

## 3. Evidence on the candidate (run 51206440593)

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
| Plugin Check on the candidate ZIP | **1 ERROR, 0 WARNING** (see verdict 1) |

Opt-in uninstall wipe runs last on each site in its own process. Branch protection on `main` could not be read from this
session.

## 4. Threat model

### What is protected

- Bookings and their posted data: name, contact details, notes, service address, and now customer photos.
- Customer records, scoped by company id.
- Calendar capacity (oversell protection) and waitlists.
- Customer links: cancel, reschedule and portal sign-in links, and portal sessions.
- Staff actions: bookings, settings, staff access, exports, Smart Tasks.
- Secrets: missed-call inbound secret and any optional Twilio or hosted-service credential, held server side.

### Who can reach the plugin

- Anonymous visitors: booking page, enquiry form, photo upload on the booking and quote forms, cancel and reschedule
  links, waitlist, portal sign-in, guided booking step.
- Customers holding a link or a portal session.
- Logged-in WordPress users: staff, administrators, subscribers.
- Outside systems, only where the owner sets them up: signed missed-call and SMS callbacks, Twilio status callbacks,
  the signed service contract route. Free sends nothing to Titan Zero.

### Threats and controls

| Entry point | Threat | Control | Evidence on the candidate |
|---|---|---|---|
| Public enquiry form | Spam, forged company, repeat submits | Nonce, honeypot, consent required, one enquiry per address per company per minute, company must resolve | `tests/unit/test-rate-limit.php`; clean ZIP consented enquiry |
| Public booking form | Two customers take one slot | Per-calendar capacity lock, occupancy recounted under the lock, `slot_taken` refusal | oversell-http 6/0; slot-holds 5/0 |
| Photo upload (new, #623) | Script or oversized file uploaded; photo read by someone else; folder listing exposes photos | JPEG, PNG and WebP only, checked by content (`getimagesize`) and extension, 5 files of 5 MB; one bad file refuses the submission. Files staged privately and discarded if the booking save fails. Stored under `uploads/tzsem-private-<random>/b-<keyed hash>/<random>.upload` with Apache and IIS deny rules and empty index files in every folder. Staff open a photo through admin-post with `tz_sem_access`, a nonce bound to booking and file, and a business-scoped booking lookup; served as an attachment with `nosniff` and a sandbox CSP | `tests/unit/booking-uploads-tests.php` (35); `tests/runtime/booking-uploads-wp-tests.php` |
| Cancel and reschedule links | Forged or replayed link, change to another booking, move into a taken slot | HMAC token bound to booking id, e-mail, version and expiry; POST nonce; compare-and-swap; shared capacity lock | customer-cancel-http 12/0, customer-reschedule-http 18/0 |
| Customer portal and waitlist | Session switch, one client reading another's bookings, forged requests | New sign-in ends the older session; 2-hour sessions; reads by session e-mail and company; CSRF checks | portal-csrf-wp 22/0; waitlist and portal forgery tests (#619) |
| Customer records | Cross-company read | Exact integer company match | `tests/unit/test-customer-record-exposure.php` |
| Admin screens, admin-post, REST | Subscriber or anonymous reads or changes data | Capability and nonce on every admin-post handler; `permission_callback` on every REST route; refusals answer 403 | HTTP auth tests; staff-access-runtime 33/0; `test-rest-ajax-authz-inventory.php` |
| Signed callbacks (missed-call, Twilio, telephony) | Forged or replayed request | HMAC in the permission step, five-minute window, one atomic claim per signature | concurrent replay test; webhook adversarial tests |
| Free hosted calls | Free site sends data to, or costs, Titan Zero | Free makes no Titan Zero call; Smart Tasks, cron and export are local | #618 zero-egress tests; clean ZIP job under network denial |
| Downgrade or lost entitlement | Paid features keep running, or Free breaks | Only a cached verified entitlement opens paid paths; Free never depends on them | upgrade and downgrade on every runtime job |
| Onboarding web and CSV import | SSRF, oversized fetch, bad file | `wp_safe_remote_get`, size limit, user-facing error | onboarding-import-outage 43/0 |
| Uninstall | Data removed without consent | Wipe only with the opt-in | uninstall-wipe-check |

### Known gaps, not blocking unless Jason says so

- On Nginx (and any server that ignores `.htaccess` and `web.config`), photo files rely on unguessable folder and file
  names and the empty index files; the deny rules do not apply there. No file has a public link.
- Photo upload checks content with `getimagesize`, not a full image re-encode.
- Photos are moved with WordPress's `wp_handle_upload()`, so other plugins' `wp_handle_upload_prefilter` and
  `wp_handle_upload` filters also see each customer photo (for example an image optimiser). WordPress offers no
  argument to skip those filters. The plugin still keeps the photo only at its own private path and name, and removes
  any file the handler put anywhere else.
- On multisite, WordPress's network upload checks (maximum upload size and site storage quota) can also refuse a
  photo, because the photo now goes through WordPress's upload handler. A refused photo refuses the booking, as with
  any other bad photo. This has not been tested on a network with low limits.
- No rate limit on the public guided-booking step or the cancel-assistant route. Neither makes a remote call.
- The outgoing webhook keeps its version 1 signature, which does not cover the timestamp; receivers should check the
  version 2 header.
- Live providers (SMS, mail transport, telephony) are not called in CI, by design.
- The plugin header Description leads with "missed-call text-back", while the readme short description says "Local
  bookings, enquiries, calendars and Smart Tasks" and describes SMS as a legacy optional integration. Worth aligning.

## 5. Tested downgrade and rollback

Every runtime job upgrades a seeded 3.0.128 site (bookings and AI history) to 3.1.0, runs the customer journeys on the
upgraded site, then goes back to 3.0.128. A two-site network runs the same. Rollback and migrations are documented in
`RELEASE-3.1.0-ROLLBACK-AND-MIGRATIONS.md`.

## 6. Open items

1. Plugin Check ERROR row from #623: fixed in this PR, 0 errors on run 51212263075. Confirm the ZIP hash on the merge.
2. Consent wording on the public enquiry form (blocker; Jason's answer).
3. Two ZIP builders gave two hashes for the same files. Resolved: `scripts/build-package.sh` now writes its archive with
   `tools/release/build-zip.sh`, both give `87636139…24f60f`, and CI checks they match.
4. Photo files in the privacy export (Jason's decision).
5. Branch protection on `main` (Jason's repository setting; not readable from here).
6. Jason's acceptance of #609 and the release go-ahead on #543, then WordPress.org submission.

## 7. Measured diff from 3.0.128 (#389)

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
