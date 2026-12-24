# Native Titan Zero service connector contract

Status: implemented for the plugin side (`includes/class-tzsem-ai-connector.php`). Titan Zero implements the server side (`POST /api/tzfd/v1/ai`; [Titan Zero connection guide](https://github.com/Masterleeaus/Titan-Zero/blob/main/docs/FRONT_DESK_CONNECTION.md)); no production activation is asserted here. Every test in this repository uses a fake transport (`tests/ai-connector/run-ai-connector-tests.php`).

One connector serves hosted requests in the single Scheduling & Enquiries Manager plugin. The legacy `free_ai` capability is accepted only as a compatibility wire label; Free (the **Free — Smart Tasks** segment) is local-only. Local booking never depends on the connector. Every failure returns a structured result with `use_local => true`; this permits local/manual fallback only for non-mutating assistance, never a second booking or other write after an uncertain remote effect.

This document covers the `tzsem-ai/1` connector and the pairing flow only. The signed service-contract route (`POST /titan-zero-scheduling-enquiries-manager/v1/service-contract`, contract v1, used by paid Titan Zero hosted services) is a separate contract. Its operation status is in `docs/CONTRACT-V1-READINESS.md`.

## Governing boundary
See [current product architecture](SINGLE-PLUGIN-AI-SERVICES-ARCHITECTURE.md) and #551/#584. Titan Central/Logto is retired and Supercharged is now Titan Zero; Central-named identifiers (`central-pairing/1`, `TZSEM_CENTRAL_*`, `TZSEM_Central_*`, `tzsem_central_*`) and the `X-TZFD-*`/`tzfd-*` names are legacy wire and code names kept for compatibility. Standalone Free never initiates Titan-hosted requests or telemetry. Paid calls (any of the four paid segments, managed or BYOK funding) require active signed entitlement, verified binding and consent; no Free hosted allowance. The technical details below must be validated against current source and signed contracts before enabling any service.

## Plugin API for feature lanes

```php
$result = TZSEM_AI_Connector::request( 'faq.answer', array( 'question' => '...' ) );
if ( $result['ok'] ) { /* use $result['data'] */ } else { /* use local rules; $result['status'] says why */ }
```

Result keys: `ok`, `status`, `use_local` (always true unless ok), `contract`, `data`; plus `missing_scopes` (scope_not_granted). Consent, scopes, budget and plan gate every feature. `faq.answer`, `faq.embed_query`, `faq.suggest_batch`, `insight.monthly` and `assistant.turn` require the wire plan level `assistant` or `agent_team` from Titan Zero (see "Plan from Titan Zero" below); `agent.run` requires `agent_team`. These are legacy wire values; which public segments yield them is owned by Titan Zero #707/#1014 and not yet defined. Without the required plan the result is `plan_required` and nothing is enqueued or sent. The hosted service enforces the same plan at its side.

Statuses: `ok`, `feature_not_allowed`, `invalid_request`, `consent_required`, `not_configured`, `scope_not_granted`, `plan_required`, `allowance_exhausted`, `busy`, `offline`, `service_error`, `invalid_response`, `contract_unsupported`.

Other methods: `status()` (never returns the secret), `usage( $period )`, `configure( $endpoint, $site_id, $secret )`, `grant_consent( array $scopes )`, `revoke_consent()`, `set_entitlements( array $tiers )`, `disconnect()`, `features()`, `budget_limits()`, `disclosure()`, `events()`, `clear_events()`, `retention_days()`, `set_retention_days( int $days )`.

## Privacy disclosure, event log and retention

- `disclosure()` returns a structured array (provider, data classes, quota, consent version, owner decisions). It is the single definition; it does not return a string. `setup_notice()` builds the notice text and terms link from it, both filterable. The consent wording and the 30-day retention default were approved by the owner on issue #348 (`wording_status` = `owner_approved_issue_348`, `owner_review` = false). The owner confirmed on 2026-11-23 that the terms were legal-reviewed, so the terms link is approved, not draft (`terms_status` = `owner_approved_issue_348`). Consent is stored with `consent_version` (`tzsem-ai-consent-1`). Consent recorded under any other version is ignored, so a changed disclosure needs a fresh grant. `status()` returns the disclosure array, the version and `enabled` (AI is on by default).
- `events()` returns the redacted event log, newest last. Each entry holds only `at`, `feature`, `status` and `latency_ms`. A feature name that is not in the registry is logged as `unknown`. Neither the payload, the response body nor the secret is logged. The log holds at most 50 entries (`EVENT_LIMIT`).
- `set_retention_days( int $days )` accepts an integer from 1 to 365 (default 30). Events older than the window are pruned on the next write. Other integers and non-integer values are refused.
- `clear_events()` deletes the whole log. Revocation and `disconnect()` do not clear it. Usage counters and monthly budgets are kept separately and are not pruned by retention.
- Logging is best effort. It is skipped when the budget lock is busy, so it never delays or fails a request.

## Feature registry

| Feature | Scopes required | Monthly safety meter | Wire plan level from Titan Zero |
|---|---|---|---|
| `faq.answer` | faq.read | model_fallback 200 | `assistant` or `agent_team` |
| `faq.embed_query` | faq.read | embedding 800 | `assistant` or `agent_team` |
| `faq.suggest_batch` | faq.read | faq_batch 16 | `assistant` or `agent_team` |
| `insight.monthly` | reports.read | insight 4 | `assistant` or `agent_team` |
| `assistant.turn` | faq.read, customer.read | none (server meters) | `assistant` or `agent_team` |
| `agent.run` | booking.read, booking.write, customer.read | none (server meters) | `agent_team` |

The existing per-site counters are safety meters for paid work; they are not included Free credits or a Free fallback. The canonical paid budget and token-cap policy lives in Titan Zero #1089 and plugin #584.

## Consent and permissions

- Consent is off by default. `grant_consent()` must be called by a site administrator, with the scopes they accept. Unknown scopes are dropped.
- The model never grants itself a scope. Write scopes (`booking.write`) need an explicit admin grant.
- `revoke_consent()` takes effect on the next call. No transport call is made after revocation.
- Entitlements (`free_ai`, `assistant`, `agent_team`, legacy wire values) shown by `status()` are set from Titan Zero's plan level by `TZSEM_Central_Entitlements`. `free_ai` is a compatibility identifier, not remote permission. The plan gate reads the signed, paired and current cached entitlement through `TZSEM_AI_Services::resolve()`.

## Wire format

`POST <endpoint>` (https only), `Content-Type: application/json`.

Request headers:

| Header | Value |
|---|---|
| `X-TZFD-Contract` | `tzsem-ai/1` |
| `X-TZFD-Site` | site id (`^[A-Za-z0-9_.-]{1,64}$`) |
| `X-TZFD-Timestamp` | Unix seconds |
| `X-TZFD-Nonce` | 32 random hex characters, new per request |
| `X-TZFD-Signature` | `sha256=` + HMAC-SHA256 of `<timestamp>.<nonce>.<body>`, keyed with the site secret |

Request body (max 16 KB):

```json
{"contract":"tzsem-ai/1","site":"<site id>","feature":"faq.answer",
 "consent":{"version":"tzsem-ai-consent-1","scopes":["faq.read"]},
 "payload":{ ... }}
```

Response body (max 64 KB), HTTP 200 required:

```json
{"contract":"tzsem-ai/1","site":"<site id>","status":"ok|allowance_exhausted|service_error|contract_unsupported",
 "data":{ ... },
 "usage":{"tokens_in":0,"tokens_out":0,"embedding_tokens":0,"cache_hit":false}}
```

Response headers `X-TZFD-Timestamp`, `X-TZFD-Nonce` (must echo the request nonce) and `X-TZFD-Signature` (over `<timestamp>.<nonce>.<body>`) are all required. The plugin rejects a response when:

- the signature does not match, or the timestamp is more than 300 seconds from the site clock;
- the nonce is not the one just sent (replayed or cross-request response);
- the body names a different site (tenant mismatch);
- the body is not JSON, is over 64 KB, or carries an unknown status.

## Budget and concurrency

- Reservation happens before any transport call. Each reservation is a read-modify-write under an atomic `add_option` lock (`tzsem_ai_budget_lock`, stale after 10 seconds). A request that cannot take the lock returns `busy` without a call.
- A reservation is released on `offline`, `invalid_response` or a signed `allowance_exhausted`, when nothing reached the model. Other outcomes keep it, which is conservative.
- No Free hosted allowance exists (issue #542). Paid requests retain metering, receipts, durable accounting and the server emergency stop. If the service answers a paid request with signed `allowance_exhausted`, `data.reason` may be `site_cap`, `company_cap`, `service_cap`, `site_requests`, `paused` or `rate_limited`. The plugin passes the reason on in `data` and stores a hold (`tzsem_ai_server_hold`): budgeted features then answer `allowance_exhausted` locally, with no request, until the hold ends. `site_cap`, `company_cap` and `site_requests` hold until the service's next month (midnight on the 1st, Australia/Melbourne); `service_cap` one hour; `paused` and a missing reason 15 minutes; `rate_limited` one minute. Plan-level features are not held. `status()` shows the hold as `server_hold`; `clear_server_hold()`, `configure()` and `disconnect()` clear it.
- Usage counters are kept per month in `tzsem_ai_usage_YYYY-MM` (autoload off). Counters are best effort and skipped when the lock is busy. The month 13 back is removed on write.

## Fail-safe rules

- Unset endpoint, missing secret, or no consent: returns before any transport call.
- Transport error or timeout: `offline`, with `use_local => true`.
- Secret is sent only in the HMAC, never in a result, status, usage record, or log line.

## Pairing (issue #347, contract central-pairing/1)

The site owner enters a single-use pairing code shown by Titan Zero on the AI Services screen (Connect hosted account). The plugin class is `TZSEM_AI_Pairing` (`includes/class-tzsem-ai-pairing.php`). The signed assertion is verified and stored by `TZSEM_Central_Tenant::connect()` (`includes/class-tzsem-central-tenant.php`).

- Titan Zero address: the constant `TZSEM_SUPERCHARGED_URL`, else the older constant `TZSEM_CENTRAL_URL`, else the filter `tzsem_central_url`, else `https://titanzero.pro` (owner decision 2026-12-13). The constant names are legacy. https with a host, no userinfo, query or fragment.
- Endpoint: the constant `TZSEM_AI_PAIRING_ENDPOINT`, else the filter `tzsem_ai_pairing_endpoint`, else `<Titan Zero address>/api/tzfd/pair` (`https://titanzero.pro/api/tzfd/pair`). A filter returning `''` turns pairing off. Nothing is sent until an administrator enters a code. Only https, with a host and no userinfo, is accepted. The returned `feature_endpoint` must be https with an exact host in the allowlist: default `titanzero.pro` (canonical Titan Zero platform), `superchargedat.work` and `app.superchargedat.work` (legacy migration compatibility), replaceable by the filter `tzsem_ai_feature_hosts`. The marketing domain `titanzero.io` is not a default trusted feature host. Other subdomains, lookalikes, http, an explicit port and userinfo are refused.
- Request: `POST`, `Content-Type: application/json`, headers `X-TZFD-Contract: central-pairing/1`, `X-TZFD-Site: <site id>`, `X-TZFD-Timestamp: <Unix seconds>` and `X-TZFD-Nonce: <the body nonce>` (Titan Zero refuses a request with a wrong contract header with 400), JSON body `{"contract":"central-pairing/1","site":"<site id>","nonce":"<32 hex>","code":"<pairing code>"}`. The plugin accepts 16 to 128 characters of `A-Z a-z 0-9 _ -`; Titan Zero mints single-use codes valid for 24 hours. Timeout 8 seconds, redirects not followed. The code is sent once and is never stored, logged or echoed.
- Site id: the constant `TZSEM_CENTRAL_SITE_ID` when defined, else 32 random hex characters created once and kept across re-pairing. The AI Services screen shows it. Titan Zero binds the site id to the connection when the pairing code is claimed.
- Response: HTTP 200 and a JSON body with exactly eight signed fields: `contract`, `site`, `company_uuid`, `operations`, `nonce`, `issued_at`, `expires_at` and `feature_endpoint`. Any other field, including a `secret`, is refused. The body is at most 16384 bytes.
- Signature: the response carries `X-TZFD-Timestamp`, `X-TZFD-Nonce` and `X-TZFD-Signature: sha256=<hex>`, an HMAC-SHA256 over `<timestamp>.<nonce>.<raw body>` with the per-site secret. The `X-TZFD-Nonce` must echo the request nonce. `connect()` then checks the signature, timestamp skew, site, company UUID, nonce, issue and expiry times, lifetime and replay.
- Per-site secret: delivered out of band. Titan Zero shows it once when a company admin creates the site connection. It is not in the request, the response body or any header. The plugin reads it with `TZSEM_Central_Tenant::provisioned_secret()` from the constant `TZSEM_CENTRAL_SITE_SECRET` or the filter `tzsem_central_site_secret` (at least 32 characters). Without it, nothing is sent and the result is `secret_missing`.
- On success the assertion is stored by `TZSEM_Central_Tenant::connect()`, then `feature_endpoint` and the secret (from the secret store, never from the response) are set on the AI connector, and consent is revoked. A repeat pairing for the same company is a rotation. A pairing for a different company needs an explicit reassignment and is refused otherwise.
- On any refusal or transport error the existing pairing, credential and consent are left unchanged.
- Results: `paired`, `pairing_off`, `invalid_code`, `site_invalid`, `secret_missing`, `busy`, `offline`, `rejected` (400, 403 `pairing_refused`, 409 `replayed`, other), `company_change_required` (409), `rate_limited` (429), `unavailable` (503), `invalid_response` (with a `reason`, for example `fields_mismatch`, `bad_signature`, `stale`, `nonce_not_echoed`, `company_reassign_required`). Refusals carry `http_status` and the server's short `error` token as `reason`, never the body. Lock: one pairing at a time, a lock older than 30 seconds is taken over.
- Server obligations (Titan Zero `server/infrastructure/front-desk/service.ts`): accept each pairing code once only, rate-limit attempts, return exactly the eight fields with `feature_endpoint` on an allowed host, signed with the per-site secret, and never return the secret. `operations` must include `hosted.request`, or hosted AI calls stay `not_configured` after pairing.
- After a successful pairing the plugin reads the site's plan once (`TZSEM_Central_Entitlements::refresh()`); see below. Pairing makes no hosted AI request.

## Plan from Titan Zero (contract tzfd-entitlements/1)

Class `TZSEM_Central_Entitlements` (`includes/class-tzsem-central-entitlements.php`). Titan Zero route `GET /api/tzfd/entitlements`.

- Address: the pairing endpoint with `/pair` replaced by `/entitlements` (`https://titanzero.pro/api/tzfd/entitlements`), so the secret only goes to the Titan Zero host the site paired with.
- Request: `GET`, no body, headers `Authorization: Bearer <per-site secret>` (64 lower-case hex), `X-TZFD-Contract: tzfd-entitlements/1`, `X-TZFD-Site`, `X-TZFD-Timestamp`, `X-TZFD-Nonce` (fresh). Timeout 8 seconds, no redirects. Sent only while the site holds a pairing. The secret is the secret store's (after a rotation the operator puts the new one there), else the one stored at pairing.
- Response 200: `{"contract":"tzfd-entitlements/1","site":"<site id>","plan_level":"free|assistant|agent_team"}`, at most 4096 bytes. Another contract, another site or an unknown level is `invalid_response`. The native #1014 paid reply may include optional key_mode, renews_at, addons, usage and usage_period after the unchanged three compatibility fields; current plugin plan handling consumes the legacy level, and optional metadata display requires separate verified consumer support. These metrics are not an included AI allowance.
- Effect: the level is cached in `tzsem_ai_services_entitlement` for 12 hours (filter `tzsem_central_entitlements_ttl`, 1 to 48 hours): `free` gives local-only Free (and no hosted permission), `assistant` the reactive/assistive hosted features, `agent_team` those plus governed `agent.run`. `plan_level` is a legacy wire value; the five-segment mapping is owned by Titan Zero #707/#1014.
- Failures: offline, 429, 503, 409, 400 or an invalid answer leave the cache as it is, so the site keeps its last confirmed plan until the cache expires and then falls back to Free. 401 (site revoked, or a secret Titan Zero no longer accepts) removes the cached plan at once. Disconnect removes it too.
- When: right after explicit pairing and on the administrator's **Check plan now** button. Hourly WP-Cron (`tzsem_central_entitlements_refresh`) is maintained only for a current, company-scoped paid entitlement with a matching verified signed site pin. Free, expired, revoked, unverified or mismatched sites do not poll automatically; stale scheduled jobs clear themselves without transport. After expiry or a downgrade, the owner can explicitly check the plan to recover paid service. Deactivation and uninstall clear the hook.
- Results: `ok` (with `plan_level`), `not_paired`, `central_off` (legacy token: plan endpoint turned off), `secret_missing`, `offline`, `unauthenticated`, `rate_limited`, `unavailable`, `replayed`, `rejected`, `invalid_response`. No result, option or log holds the secret or the response body.

Tests: `tests/central-tenant/run-central-entitlements-tests.php` (offline, a fake server that checks every header, the bearer, freshness and nonce reuse).

Tests: `tests/ai-connector/run-pairing-tests.php`, offline, run in CI. The secret used by the tests is generated at run time.

## Server obligations (not in this plugin)

The hosted service must check the nonce for replay within the signature window, check tenant scope from `X-TZFD-Site`, enforce its own budgets before provider calls, and sign every response. Checkout is out of scope for this contract. Pairing codes and the pairing endpoint are covered in the Pairing section above.

## Known gaps

- Screen layout for consent and connection is tracked in the AI Services view (#46).
- No approved-answer cache or cost report yet (#43 acceptance). Usage records token counts only; no cost calculation.
- The plan check was first checked in a local loopback run against the retired Central handler (historical, December 2026). Titan Zero now serves `tzfd-entitlements/1`; a run against Titan Zero staging is not recorded here (Titan Zero #477/#1014).

## Connected booking create (Titan Zero #477 / plugin #551)

The WordPress pairing exchange is locally serialized across concurrent dashboard requests: a true first-insert lease with a random owner token, fresh database reads, exact stale takeover/renewal and exact-owner release. A prior request that lost its lease cannot store a later signed assertion or unlock its successor. Failed transport releases its lease; a crashed lease expires conservatively after 120 seconds.

Separate from hosted AI, with no model usage. Standalone booking forms remain local unless explicitly mapped by an administrator using the Connected booking setup screen. The screen requires a valid paired canonical origin, native site grant, an empty local form with one appointment field and single-capacity mapped services, and explicit owner review. An owner mapping is immutable in this screen: use a new empty form rather than rebinding one with native history or pending recovery. The save shares a live per-form authority mutex with single/series local writers and blocked-time writes, rechecks the exact current form and local count under the lock, and uses a first-insert only option. The exact local form structure and configured email field are pinned to the approved mapping. If a later edit changes either, native reads and new bookings fail closed; there is no local fallback. Restore the exact reviewed form or prepare a new empty form, never silently rebind. Historical unpinned owner options are refused until deliberately reconciled; previously deployed wp-config operator mappings remain explicit operator authority. Original recovery remains bound to its immutable mapping and previously authorized exact payload. Existing operator mappings in `wp-config.php` remain supported; operator config changes require quiescence and reconciliation. Example (replace every identifier with verified records):

```php
define( 'TZSEM_CONNECTED_BOOKING_FORMS', array(
    7 => array(
        'local_company_id' => 1,
        'company_uuid' => '11111111-1111-4111-8111-111111111111',
        'calendar_id' => '22222222-2222-4222-8222-222222222222',
        'timezone' => 'Australia/Melbourne',
        'field' => 'fieldname1',
        'services' => array( 'local-stable-service-id' => '33333333-3333-4333-8333-333333333333' ),
        'name_field' => 'fieldname2',
        'phone_field' => 'fieldname3', // optional; form's configured email is also used
    ),
) );
```

Only a public single instant-booking submission with one unit and a mapped stable service ID is supported. The operator must validate mapping and timezone, pairing company, privacy disclosure/customer consent, server-side connection grant and actual availability before enabling a form. The canonical server checks pricing and availability; no local price or company identifier is submitted. Group bookings, requests, admin changes, recurrence, payments, cancellation/reschedule, customer photos and migration of existing local records are not connected by this slice. Do not offer those workflows on an opted-in form until separately integrated. The public connected picker requests native free slots for the chosen mapped service and local date via signed `/api/tzfd/v1/booking-availability`; it conveys only local clock times to the browser. Catalogue and availability are read-only, contain no customer PII and require the live grant, current nonce and canonical pairing-origin pin. If the remote service is unavailable or revoked, no local slots or booking fallback are shown. Do not activate solely because this code exists.

POST uses the fixed canonical HTTPS endpoint `https://titanzero.pro/api/tzfd/v1/bookings` with the current stored pairing secret, contract and audience, fresh timestamp and nonce, and a durable opaque key derived from the mapped canonical payload using a site-local persistent random key. Identical submissions recover the same booking. Keep the identity option across reinstalls/credential rotation while recovering uncertain requests; changing mapping, request details or identity key is not a retry. Do not delete it or switch a connected form to local mode until outstanding requests are reconciled. Verify signed success, exact site, request key, nonce and booking UUID/version/status. Unsigned errors, timeout, revoked pairing or invalid receipt do not confirm anything and must never cause local fallback. A recovered non-confirmed booking is not represented as confirmed. No local row or legacy local post-commit notification is generated on this branch. Existing remote booking management is via Titan Zero.

After a connected form is submitted, the browser tab retains only a random 256-bit recovery token, not booking or contact details. WordPress keeps the exact canonical envelope encrypted with its site-derived AES-GCM key in a non-autoloaded option for at most 30 minutes of authorised recovery; scheduled expiry deletes the ciphertext. The cleanup event is established before the original ciphertext becomes visible; a true atomic first insert never overwrites the token or deletes a competing original, and only an exact matching record may be sent. The public recovery button sends the opaque token by POST with a nonce, validates the current exact site/form/company/mapping and pairing, then replays the *same* original idempotency identity and verifies the fresh signed receipt. Session storage is scoped to the browser tab. Missing, expired, changed, revoked or invalid records remain unconfirmed: contact the business for reconciliation and do not submit another request. No new submit is offered in the tab until the original receipt is verified as confirmed. Clearing browser storage or closing the tab loses this recovery capability, not the native booking; contact the business if the outcome is uncertain. WordPress cron must be healthy for timely ciphertext deletion; a bounded sweep on later active-site traffic removes missed expirations, and deactivation/uninstall clears these temporary recovery options and queued expiry events regardless of durable-data retention settings.

This is an operator-gated rollout, not a live release. Requires Titan Zero #477 and actual end-to-end staging; test fixtures use disposable WordPress and native PostgreSQL, never live customer data.

## Current reply handling (#656, 24 December 2026)
Merged 814d3699 includes an unsigned AI-route HTTP 401 probe of the current plan at most every five minutes, only against the same binding generation; a confirming plan-check 401 ends pairing, whereas stale timestamp, bad signature or replay do not themselves end pairing. Verified signed pairing_revoked retains its existing fail-closed behavior. Signed service_error retains only the code allowlist (plan_required, plan_unavailable, permission_denied, feature_unavailable, invalid_payload, service_unavailable, budget_exhausted, rate_limited; unknown values become service_error; unauthorised is the local unsigned-401 reason). Only the explicit no-work set (plan_required, plan_unavailable, permission_denied, feature_unavailable, invalid_payload, unauthorised) releases a local reserved safety unit on service_error; the authoritative company ledger remains native. A signed allowance_exhausted with budget_exhausted pauses budgeted features until the next service month, like company_cap. No signed paid grant, provider key or consent is inferred.

The separate signed data service contract does not allow quote_request.list, quote_request.get or quote_request.photo.get: merged #673 denies all three and direct read helpers even for a forced paid/ticked/key/scoped site. Local enquiry, booking and private photo storage remain usable. No enabling control until #589 has independently verified purpose consent, withdrawal and current binding generation.
