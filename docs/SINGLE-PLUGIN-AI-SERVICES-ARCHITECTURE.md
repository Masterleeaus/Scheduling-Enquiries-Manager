# Scheduling & Enquiries Manager — final product and hosted service architecture

**18 December 2026 | [Product #579](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/579) · [Titan Zero roadmap #615](https://github.com/Masterleeaus/Titan-Zero/issues/615)**

Scheduling & Enquiries Manager is the first of five independently useful WordPress plugins connected to one optional hosted platform. Titan Zero at https://titanzero.pro is the only business application; https://titanzero.io is its public website. WordPress is an acquisition and website integration channel, not a required dependency for direct Titan Zero customers. No separate Pro ZIP or paid lock on bundled local PHP. Preserve existing plugin slugs, options, shortcodes, upstream credits and upgrade compatibility.


## WordPress acquisition suite — 19 December 2026

The [canonical five-plugin suite specification](https://github.com/Masterleeaus/Titan-Zero/blob/main/docs/WORDPRESS_PLUGIN_SUITE.md) governs distribution, scope, connector ownership and sequencing. The planned portfolio is [Scheduling & Enquiries Manager](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager), [Titan Quotes](https://github.com/Masterleeaus/Titan-Quotes), [Titan Checklists](https://github.com/Masterleeaus/Titan-Checklists), [Titan Money](https://github.com/Masterleeaus/Titan-Money) and [Titan Safety](https://github.com/Masterleeaus/Titan-Safety), in that proposed release order. Scheduling is the primary independently useful release; additional tools do not block the technical MVP or first plugin. Safety remains conditional on owner approval, demand and qualified content review.

Each package has permanent local functionality: reception/booking, indicative estimating, checklist/QA, manual billing/payment records or reviewed cleaning knowledge respectively. The paid native lifecycle (enquiry → quote → booking → job → completion → invoice/payment → retention) remains one Titan Zero application, database, intelligence and workforce. Scheduling customers can purchase native quoting and payments without installing Quotes or Money. No mandatory siblings, duplicated advanced financial writer, second RAG/workforce, new SaaS plans, or local trialware.

Shared versioned bundled connector uses existing signed pairing/entitlements as baseline, proposed shared site metadata with separate protected credentials, explicit scopes/consent, stable record mapping, idempotency, one subscription, native company-wide budget and trial ledger. Free has no Titan-hosted processing. Connected authority changes only through explicit cutover; no uncertain remote-write fallback. Hosted trials remain draft-only under #1120; Checklists and Money share equivalent completion trial identity, and Safety method planning is not yet approved. See [suite #1121](https://github.com/Masterleeaus/Titan-Zero/issues/1121), [workflow #1113](https://github.com/Masterleeaus/Titan-Zero/issues/1113) and [connector #597](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/597).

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

## Technical reference
Existing PHP connector, pairing, entitlements, service contract, widget and Smart Tasks remain the reuse baseline. Read [connector contract](AI-SERVICE-CONNECTOR-CONTRACT.md), [entitlements](AI-SERVICES-ENTITLEMENT-AND-DOWNGRADE.md), [runtime readiness](RUNTIME-READINESS.md) and current issues for exact evidence. Legacy free_ai identifiers are compatibility wire values, not permission to call a hosted provider. Preserve old implementation evidence in Git history.


## AI funding and subscription catalogue — 19 December 2026
| AUD | Assistant BYOK | Assistant managed | Team BYOK | Team managed |
|---|---:|---:|---:|---:|
| Monthly | 79 | 99 | 199 | 249 |
| Annual | 790 | 990 | 1990 | 2490 |
| Founding monthly (12 months) | 59 | 79 | 149 | 199 |

**AI budget policy:** Managed and BYOK both require a mandatory owner-configured monthly company budget and per-request domain/field limits; managed additionally requires an approved internal cost ceiling. No fixed included provider-cost allowance is approved. Logical quotas remain separate. Canonical policy: Titan Zero #707/#1089.

Two tiers, two AI funding modes. Managed AI is default; optional discounted BYOK. Communications always customer-funded and directly billed. Plugin-origin voice and missed-call automation excluded. Free has zero Titan-hosted processing. Existing logical quotas unchanged. Deterministic-first routing, lightweight AI, advanced AI, selective Zero/Infinity/Unity reasoning. Atomically reserve and settle actual AI provider costs, including embeddings and fan-out; hard caps, receipts, alerts, encrypted keys, tenant isolation. Optional prepaid top-ups or explicitly authorised BYOK fallback; otherwise pause affected inference only. Preserve deterministic/manual workflows and export. Benchmark costs and GST before public billing. [Canonical catalogue #707](https://github.com/Masterleeaus/Titan-Zero/issues/707), [admission #1089](https://github.com/Masterleeaus/Titan-Zero/issues/1089), [plugin #584](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/584).
