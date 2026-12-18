## Definitive Titan Zero product direction — 14 December 2026

> PRODUCT ROLE — MAINTAINED WORDPRESS PLUGIN / DISTRIBUTION CHANNEL. Titan Zero has one business application: Supercharged at https://titanzero.pro, and one public website at https://titanzero.io. Front Desk is not a second business application; it remains the WordPress plugin, preserving standalone Free local booking and connecting to Supercharged for optional hosted AI and integrated workflows. Supercharged owns platform identity, companies, memberships, permissions, subscriptions and hosted execution. Remove Central/Logto/OIDC account dependencies; use secure Supercharged pairing and tenant-scoped APIs. Keep genuine plugin defects, release, compatibility, privacy and security work open here. Do not close unfinished plugin issues merely because the wider platform is consolidated. Master roadmap: https://github.com/Masterleeaus/Supercharged/issues/615. This direction supersedes older multi-app, Central/Logto and separate hosted-app assumptions below.

---

# Scheduling & Enquiries Manager — one WordPress plugin for bookings and enquiries

**Repository:** `Masterleeaus/Scheduling-Enquiries-Manager` (formerly `Masterleeaus/Titan-Zero-Trades-Front-Desk`; old issue and PR links redirect) · **Document review:** 18 December 2026

**Scheduling & Enquiries Manager** is the user-facing name of Titan Zero's **single installable WordPress plugin** for enquiries, service calendars, staff/resources, customers and local business booking. It is built for cleaning, trades, home services and other appointment-led service businesses.

**One-plugin rule:** there is **no separately installed Pro plugin, Pro ZIP, second Assistant plugin, or paid lock on bundled local PHP features**. Optional hosted **Titan Zero AI Assistant** and **Titan Zero AI Agent Team** services are activated inside the existing plugin, after account pairing, consent and verified entitlement. This is the authoritative [architecture specification](docs/SINGLE-PLUGIN-AI-SERVICES-ARCHITECTURE.md); old issue descriptions and the historical Pro repository are reference material only.

## Free capability and service boundary

| Surface | One-plugin capability | Operational distinction |
| --- | --- | --- |
| Local booking and calendars | Service/staff schedules, appointment booking, capacity controls, rescheduling/cancellation, customer records and notifications | Free local deterministic operation must work without Titan hosting or AI entitlement; see [#7](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/7) and runtime defect [#183](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/183) |
| Enquiry and AI foundations | FAQ/rules, deterministic triage, local knowledge, safe draft-answer and retrieval functions where implemented | Specific 22-feature Free AI programme has mixed delivery/test status ([#19](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/19), [#42](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/42)); never assert all 22 are live |
| Hosted AI Assistant | Full conversations, grounded answers, guided booking, quote/reply drafts, multilingual help and handoff | Optional genuine remote processing, only after consent, signed pairing and end-to-end tests ([#47](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/47)) |
| Hosted AI Agent Team | Governed enquiry, booking, callback/follow-up, quote intake, human escalation and supervisor agents | Paid **hosted** services, scoped signed tool calls, approval and receipts; real telephony tests required ([#48](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/48)) |
| Legacy Pro-derived functionality | Local multi-location, roles, staff/teams, reports, customer exports, forms and workflows | Audit/merge distinct local features into **this same Free plugin**, preserve customer data ([#49](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/49)) |

The core plugin cannot depend on remote AI to book a customer or recover its local appointments. The plugin may expose optional hosted-services controls, but **remote model inference, autonomous calls and paid subscriptions are not certified as active until real contracts and billing are tested**.

## One installation, three service levels

1. **Free:** fully usable deterministic local business operations, local rules/knowledge and any free opt-in basic hosted fallback where available.
2. **Titan Zero AI Assistant:** opt-in paid hosted text conversations, response guidance and knowledge-assisted drafts.
3. **Titan Zero AI Agent Team:** opt-in paid hosted execution using governed specialist agents, approval, audit receipts and optional providers.

An authorised site administrator controls connection, consent, service scopes, subscription and downgrade **inside the same WordPress admin**. Do not infer a customer's paid plan from UI state or a URL; verify signed entitlement server-side. Provider SMS/voice costs are separately disclosed when applicable.

**Pricing:** this repository's commercial and public-site documentation may contain prices or price bands; treat these as **marketing/catalogue data subject to approved status** rather than proof of a working billing product. Supercharged's verified product catalogue is authoritative; reconcile with it and the [website upgrade catalogue](https://github.com/Masterleeaus/Titan-zero-website/blob/main/assets/upgrade-catalogue.json) before updating public rates. Do not invent new price tiers.

## Connected-app contract

- **Standalone (no connection):** local Free WordPress booking is authoritative and needs no Titan Zero account, Supercharged or internet connection.
- **Connected to Supercharged (titanzero.pro):** Supercharged is the only Titan Zero app. It owns sign-in for hosted services, companies and memberships, site pairing, subscriptions, entitlements, hosted AI and connected business records. WordPress admin sign-in stays WordPress sign-in. The site pairs with a one-time code from Supercharged; nobody types secrets or tenant IDs into settings.
- **Booking authority:** a booking form stays local unless it is explicitly mapped to a Supercharged calendar (see [connected booking](docs/AI-SERVICE-CONNECTOR-CONTRACT.md#connected-booking-create-supercharged-477--front-desk-551)). A mapped form writes only to Supercharged, with no local fallback. Never run two writable booking systems for the same calendar.
- **Hosted AI:** Assistant and Agent Team requests go only through the signed connector to Supercharged, which owns model credentials and execution. Booking changes go through the deterministic booking API, never direct SQL or invented availability. Paid features stay unavailable until Supercharged confirms the plan and the hosted runtime is enabled.
- **Retired:** Titan Central and Logto are retired, and Scheduled, Sorted and Skilled are donor sources being folded into Supercharged as modules. Plugin class, option and constant names that still say `central` (for example `TZSEM_Central_Tenant`, `TZSEM_CENTRAL_SITE_ID`) are kept for upgrade compatibility and now talk to Supercharged.

See [service connector contract](docs/AI-SERVICE-CONNECTOR-CONTRACT.md), [entitlement/downgrade rules](docs/AI-SERVICES-ENTITLEMENT-AND-DOWNGRADE.md), the plugin cutover in [#551](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/551), the launch gate [#543](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/543) and the [Supercharged roadmap](https://github.com/Masterleeaus/Supercharged/issues/615).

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

- **Booking and setup:** [#183](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/183) (one booking blocking a calendar), [#186](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/186) (slot-hold activation migration), [#184](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/184) (confirmation feedback) and [#182](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/182) (calendar Add New).
- **Privacy and security:** [#8](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/8), [#188](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/188) (webhook replay must be atomic), [#189](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/189) (delegated calendar access), [#187](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/187) (403 vs 500).
- **Runtime quality:** [#191](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/191), [#193](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/193), [#194](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/194), [#196](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/196).
- **Brand/accessibility:** [#175](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/175)–[#181](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues/181), including responsive admin screens and the official name.

**DB integration tests** (`tests/integration/`, CI job `db-integration`): create the two scratch databases once with `bash tests/integration/setup-scratch-dbs.sh`, then run `php tests/integration/contact-db-tests.php` and `php tests/integration/enquiry-triage-db-test.php`. Environment variables: `TZSEM_TEST_DB_HOST` (default `127.0.0.1`), `TZSEM_TEST_DB_PORT` (default `3306`), `TZSEM_TEST_DB_USER` (default `root`), `TZSEM_TEST_DB_PASS` (default empty), and `TZSEM_TEST_DB_NAME` (set by CI to `tzsem_lane_test` or `tzsem_triage_test`). A missing database exits with code 2 and prints the setup command. The tests only drop tables inside their own scratch databases.

A source PR, a merged feature, an installed WordPress admin page and a passing isolated PHP test are **different evidence levels**. Check each open issue's `[ ]` tasks only after its specified runtime/CI/security evidence exists; [view open tasks](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues?q=is%3Aissue+is%3Aopen).

## Commercial, licensing and release safety

Source uses GPL-2.0-only plus retained original notices. WordPress.org submission requires approved plugin metadata, accessibility, lawful third-party service consent, no remote executable code, no locked local functionality and reproducible packages. Hosted AI terms, cost controls, safe degradation, subscription cancellation and retention must be verified before advertising live services.

**Read first:** [single-plugin architecture](docs/SINGLE-PLUGIN-AI-SERVICES-ARCHITECTURE.md) · [subscription/downgrade](docs/AI-SERVICES-ENTITLEMENT-AND-DOWNGRADE.md) · [WordPress plugin readme](titan-zero-scheduling-enquiries-manager/readme.txt) · [source issue tracker](https://github.com/Masterleeaus/Titan-Zero-Trades-Front-Desk/issues).

## Find every README and developer guide

- **[Complete README directory](docs/README_DIRECTORY.md)** — direct links to every README-style file in this repository, including component, test, vendor and historical documentation.
- **[Documentation index](docs/README.md)** — curated entry point to the main technical guides and developer workflows.
- **[Supercharged roadmap #615](https://github.com/Masterleeaus/Supercharged/issues/615)** — cross-product direction and ownership now that Supercharged is the one app (the old Central platform map is historical).
