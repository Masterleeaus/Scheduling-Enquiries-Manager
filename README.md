# Scheduling & Enquiries Manager

**18 December 2026 | [Product #579](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/579) · [Titan Zero roadmap #615](https://github.com/Masterleeaus/Titan-Zero/issues/615)**

The first of five independently useful WordPress plugins connected to one optional hosted platform. Titan Zero at https://titanzero.pro is the only business application; https://titanzero.io is its public website. WordPress is an acquisition and website integration channel, not a required dependency for direct Titan Zero customers. No separate Pro ZIP or paid lock on bundled local PHP. Preserve existing plugin slugs, options, shortcodes, upstream credits and upgrade compatibility.


## Titan Zero WordPress plugin suite

**Five independent plugins, one business operating system.** See the [canonical suite specification](https://github.com/Masterleeaus/Titan-Zero/blob/main/docs/WORDPRESS_PLUGIN_SUITE.md) and [suite roadmap #1121](https://github.com/Masterleeaus/Titan-Zero/issues/1121).

| Proposed release | Product / repository | Local purpose | Optional hosted workflow |
| --- | --- | --- | --- |
| 1 | [Scheduling & Enquiries Manager](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager) | Booking, enquiries, customers, reminders | Enquiry/booking to payment |
| 2 | [Titan Quotes](https://github.com/Masterleeaus/Titan-Quotes) | Cleaning cost calculator, estimate requests | Estimate to three-tier quote |
| 3 | [Titan Checklists](https://github.com/Masterleeaus/Titan-Checklists) | Cleaning checklists, inspections, evidence | Completion to QA/invoice draft |
| 4 | [Titan Money](https://github.com/Masterleeaus/Titan-Money) | Manual invoices and payment tracking | Completion to collected payment |
| 5 | [Titan Safety](https://github.com/Masterleeaus/Titan-Safety) | Reviewed methods, surfaces and SDS reference | Cited knowledge; method planning subject to approval |

All five work independently and permanently locally; no mandatory sibling or Titan account. Optional hosted workflows use one verified site/company binding, bundled versioned connector, native subscription, AI budget, trial ledger and canonical record writers. Scheduling provides direct paid access to native quotes, invoices and payments without installing siblings. Existing Assistant and Team pricing and approval rules remain unchanged. No local trialware, duplicate ledger, AI/RAG/workforce, or sixth required connector. The first plugin and core MVP remain independent release priorities; Safety remains conditional on owner and qualified content approval. See [trial #1120](https://github.com/Masterleeaus/Titan-Zero/issues/1120), [workflow products #1113](https://github.com/Masterleeaus/Titan-Zero/issues/1113) and [connector #597](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/597).

## Free and paid boundaries
- **Free:** local booking/calendars, enquiries, customers, service catalogue, portal, approved FAQ, local notifications and deterministic Smart Tasks. No Titan account, hosted inference/embedding/insight/telemetry/Smart Task reporting, remote licence or artificial local caps. Existing explicitly configured third-party local integrations remain optional and disclosed; no Titan-funded usage. Standalone booking works network-denied. No new local advanced quote/invoice/payment engine.
- **Assistant:** genuine paid native Titan Zero business workflows (estimates/quotes/jobs/invoices/payments), hosted chatbot/PWA, cited cleaning/business RAG, reactive guidance and drafts. Separate explicitly confirmed user actions through authorised canonical tools; no autonomous Assistant writes or sends.
- **Team:** includes Assistant plus governed proactive dedicated cleaning workforce, using existing Sales/Operations/Finance runtime and specialist roles. Outcome-based controls (assist, automate within policy, proactive), approval, pause/stop and receipts. Zero constructs; Infinity challenges and proposes an alternative; Unity synthesises both proposals; Variation offers validated options; routine tasks deterministic.
- **Provider billing:** managed paid AI by default or optional discounted BYOK AI. Customer-funded email, SMS, WhatsApp and verified non-voice channels; plugin-origin phone, voice and missed-call automation excluded. No Free-hosted egress.

## One adaptive customer journey
Hosted Customer Manager shares one Business/Field/Customer role-aware shell, website popup, embedded/full page and optional PWA. Business owner sees exception-first activity/inbox/approvals; Field sees jobs/checklists/photos/time and offline pending sync; Customer sees services/quotes/bookings/invoices/payment/history/support. Secure quote/payment links without compulsory installation or conventional account. Three-screen onboarding from approved company services, costs, hours, policy and branding; no mandatory prompt engineering. Typed UI actions use verified identity, current revision, deterministic policy and receipts. Verified non-voice channels converge in one customer history.

Native Titan Zero handles enquiry → task-based estimate → genuine Budget/Standard/Professional quote → selected booking/job → completion → invoice/payment → overdue follow-up/retention. Service DNA and Asset Passports, margin/capacity controls, extras, reset/recurring, flexible/standard/priority bookings and economically justified payment incentives. No fabricated price/availability or surprise charges. Native financial authority, no duplicate PHP port.

## Secure connection and authority
Standalone local WordPress booking authority; explicit connected cutover to canonical Titan Zero writer, with mapping, reversible export, versioned signed pairing/entitlements, exact host allowlist, HMAC/fresh nonce, consent and scoped site/customer/staff identities. No Central/Logto, second model runtime or duplicate record writer. Never silently fallback to local write when remote outcome uncertain; reconcile durable idempotency key. Customer-owned credentials stored server-side; no raw provider key in browser. Revocation/expiry/downgrade blocks paid effects before dispatch; local records/export remain usable. Retain provider failure, opt-out, consent, replay, concurrency, tenant, security and receipt tests.

## Delivery gates
#543/#571 independently certify Free (network-denied installed WP, clean/upgrade, privacy, Plugin Check, runtime matrix). Paid activation requires #551 pairing, #563/#586 workforce, #585 RAG, #582 PWA, #583 communications, #589 native financial lifecycle and #584 real checkout/quotas, plus Titan Zero #1014/#1030. Full real staging and cost/provider acceptance before public advertising. Technical platform MVP #473 remains independent; flagship follows roadmap #615. Preserve existing source/tests and licences; source presence does not prove production availability.

[Architecture specification](docs/SINGLE-PLUGIN-AI-SERVICES-ARCHITECTURE.md) · [Entitlement contract](docs/AI-SERVICES-ENTITLEMENT-AND-DOWNGRADE.md).

## Repository anatomy

| Path | Responsibility |
| --- | --- |
| `titan-zero-scheduling-enquiries-manager/` | Actual WordPress plugin package: bootstrap, `includes/`, templates/assets, WordPress `readme.txt` and changelog |
| `docs/` | Current one-plugin architecture, hosted API, service security, billing and release records |
| `tests/`, `tests/runtime/` | WP runtime/activation, authorization, booking, security and failure regressions |
| `scripts/`, `tools/` | Packaging and reproducible release/test tooling |
| `THIRD-PARTY-NOTICES.txt` | Upstream licence/provenance, retained as supplied |

**Do not rename plugin directory, database tables, shortcodes, public classes, option keys or historical slug solely to match the display name.** Audit upgrade safety and real installed user data before migration.

## Development and quality checks

Requirements: disposable WordPress/PHP/MariaDB or MySQL test site appropriate to the legacy plugin, verified WP version and required PHP extensions. Follow [runtime harness guidance](tests/runtime/README.md); provision a test site rather than running partially skipped unit scripts as proof of integration.

Required checks include activation/upgrade rollback from real previous versions; REST/AJAX nonce and capability enforcement; per-calendar delegation; booking concurrency, slot-hold migration and confirmation UX; cross-company/site authorization; webhook HMAC/timestamps/replay; consent, privacy export/erase; mobile accessibility and package/WordPress.org compliance.

**Current tracked regressions include:**

- **Booking and setup:** [#183](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/183) (one booking blocking a calendar), [#186](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/186) (slot-hold activation migration), [#184](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/184) (confirmation feedback) and [#182](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/182) (calendar Add New).
- **Privacy and security:** [#8](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/8), [#188](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/188) (webhook replay must be atomic), [#189](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/189) (delegated calendar access), [#187](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/187) (403 vs 500).
- **Runtime quality:** [#191](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/191), [#193](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/193), [#194](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/194), [#196](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/196).
- **Brand/accessibility:** [#175](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/175)–[#181](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/181), including responsive admin screens and the official name.

**DB integration tests** (`tests/integration/`, CI job `db-integration`): create the two scratch databases once with `bash tests/integration/setup-scratch-dbs.sh`, then run `php tests/integration/contact-db-tests.php` and `php tests/integration/enquiry-triage-db-test.php`. Environment variables: `TZSEM_TEST_DB_HOST` (default `127.0.0.1`), `TZSEM_TEST_DB_PORT` (default `3306`), `TZSEM_TEST_DB_USER` (default `root`), `TZSEM_TEST_DB_PASS` (default empty), and `TZSEM_TEST_DB_NAME` (set by CI to `tzsem_lane_test` or `tzsem_triage_test`). A missing database exits with code 2 and prints the setup command. The tests only drop tables inside their own scratch databases.

A source PR, a merged feature, an installed WordPress admin page and a passing isolated PHP test are **different evidence levels**. Check each open issue's `[ ]` tasks only after its specified runtime/CI/security evidence exists; [view open tasks](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues?q=is%3Aissue+is%3Aopen).

## Commercial, licensing and release safety

Source uses GPL-2.0-only plus retained original notices. WordPress.org submission requires approved plugin metadata, accessibility, lawful third-party service consent, no remote executable code, no locked local functionality and reproducible packages. Hosted AI terms, cost controls, safe degradation, subscription cancellation and retention must be verified before advertising live services.

**Read first:** [single-plugin architecture](docs/SINGLE-PLUGIN-AI-SERVICES-ARCHITECTURE.md) · [subscription/downgrade](docs/AI-SERVICES-ENTITLEMENT-AND-DOWNGRADE.md) · [WordPress plugin readme](titan-zero-scheduling-enquiries-manager/readme.txt) · [source issue tracker](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues).

## Find every README and developer guide

- **[Complete README directory](docs/README_DIRECTORY.md)** — direct links to every README-style file in this repository, including component, test, vendor and historical documentation.
- **[Documentation index](docs/README.md)** — curated entry point to the main technical guides and developer workflows.
- **[Historical platform map](https://github.com/Masterleeaus/Central/blob/main/docs/PLATFORM_MAP.md)** — historical reference only; current authority is the Titan Zero final architecture.


## AI funding and subscription catalogue — 19 December 2026
| AUD | Assistant BYOK | Assistant managed | Team BYOK | Team managed |
|---|---:|---:|---:|---:|
| Monthly | 79 | 99 | 199 | 249 |
| Annual | 790 | 990 | 1990 | 2490 |
| Founding monthly (12 months) | 59 | 79 | 149 | 199 |

**AI budget policy:** Managed and BYOK both require a mandatory owner-configured monthly company budget and per-request domain/field limits; managed additionally requires an approved internal cost ceiling. No fixed included provider-cost allowance is approved. Logical quotas remain separate. Canonical policy: Titan Zero #707/#1089.

Two paid tiers, customer-funded AI only (BYOK). Assistant A$79/month and Agent Team A$199/month (AUD), with no included model calls or usage credits. Sales remain gated pending release approval. Communications always customer-funded and directly billed. Plugin-origin voice and missed-call automation excluded. Free has zero Titan-hosted processing. Existing logical quotas unchanged. Deterministic-first routing, lightweight AI, advanced AI, selective Zero/Infinity/Unity reasoning. Atomically reserve and settle actual AI provider costs, including embeddings and fan-out; hard caps, receipts, alerts, encrypted keys, tenant isolation. No managed fallback or prepaid included usage; pause affected inference at the owner budget. Preserve deterministic/manual workflows and export. Benchmark costs and GST before public billing. [Canonical catalogue #707](https://github.com/Masterleeaus/Titan-Zero/issues/707), [admission #1089](https://github.com/Masterleeaus/Titan-Zero/issues/1089), [plugin #584](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/584).
