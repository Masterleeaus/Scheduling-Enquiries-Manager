# Native Titan Zero company pairing (compatibility contract)

Status: local side implemented and tested (`includes/class-tzsem-central-tenant.php`, `class-tzsem-ai-pairing.php`, `class-tzsem-central-entitlements.php`). The wire format `central-pairing/1` (owner decision on #451) and the plan read `tzfd-entitlements/1` match Central's code (`apps/control-api/src/front-desk-pairing.mjs` and `front-desk-signature.mjs`, Central PR #191, migration 0044), checked in a local loopback run against Central's real handler in December 2026. The default Central address is `https://titanzero.pro` (owner decision 2026-12-13). Not live yet: Central's routes stay off until `TITAN_FRONT_DESK_PAIRING_ENABLED=1` on the server.

## Governing boundary
See [current product architecture](SINGLE-PLUGIN-AI-SERVICES-ARCHITECTURE.md) and #551/#584. Legacy Central-named wire fields identify compatibility only; no Central/Logto service authority. Standalone Free never initiates Titan-hosted requests or telemetry. Paid BYOK calls require active entitlement, verified binding and consent; no Free hosted allowance. The technical details below must be validated against current source and signed contracts before enabling any service.

## 1. Where the local integer `company_id` is used

Scheduling & Enquiries Manager has one site-local company scope. `TZSEM_Local_Business::id()` returns `1` on every site, and `TZSEM_Scoped_Store::company_id()` wraps it. The value is a `bigint unsigned` column, not a Central identifier.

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

Rule set by this change: the local integer stays as it is. The only value sent to the hosted service as a company identifier is a canonical Central company UUID stored in the pairing reference. Those two are never interchangeable (`TZSEM_Central_Tenant::is_company_uuid()` rejects every integer).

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

- Request: `POST` JSON `{"contract":"central-pairing/1","site":"<site id>","nonce":"<32 hex>","code":"<pairing code>"}` with headers `X-TZFD-Contract: central-pairing/1`, `X-TZFD-Site`, `X-TZFD-Timestamp` (Unix seconds, Central allows 300 s) and `X-TZFD-Nonce` (the body nonce). The pairing code is single use, 16 to 128 characters of `A-Z a-z 0-9 _ -`, and is sent once.
- Response: HTTP 200 with a JSON body that carries exactly eight signed fields: the seven assertion fields (`contract`, `site`, `company_uuid`, `operations`, `nonce`, `issued_at`, `expires_at`) and `feature_endpoint`, the AI endpoint. The response carries no other field: a missing field, an extra field or a `secret` field is refused. `feature_endpoint` must be https on the host of the pairing endpoint. After a verified pairing it sets the AI connector endpoint. The response is signed in the `X-TZFD-Timestamp`, `X-TZFD-Nonce` and `X-TZFD-Signature` headers. The `X-TZFD-Nonce` must echo the request nonce.
- The fields and the signature are checked by `TZSEM_Central_Tenant::connect()`. Only a verified assertion is stored. A refused exchange leaves the existing pairing and credential unchanged.
- Per-site secret: delivered out of band through the secret store, provisioned by the Central operator. It is not in the pairing response body, not in any header and not in the request. The plugin reads it with `TZSEM_Central_Tenant::provisioned_secret()` from the constant `TZSEM_CENTRAL_SITE_SECRET` or the filter `tzsem_central_site_secret`. It must be at least 32 characters. Without it, pairing sends nothing and returns `secret_missing`.
- The secret value must never appear in code, tests, docs, PR text or comments. Tests generate it at run time.

## 3b. Plan from Central (contract tzfd-entitlements/1)

After pairing, the plugin reads the site's plan from Central with `GET <Central address>/api/tzfd/entitlements` (`TZSEM_Central_Entitlements`): headers `Authorization: Bearer <per-site secret>`, `X-TZFD-Contract: tzfd-entitlements/1`, `X-TZFD-Site`, `X-TZFD-Timestamp`, `X-TZFD-Nonce`. Central answers `{"contract":"tzfd-entitlements/1","site":"<site id>","plan_level":"free|assistant|agent_team"}`; the level comes from the company's PayPal subscription to a Front Desk plan.

| Central says | Hosted AI on this site |
| --- | --- |
| `free` | Free local features only (including local FAQ fallback); no hosted AI or telemetry |
| `assistant` | Titan Zero AI Assistant |
| `agent_team` | Titan Zero AI Agent Team, which includes the Assistant |
| no answer (offline, 429, 503, invalid) | the last confirmed plan, until the 12-hour cache expires, then Free |
| 401 (site revoked or secret not accepted) | Free at once |

The plan is read right after explicit pairing and when the administrator presses **Check plan now**. Hourly WP-Cron refresh is restricted to a current verified paid plan for the paired site and company. Free or expired plans do not poll automatically, including stale cron events; an owner can explicitly check the plan after renewal or expiry. Local booking, customers, calendars and rules never depend on it. Details: `docs/AI-SERVICE-CONNECTOR-CONTRACT.md`, section "Plan from Titan Central".

## 4. Setup

The AI Services page (`TZSEM_AI_Services_Page`) shows the Titan Central address, the Site ID for Titan Central and the plan from Central, and lists these steps. Connect calls `TZSEM_AI_Pairing::pair()`, which calls `TZSEM_Central_Tenant::connect()`. The connect control is enabled once the site holds a site secret. Disconnect removes the Central pairing, its credential and the cached plan (`TZSEM_AI_Connector::disconnect()`).

Operator (Central side, once per site):

1. Take the **Site ID for Titan Central** from the site's AI Services page (or choose one and set it with `TZSEM_CENTRAL_SITE_ID`).
2. Provision the site for the company with Central's `provisionSiteSecret`. It returns the 64-hex site secret once. Add it to Central's site secrets file (`TITAN_FRONT_DESK_SITE_SECRETS_FILE`).
3. Make sure `TITAN_FRONT_DESK_OPERATIONS` includes `hosted.request` (the plugin refuses hosted AI calls without it) and that `TITAN_FRONT_DESK_FEATURE_ENDPOINT` is https on `superchargedat.work` or `app.superchargedat.work`.

Site owner (WordPress server), in `wp-config.php` above "That's all, stop editing". Placeholders only; the real secret comes from the operator and is never committed or pasted into a page:

```php
define( 'TZSEM_CENTRAL_SITE_SECRET', 'REPLACE_WITH_THE_64_HEX_SITE_SECRET' );
// Optional. Only when the operator gives you another Central address (default https://titanzero.pro):
// define( 'TZSEM_CENTRAL_URL', 'https://titanzero.pro' );
// Optional. Only when the operator chose the site id for you:
// define( 'TZSEM_CENTRAL_SITE_ID', 'REPLACE_WITH_THE_SITE_ID' );
```

Then:

1. Sign in to SuperchargedAt.Work with the Titan Zero (Central) login, pick the company in Central's company list and create a pairing code. (Owner decision, 2026-11-18: the site owner enters a pairing code shown by Titan Zero.) Codes last 15 minutes by default and work once.
2. On the AI Services page, enter the code and press **Connect hosted account**.
3. Check the status: paired, and the plan from Titan Central. The credential is never shown. Grant consent for the data types the hosted service may receive.

## 5. Troubleshooting

| Symptom | Likely cause | Action |
| --- | --- | --- |
| Hosted AI answers `not_configured` | No pairing, pairing expired, or site id changed | Reconnect the site with a new pairing code. Local booking is unaffected. |
| Connect refused with `company_reassign_required` | Site is already paired to another company | Disconnect first, then pair again. Reassignment needs an explicit owner action. |
| Connect refused with `replayed` | The same assertion was submitted twice | Create a new pairing code and retry. |
| Connect refused with `stale` | Site clock is more than five minutes off | Fix the server time, then retry. |
| Connect refused with `bad_signature` | Credential does not match the assertion (for example after rotation) | Pair again. Do not copy credentials between sites. |
| Connect refused with `contract_unsupported` | Hosted side uses another pairing contract version | Update the plugin or the hosted service so both use the same version. |
| "did not accept this pairing code" | Central 403: the code is unknown, used or expired, or the site id is not provisioned | Create a new code. Check that the operator provisioned this Site ID. |
| "Titan Central has this site under another company" | Central 409 `company_change_required` | Create the code in the company the site belongs to, or have the operator disconnect the site first. |
| "Titan Central could not finish pairing this site" | Central 503: the site secret is not in Central's secrets file, or it differs | Operator: put the site's current secret in `TITAN_FRONT_DESK_SITE_SECRETS_FILE`. The code is not used up. |
| "too many tries" | Central 429 rate limit | Wait a minute and try again. |
| Plan shows "did not accept this site" | Central 401: the site was revoked, or its secret was rotated | After a rotation, put the new secret in `wp-config.php` and press Check plan now. After a revocation, pair again under a new Site ID. |
| Hosted Assistant or Agent Team answers `plan_required` | The plan from Central is Free, or the last confirmed plan expired | Check the plan on the AI Services page; subscribe in the Titan account. Local features are unaffected. |

Disconnecting removes the pairing and credential only. Bookings, customers, settings and the local integer `company_id` stay as they were.

## 6. Open items

- Contract: `central-pairing/1` and `tzfd-entitlements/1` now match Central's merged code (PR #191, migration 0044), checked in a local loopback run against Central's handler. Central marks the entitlements shape provisional until #285 is closed.
- Central address: `https://titanzero.pro`, Central's sign-in address (owner decision of 2026-12-13 on #533, replacing `central.titanzero.io` from issue #456). It is the default (`TZSEM_AI_Pairing::DEFAULT_CENTRAL_URL`); `TZSEM_CENTRAL_URL` or the filter `tzsem_central_url` changes it.
- Admin connect and disconnect screen (enter the pairing code): built on the AI Services page (#452), with the setup steps, the Site ID and the plan from Central.
- Live end-to-end pairing against a deployed Central: not run. It needs Central's routes switched on (`TITAN_FRONT_DESK_PAIRING_ENABLED=1`), an nginx location for `/api/tzfd/`, a provisioned site and a pairing code.
- After a secret rotation the AI connector keeps signing hosted calls with the secret stored at pairing until the site is paired again. The plan check already uses the new secret from `wp-config.php`.

## 7. Task breakdown and status (issue #456)

| Task | Status on main |
| --- | --- |
| Baseline: no endpoint constant, filter or default on main (`grep -rn TZSEM_AI_PAIRING_ENDPOINT` and `grep -rn titanzero.pro` return nothing) | Recorded here |
| Endpoint URL decision recorded | Done (section 6) |
| Pairing endpoint constant or filter with https-only validation | Done: default `https://titanzero.pro/api/tzfd/pair`, constant `TZSEM_AI_PAIRING_ENDPOINT`, filter, and the Central address setting `TZSEM_CENTRAL_URL` |
| Pairing handshake and entitlement fetch, admin connect and disconnect | Done in code and offline tests (`run-pairing-tests.php`, `run-central-entitlements-tests.php`); live run open (#458) |
| Hosted Central contract (#186) text and signing keys | Matches Central's merged code; owner sign-off on #285 still open |
| Per-site secret issuance | Out of band through the secret store, provisioned by the Central operator (section 3a). Decided by the owner on #347. |
| Live end-to-end test against the hosted service | Needs the hosted service; issue #458 |

## 8. Task breakdown for #451

Each task is independently verifiable. "Done" means evidence on main.

| # | Task | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Accept `central-pairing/1` and the seven assertion fields (plus `feature_endpoint`, the eighth field decided on #347) as the plugin contract | Done (owner decision on #451) | This document; `class-tzsem-central-tenant.php` `CONTRACT` and `assertion_fields()` |
| 2 | Verify assertion signature, timestamp, nonce, site, company UUID, lifetime and replay | Done | `tests/central-tenant/run-central-tenant-tests.php`, run by `.github/workflows/tests.yml` (step "Central company pairing tests") |
| 3 | Refuse hosted calls on unpaired, expired, mismatched or unsupported pairings, with no budget charge | Done | `class-tzsem-ai-connector.php` (`TZSEM_Central_Tenant::resolve()` before transport); `tests/ai-connector/run-ai-connector-tests.php` (`not_configured`, no transport call) |
| 4 | Keep the local integer `company_id` out of the hosted call and out of company UUID checks | Done | `is_company_uuid()` rejects integers; test "local integer 1 is not a company UUID" in the central tenant runner |
| 5 | Admin screen to enter a pairing code | Done (#452; standalone shim suite passes, not run inside WordPress) | `class-tzsem-ai-services-page.php` connect form; `tests/unit/ai-services-admin-tests.php` (enabled gate, disconnect clears Central pairing) |
| 6 | Confirm the Central contract | Matches Central's code; owner sign-off on Central #285 open | `front-desk-pairing.mjs` and `front-desk-signature.mjs` in Central; local loopback run against Central's handler |
| 7 | Wire the owner-decided endpoint URL as an https-only default | Done | `TZSEM_AI_Pairing::DEFAULT_CENTRAL_URL`, `central_url()`, `endpoint()`; tests A1, A11 to A16, I4, I5 |
| 8 | Live pairing end to end against the hosted service | Open: needs Central's routes on and a provisioned site | Not run |
