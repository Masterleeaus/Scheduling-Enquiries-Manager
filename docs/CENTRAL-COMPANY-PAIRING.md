# Native Titan Zero company pairing (compatibility contract)

Status: local side implemented and tested (`includes/class-tzsem-central-tenant.php`, `class-tzsem-ai-pairing.php`, `class-tzsem-central-entitlements.php`). Titan Zero at `https://titanzero.pro` hosts the server side: pairing `POST /api/tzfd/pair`, hosted AI `POST /api/tzfd/v1/ai` and the plan read `GET /api/tzfd/entitlements` (Titan Zero `server/infrastructure/front-desk/` and `server/routes/core/front-desk-routes.ts`; [Titan Zero connection guide](https://github.com/Masterleeaus/Titan-Zero/blob/main/docs/FRONT_DESK_CONNECTION.md)). The default address `https://titanzero.pro` is an owner decision of 2026-12-13. No production pairing is asserted by this document; Titan Zero #477/#473 own the canonical-host staging pass.

## Names in this document
Titan Central and its Logto sign-in are retired (Titan Zero #471); Supercharged is now Titan Zero (app `titanzero.pro`, website `titanzero.io`). The plugin keeps earlier names in identifiers for upgrade and wire compatibility: the contracts `central-pairing/1` and `tzfd-entitlements/1`, the `X-TZFD-*` headers, the constants `TZSEM_CENTRAL_SITE_SECRET`, `TZSEM_CENTRAL_SITE_ID`, `TZSEM_CENTRAL_URL` and `TZSEM_SUPERCHARGED_URL`, the `tzsem_central_*` options and filters and the `TZSEM_Central_*` classes. They are names only; they point at Titan Zero. Titan Zero's own admin screen for site connections is currently labelled **Settings > Front Desk** there.

## Governing boundary
See [current product architecture](SINGLE-PLUGIN-AI-SERVICES-ARCHITECTURE.md) and #551/#584. No Central/Logto service authority. Standalone Free (the **Free — Smart Tasks** segment) never initiates Titan-hosted requests or telemetry. Paid calls (Solo Operator, Small Team, Large Team or Multi-Location / Multi-Site, managed or BYOK funding) require active signed entitlement, verified binding and consent; no Free hosted allowance. The technical details below must be validated against current source and signed contracts before enabling any service.

## 1. Where the local integer `company_id` is used

Scheduling & Enquiries Manager has one site-local company scope. `TZSEM_Local_Business::id()` returns `1` on every site, and `TZSEM_Scoped_Store::company_id()` wraps it. The value is a `bigint unsigned` column, not a Titan Zero identifier.

| Area | Storage | Local scope |
| --- | --- | --- |
| Main plugin tables (messages, forms, pipeline, enquiry triage, local services, local customers) | `company_id` columns, mostly `DEFAULT 0` or `DEFAULT 1` | Rows belong to the local company. |
| Booking and call tables (booking inbox, action outbox, call lifecycle, telephone delivery, contact actions, escalation state, local audit, smart-task and pipeline notification outboxes) | `company_id bigint unsigned NOT NULL` | Scoped on every query. |
| Add-on tables (iCal export, calendarless interface, cache, addon records, business schema) | `company_id` columns | Scoped on every query. |
| Slot holds | `company_id varchar(80)` | Uses a resource-catalog identifier, not the integer. Requires `verified_company_id`. |
| Connect bridge | Receives a tenant string and a filter-authorised integer | Maps only through an explicit filter. No guessed tenant mapping. |
| Service contract | `authorize()` requires an integer `tenant_id` | Compares against the actor's local tenant. |
| AI connector (`tzsem-ai/1`) | Uses `site_id` (string), not `company_id` | Local integer is not sent. |

About 127 call sites read the local integer through `TZSEM_Local_Business::id()` or `TZSEM_Scoped_Store::company_id()`. None of them sends it to the hosted service.

Rule set by this change: the local integer stays as it is. The only value sent to the hosted service as a company identifier is the canonical Titan Zero company UUID stored in the pairing reference. Those two are never interchangeable (`TZSEM_Central_Tenant::is_company_uuid()` rejects every integer).

## 2. What is stored

| Option | Holds | Autoload |
| --- | --- | --- |
| `tzsem_central_tenant` | Record version, contract id, site id, company UUID, operations, paired time, expiry. No secret. | off |
| `tzsem_central_tenant_secret` | Per-site credential (at least 32 characters). | off |
| `tzsem_central_pairing_nonces` | Hashed nonces already used, kept for one hour. | off |
| `tzsem_central_tenant_audit` | Last 20 actions (connect, rotate, reassign, disconnect), company UUID and time. | off |

No option holds the local integer as a company UUID, and no status or audit output contains the credential.

## 3. Rules the hosted call must pass

Before any hosted request, `TZSEM_AI_Connector` calls `TZSEM_Central_Tenant::resolve()`. The call is refused with `not_configured` and no budget is charged unless all of these hold:

- a pairing record exists and has record version 1;
- the site id matches the pairing;
- the company value is a canonical UUID;
- the pairing has not expired. A stored pairing is valid for 365 days from the time it was made, not for the assertion's own lifetime. The filter `tzsem_central_pairing_valid_seconds` can change this, between one hour and 400 days;
- the operation (`hosted.request`) is in the pairing;
- the credential is present.

The pairing assertion itself is checked for: signature (HMAC-SHA256 over timestamp, nonce and raw body), timestamp within 300 seconds, nonce echoed in the signed body, contract id, site match, company UUID, issue time not in the future, lifetime of at most one hour, required fields, and no replay.

## 3a. Pairing handshake and per-site secret (issue #347, owner decision)

- Request: `POST` JSON `{"contract":"central-pairing/1","site":"<site id>","nonce":"<32 hex>","code":"<pairing code>"}` with headers `X-TZFD-Contract: central-pairing/1`, `X-TZFD-Site`, `X-TZFD-Timestamp` (Unix seconds, Titan Zero allows 300 s) and `X-TZFD-Nonce` (the body nonce). The pairing code is single use and valid for 24 hours on the Titan Zero side; the plugin accepts 16 to 128 characters of `A-Z a-z 0-9 _ -` and sends it once.
- Response: HTTP 200 with a JSON body that carries exactly eight signed fields: the seven assertion fields (`contract`, `site`, `company_uuid`, `operations`, `nonce`, `issued_at`, `expires_at`) and `feature_endpoint`, the AI endpoint. The response carries no other field: a missing field, an extra field or a `secret` field is refused. `feature_endpoint` must be https on the host of the pairing endpoint. After a verified pairing it sets the AI connector endpoint. The response is signed in the `X-TZFD-Timestamp`, `X-TZFD-Nonce` and `X-TZFD-Signature` headers. The `X-TZFD-Nonce` must echo the request nonce.
- The fields and the signature are checked by `TZSEM_Central_Tenant::connect()`. Only a verified assertion is stored. A refused exchange leaves the existing pairing and credential unchanged.
- Per-site secret: delivered out of band. Titan Zero shows it once when a company admin creates the site connection; the site owner puts it in `wp-config.php`. It is not in the pairing response body, not in any header and not in the request. The plugin reads it with `TZSEM_Central_Tenant::provisioned_secret()` from the constant `TZSEM_CENTRAL_SITE_SECRET` or the filter `tzsem_central_site_secret`. It must be at least 32 characters. Without it, pairing sends nothing and returns `secret_missing`.
- The secret value must never appear in code, tests, docs, PR text or comments. Tests generate it at run time.

## 3b. Plan from Titan Zero (contract tzfd-entitlements/1)

After pairing, the plugin reads the site's plan from Titan Zero with `GET <Titan Zero address>/api/tzfd/entitlements` (`TZSEM_Central_Entitlements`): headers `Authorization: Bearer <per-site secret>`, `X-TZFD-Contract: tzfd-entitlements/1`, `X-TZFD-Site`, `X-TZFD-Timestamp`, `X-TZFD-Nonce`. Titan Zero answers `{"contract":"tzfd-entitlements/1","site":"<site id>","plan_level":"free|assistant|agent_team"}`, signed over the raw body and echoed nonce (unsigned replies are refused by default; see [entitlement and downgrade](AI-SERVICES-ENTITLEMENT-AND-DOWNGRADE.md)). Titan Zero sets the level from the company's subscription.

`plan_level` is a legacy wire value. Titan Zero's public catalogue now has five segments (Free — Smart Tasks, Solo Operator, Small Team, Large Team, Multi-Location / Multi-Site); how the four paid segments map onto `assistant` and `agent_team` is owned by Titan Zero #707/#1014 and is not yet defined.

| Wire value | Hosted AI on this site |
| --- | --- |
| `free` | Free local features only (including local FAQ fallback); no hosted AI or telemetry |
| `assistant` | Reactive/assistive hosted features (`faq.*`, `insight.monthly`, `assistant.turn`) |
| `agent_team` | Everything `assistant` allows plus governed `agent.run` |
| no answer (offline, 429, 503, invalid) | the last confirmed plan, until the 12-hour cache expires, then Free |
| 401 (site revoked or secret not accepted) | Free at once |

The plan is read right after explicit pairing and when the administrator presses **Check plan now**. Hourly WP-Cron refresh is restricted to a current verified paid plan for the paired site and company. Free or expired plans do not poll automatically, including stale cron events; an owner can explicitly check the plan after renewal or expiry. Local booking, customers, calendars and rules never depend on it. Details: `docs/AI-SERVICE-CONNECTOR-CONTRACT.md`, section "Plan from Titan Zero".

## 4. Setup

The AI Services page (`TZSEM_AI_Services_Page`) shows the Titan Zero address, the Site ID for Titan Zero and the plan from Titan Zero, and lists these steps. Connect calls `TZSEM_AI_Pairing::pair()`, which calls `TZSEM_Central_Tenant::connect()`. The connect control is enabled once the site holds a site secret. Disconnect removes the pairing, its credential and the cached plan (`TZSEM_AI_Connector::disconnect()`).

Titan Zero company admin (once per site):

1. In Titan Zero, create a WordPress site connection (Settings > Front Desk, or `POST /api/front-desk/connections`). The answer shows, once only, the per-site secret, a single-use pairing code valid for 24 hours and the `wp-config.php` lines to paste. A fresh code for the same connection keeps the same secret; revoking the connection ends the site's access.

Site owner (WordPress server), in `wp-config.php` above "That's all, stop editing". Placeholders only; the real secret comes from Titan Zero and is never committed or pasted into a page:

```php
define( 'TZSEM_CENTRAL_SITE_SECRET', 'REPLACE_WITH_THE_64_HEX_SITE_SECRET' );
// Optional. Only when you were given another Titan Zero address (default https://titanzero.pro):
// define( 'TZSEM_SUPERCHARGED_URL', 'https://titanzero.pro' );
// Optional. Only when you chose a fixed site id:
// define( 'TZSEM_CENTRAL_SITE_ID', 'REPLACE_WITH_THE_SITE_ID' );
```

Then:

1. On the AI Services page, enter the pairing code and press **Connect hosted account**.
2. Check the status: paired, and the plan from Titan Zero. The credential is never shown. Grant consent for the data types the hosted service may receive.

## 5. Troubleshooting

| Symptom | Likely cause | Action |
| --- | --- | --- |
| Hosted AI answers `not_configured` | No pairing, pairing expired, or site id changed | Reconnect the site with a new pairing code. Local booking is unaffected. |
| Connect refused with `company_reassign_required` | Site is already paired to another company | Disconnect first, then pair again. Reassignment needs an explicit owner action. |
| Connect refused with `replayed` | The same assertion was submitted twice | Create a new pairing code and retry. |
| Connect refused with `stale` | Site clock is more than five minutes off | Fix the server time, then retry. |
| Connect refused with `bad_signature` | Credential does not match the assertion (for example after rotation) | Pair again. Do not copy credentials between sites. |
| Connect refused with `contract_unsupported` | Hosted side uses another pairing contract version | Update the plugin or the hosted service so both use the same version. |
| "did not accept this pairing code" | Titan Zero refused the code: unknown, used or expired | Create a new code for the connection in Titan Zero. |
| "Titan Zero has this site under another company" | Titan Zero 409 `company_change_required` | Create the code in the company the site belongs to, or revoke the site's connection in the other company first. |
| "Titan Zero could not finish pairing this site" | Titan Zero 503 or the signed answer could not be verified, for example the secret in `wp-config.php` is not the one shown for this connection | Copy the secret shown when the connection was created into `wp-config.php` (or create a new connection). The code is not used up. |
| "too many tries" | Titan Zero 429 rate limit | Wait a minute and try again. |
| Plan shows "did not accept this site" | Titan Zero 401: the site connection was revoked, or its secret was replaced | After a rotation, put the new secret in `wp-config.php` and press Check plan now. After a revocation, pair again under a new Site ID. |
| A hosted feature answers `plan_required` | The plan from Titan Zero is Free, does not include that feature, or the last confirmed plan expired | Check the plan on the AI Services page; subscribe to a paid segment in Titan Zero. Local features are unaffected. |

Disconnecting removes the pairing and credential only. Bookings, customers, settings and the local integer `company_id` stay as they were.

## 6. Open items

- Contract: `central-pairing/1` and `tzfd-entitlements/1` are implemented by Titan Zero (`server/infrastructure/front-desk/contract.ts`, which names this plugin's classes as the counterpart). The plugin's earlier loopback run was against the retired Central handler (Central PR #191, migration 0044); that is historical evidence, not proof against Titan Zero.
- Address: `https://titanzero.pro` (owner decision of 2026-12-13 on #533, replacing `central.titanzero.io` from issue #456). It is the default (`TZSEM_AI_Pairing::DEFAULT_CENTRAL_URL`, a legacy constant name); `TZSEM_SUPERCHARGED_URL`, `TZSEM_CENTRAL_URL` or the filter `tzsem_central_url` changes it. `titanzero.io` is the marketing site, not a pairing or API host.
- Feature hosts: the signed `feature_endpoint` must be on an allowed exact host: `titanzero.pro` (canonical) and the legacy migration hosts `superchargedat.work` and `app.superchargedat.work`. Remove the legacy hosts only when all supported clients have migrated (Titan Zero cutover preflight, #477).
- Admin connect and disconnect screen (enter the pairing code): built on the AI Services page (#452), with the setup steps, the Site ID and the plan.
- Live end-to-end pairing against Titan Zero at `titanzero.pro`: not recorded in this repository. It needs a disposable site, a connection created in Titan Zero and the staging run in Titan Zero #477/#473.
- Segment mapping: which of the five public segments yield `assistant` or `agent_team` on the wire is open in Titan Zero #707/#1014.
- After a secret rotation the AI connector keeps signing hosted calls with the secret stored at pairing until the site is paired again. The plan check already uses the new secret from `wp-config.php`.

## 7. Task breakdown and status (issue #456)

| Task | Status on main |
| --- | --- |
| Endpoint URL decision recorded | Done (section 6) |
| Pairing endpoint constant or filter with https-only validation | Done: default `https://titanzero.pro/api/tzfd/pair`, constant `TZSEM_AI_PAIRING_ENDPOINT`, filter, and the address settings `TZSEM_SUPERCHARGED_URL`/`TZSEM_CENTRAL_URL` |
| Pairing handshake and entitlement fetch, admin connect and disconnect | Done in code and offline tests (`run-pairing-tests.php`, `run-central-entitlements-tests.php`); live run open (#458) |
| Server contract text and signing keys | Implemented by Titan Zero; owner sign-off tracked in Titan Zero #1014/#477 |
| Per-site secret issuance | Out of band: shown once by Titan Zero when a company admin creates the site connection (section 4). Decided by the owner on #347. |
| Live end-to-end test against the hosted service | Needs Titan Zero staging; issue #458, Titan Zero #477 |

## 8. Task breakdown for #451

Each task is independently verifiable. "Done" means evidence on main.

| # | Task | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Accept `central-pairing/1` and the seven assertion fields (plus `feature_endpoint`, the eighth field decided on #347) as the plugin contract | Done (owner decision on #451) | This document; `class-tzsem-central-tenant.php` `CONTRACT` and `assertion_fields()` |
| 2 | Verify assertion signature, timestamp, nonce, site, company UUID, lifetime and replay | Done | `tests/central-tenant/run-central-tenant-tests.php`, run by `.github/workflows/tests.yml` (step "Central company pairing tests", a legacy step name) |
| 3 | Refuse hosted calls on unpaired, expired, mismatched or unsupported pairings, with no budget charge | Done | `class-tzsem-ai-connector.php` (`TZSEM_Central_Tenant::resolve()` before transport); `tests/ai-connector/run-ai-connector-tests.php` (`not_configured`, no transport call) |
| 4 | Keep the local integer `company_id` out of the hosted call and out of company UUID checks | Done | `is_company_uuid()` rejects integers; test "local integer 1 is not a company UUID" in the tenant runner |
| 5 | Admin screen to enter a pairing code | Done (#452; standalone shim suite passes, not run inside WordPress) | `class-tzsem-ai-services-page.php` connect form; `tests/unit/ai-services-admin-tests.php` (enabled gate, disconnect clears the pairing) |
| 6 | Confirm the server contract | Implemented by Titan Zero; owner sign-off open | Titan Zero `server/infrastructure/front-desk/contract.ts` and `service.ts` |
| 7 | Wire the owner-decided endpoint URL as an https-only default | Done | `TZSEM_AI_Pairing::DEFAULT_CENTRAL_URL`, `central_url()`, `endpoint()`; tests A1, A11 to A16, I4, I5 |
| 8 | Live pairing end to end against the hosted service | Open: needs Titan Zero staging and a disposable site | Not run |
