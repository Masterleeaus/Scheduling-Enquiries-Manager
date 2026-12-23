# Signed entitlement and downgrade contract

## Free and paid boundaries
- **Free:** local booking/calendars, enquiries, customers, service catalogue, portal, approved FAQ, local notifications and deterministic Smart Tasks. No Titan account, hosted inference/embedding/insight/telemetry/Smart Task reporting, remote licence or artificial local caps. Existing explicitly configured third-party local integrations remain optional and disclosed; no Titan-funded usage. Standalone booking works network-denied. No new local advanced quote/invoice/payment engine.
- **Assistant:** genuine paid native Titan Zero business workflows (estimates/quotes/jobs/invoices/payments), hosted chatbot/PWA, cited cleaning/business RAG, reactive guidance and drafts. Separate explicitly confirmed user actions through authorised canonical tools; no autonomous Assistant writes or sends.
- **Team:** includes Assistant plus governed proactive dedicated cleaning workforce, using existing Sales/Operations/Finance runtime and specialist roles. Outcome-based controls (assist, automate within policy, proactive), approval, pause/stop and receipts. Zero constructs; Infinity challenges and proposes an alternative; Unity synthesises both proposals; Variation offers validated options; routine tasks deterministic.
- **Provider billing:** managed paid AI by default or optional discounted BYOK AI. Customer-funded email, SMS, WhatsApp and verified non-voice channels; plugin-origin phone, voice and missed-call automation excluded. No Free-hosted egress.



## Rules and verification
Native Titan Zero #707/#1014 is the sole subscription authority; #584 is the local catalogue reference. Resolve existing signed plan payload into free_ai (compatibility identifier for local-only Free), assistant or agent_team; verify site/company, expiry, consent, signatures, nonce and server grants. Unknown/invalid/stale/downgraded plan fails closed for remote execution, never for bundled local features. Team includes Assistant. Per-business pooled logical quotas and configurable provider budgets are separate; check entitlement before any paid enqueue/provider call, recheck at effect boundary, use durable reservation and actual receipt. No auto overage or duplicate billing. Explicit opt-in pairing/checkout only; Free standalone does not poll hosted entitlement. Revoke/disconnect clears relevant credentials/cache and prevents late effects; keep local bookings, data and export. Distinguish site principal, customer and staff; do not trust UI state.

Current code (issue #551): `TZSEM_Central_Entitlements` applies a paid level (`assistant` or `agent_team`) only from a `tzfd-entitlements/1` reply signed over `<timestamp>.<nonce>.<body>` with the per-site secret (Titan Zero #1018). By default every unsigned reply is refused as `unsigned_refused` (strict cutover): the cached plan is left to expire to Free and the AI Services screen says the answer was not used. Only an owner whose server does not sign yet may define `TZSEM_REQUIRE_SIGNED_ENTITLEMENTS` as `false` in wp-config.php; an unsigned reply may then move the site down to Free, an unsigned paid level is still refused as `unsigned_paid_refused`, and after one verified signed reply every unsigned reply is refused again. The `tzsem_require_signed_entitlements` filter can turn the requirement back on under the opt-out, never off.

Reuse class-tzsem-ai-services.php, class-tzsem-ai-services-page.php, data/ai-services/capabilities-v1.json, class-tzsem-ai-connector.php and tests/ai-services/run-contract-tests.php; update fixture/matrix assertions to current catalogue, preserve wire compatibility. Actual implementation must pass expiry/revocation/consent, wrong site/company, replay, no Free egress, paid quota/concurrency, downgrade/disconnect, outage and installed WP staging #543/#551/#584. No claim that current code already enforces every target.


## AI funding and subscription catalogue — 19 December 2026
| AUD | Assistant BYOK | Assistant managed | Team BYOK | Team managed |
|---|---:|---:|---:|---:|
| Monthly | 79 | 99 | 199 | 249 |
| Annual | 790 | 990 | 1990 | 2490 |
| Founding monthly (12 months) | 59 | 79 | 149 | 199 |

**AI budget policy:** Managed and BYOK both require a mandatory owner-configured monthly company budget and per-request domain/field limits; managed additionally requires an approved internal cost ceiling. No fixed included provider-cost allowance is approved. Logical quotas remain separate. Canonical policy: Titan Zero #707/#1089.

Two paid tiers, customer-funded AI only (BYOK). Assistant A$79/month and Agent Team A$199/month (AUD), with no included model calls or usage credits. Sales remain gated pending release approval. Communications always customer-funded and directly billed. Plugin-origin voice and missed-call automation excluded. Free has zero Titan-hosted processing. Existing logical quotas unchanged. Deterministic-first routing, lightweight AI, advanced AI, selective Zero/Infinity/Unity reasoning. Atomically reserve and settle actual AI provider costs, including embeddings and fan-out; hard caps, receipts, alerts, encrypted keys, tenant isolation. No managed fallback or prepaid included usage; pause affected inference at the owner budget. Preserve deterministic/manual workflows and export. Benchmark costs and GST before public billing. [Canonical catalogue #707](https://github.com/Masterleeaus/Titan-Zero/issues/707), [admission #1089](https://github.com/Masterleeaus/Titan-Zero/issues/1089), [plugin #584](https://github.com/Masterleeaus/Scheduling-Enquiries-Manager/issues/584).
