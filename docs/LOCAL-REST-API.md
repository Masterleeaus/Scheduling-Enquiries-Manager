# Local management REST API for owners

The plugin has a REST API for its own records under `/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage`. Owners and site administrators can use it to read bookings, enquiries, customers, services, workers, locations and calendars, and to change the status of a booking or an enquiry, from scripts, a phone shortcut or another app they run.

It is part of the Free plugin and works entirely on the site:

- The index and record reads are local-only, with no default hosted AI transport, telemetry or Titan Zero account. Status changes reuse the existing transaction, notifications and integration hooks: configured mail/SMTP or other site integrations may send notifications. Tests block outbound HTTP and mail transport in the disposable default fixture; that is not a guarantee about arbitrary site configurations.
- Records are always those of the site's own company (`TZSEM_Scoped_Store::company_id()`); an id from another company reads as not found.
- Reads use the plugin's existing readers. The two writes call the same code the admin screens and Titan Zero Invoicing already use, so the status rules, record locks and audit log entries are the same as in the admin.

Code: `titan-zero-scheduling-enquiries-manager/includes/class-tzsem-local-rest-api.php` (`TZSEM_Local_REST_API`).

## Signing in

The API uses WordPress's own authentication. Nothing else is added.

- **Application passwords** (scripts and other apps): in WordPress go to Users > Profile > Application Passwords, add one, and send it with HTTP basic authentication over https. WordPress shows the password once.
- **Logged-in browser** (JavaScript on an admin page): send the `X-WP-Nonce` header with a nonce from `wp_create_nonce( 'wp_rest' )`.

| Who | Metadata index | Record reads | Status changes |
|---|---|---|---|
| Not signed in | No (401) | No (401) | No (401) |
| Signed in without `tz_sem_access` | No (403) | No (403) | No (403) |
| `tz_sem_access` only (including delegated worker/manager roles) | Yes | No (403) | No (403) |
| `tz_sem_access` and `manage_options` | Yes | Yes | Yes |

Location and entity-specific staff grants are not yet mapped into these management routes; delegated users have no record access. The index contains only route metadata and allowed flags, not customer, enquiry, booking or business records.

All management HTTP responses, including errors, carry `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`. The cache policy also covers case variants of the management route, including authorization errors. Other plugin routes keep their existing cache policies.

Record IDs belong only in the route path (positive decimal, no leading zero or overflow); an `id` in query, form or JSON is refused even when it matches. POST status parameters use JSON or URL-encoded form bodies; existing query status is accepted but the body is preferred. Do not put credentials in a URL.

## Errors

Errors are standard WordPress REST errors: `{"code": "...", "message": "...", "data": {"status": N}}`.

| Status | When |
|---|---|
| 400 | A parameter is missing, has the wrong type, is outside its range or not in its list (`rest_invalid_param`, `rest_missing_callback_param`), the from date is after the to date, a page is past the last page (`rest_invalid_page_number`), or the request is malformed (`tzsem_invalid_request`, for example a body on a GET). |
| 401 | Not signed in. |
| 403 | Signed in without the capability the route needs (`rest_forbidden`). |
| 404 | No such record in this company (`tzsem_not_found`), or no such route. |
| 409, 422, 500, 503 | Passed through from the plugin's own status code for a booking status change (see below), or `tzsem_unavailable` (503) when a table cannot be read. |

## Paging

List routes that page take `page` (1 to 100000, default 1) and `per_page` (1 to 100, default 20). They answer with a JSON array and set:

- `X-WP-Total`: how many records match.
- `X-WP-TotalPages`: how many pages there are (0 when nothing matches).

The unpaged lists (workers, locations) set the same headers with all records on one page.

## Routes

All paths below are relative to `/wp-json/titan-zero-scheduling-enquiries-manager/v1`.

| Route | Method | Access | What it returns |
|---|---|---|---|
| `/manage` | GET | index | This list of routes and what the current user may do |
| `/manage/bookings` | GET | owner/admin read | Bookings, newest first (paged) |
| `/manage/bookings/{id}` | GET | owner/admin read | One booking |
| `/manage/bookings/{id}/status` | POST | owner/admin write | Changes the status of every appointment in one booking |
| `/manage/enquiries` | GET | owner/admin read | Enquiries, newest first (paged) |
| `/manage/enquiries/{id}` | GET | owner/admin read | One enquiry |
| `/manage/enquiries/{id}/status` | POST | owner/admin write | Changes the status of one enquiry |
| `/manage/customers` | GET | owner/admin read | Customers, newest first (paged) |
| `/manage/customers/{id}` | GET | owner/admin read | One customer with their bookings |
| `/manage/services` | GET | owner/admin read | Services that are not archived (paged; first 200 active services) |
| `/manage/workers` | GET | owner/admin read | Workers, equipment and rooms |
| `/manage/locations` | GET | owner/admin read | Locations |
| `/manage/calendars` | GET | owner/admin read | Booking calendars (paged) |
| `/manage/calendars/{id}` | GET | owner/admin read | One booking calendar |
| `/manage/calendars/{id}/booked-slots` | GET | owner/admin read | Times already booked on one calendar and date |

### GET /manage

No parameters. The metadata index is available to delegated users. `local_only` describes the record source and management transport, not a restriction on configured status-notification hooks. Example for a delegated user:

```json
{
  "schema_version": 1,
  "namespace": "titan-zero-scheduling-enquiries-manager/v1",
  "local_only": true,
  "access": { "index": true, "read": false, "write": false },
  "routes": [
    { "route": "/titan-zero-scheduling-enquiries-manager/v1/manage/bookings", "methods": ["GET"], "access": "read", "allowed": false,
      "args": ["page", "per_page", "status", "from", "to", "calendar_id", "search"], "description": "Bookings, newest first." }
  ]
}
```

### GET /manage/bookings

| Parameter | Type | Notes |
|---|---|---|
| `page`, `per_page` | integer | See Paging |
| `status` | string | One of `confirmed`, `pending`, `attended`, `cancelled` (includes cancelled by customer), `rejected`, `other` |
| `from`, `to` | string | Dates as `Y-m-d`. A booking matches when one of its appointments is on or between them |
| `calendar_id` | integer | One calendar |
| `search` | string | Up to 100 characters, matched against only returned canonical customer name and email, never private form answers |

`status` and the dates must match the same appointment. The list reads the newest 5,000 booking rows for the current company and selected calendar, then matches projected customer name/email and appointment date/status filters in memory; when it reaches that, `X-TZSEM-Scan-Truncated: 1` is set (otherwise `0`), and select a calendar to narrow the scan. Date/search filters cannot reach older rows beyond that cap.

Each booking:

```json
{
  "id": 42,
  "calendar_id": 3,
  "calendar": "Main calendar",
  "created_at": "2032-03-01 10:00:00",
  "customer": "Sam Example",
  "email": "sam@example.com",
  "location_id": "",
  "appointments": [
    { "index": 0, "date": "2032-03-10", "start": "09:00", "end": "10:00", "service": "Regular clean",
      "status": "confirmed", "status_label": "Confirmed" }
  ]
}
```

The stored form payload, IP address, uploads, tokens and consent records are not included.

### GET /manage/bookings/{id}

One booking in the same shape. 404 when it does not exist in this company.

### POST /manage/bookings/{id}/status

| Parameter | Type | Notes |
|---|---|---|
| `status` | string, required | A status from the plugin's booking status list, for example `Approved`, `Pending`, `Attended`, `Cancelled`, `Rejected`. `paid` is always refused (422): payment belongs to Titan Zero Invoicing |

Every appointment in the booking gets the status. This calls `TZSEM_API::set_booking_status()`, the same change Titan Zero Invoicing makes, which runs the admin list's status transaction (`TZSEM_Local_Status_Transaction`): it checks the status against the status list, takes the calendar capacity lock, re-checks capacity when approving, and writes the audit log entry in the same database transaction. Its refusals come back unchanged, for example 409 when an approval no longer fits the calendar's capacity or the booking must be approved in the Pipeline, 422 for a status that is not in the list, and 503 when the calendar is busy.

Answer:

```json
{ "booking_id": 42, "status": "Cancelled", "changed": true, "booking": { "id": 42, "appointments": [ { "status": "cancelled" } ] } }
```

### GET /manage/enquiries

| Parameter | Type | Notes |
|---|---|---|
| `page`, `per_page` | integer | See Paging |
| `status` | string | One of `new`, `reviewed`, `closed` |
| `include_spam` | boolean | Default false; includes held or confirmed spam only when true |

Each list item omits the message:

```json
{
  "id": 7, "name": "Sam Example", "email": "sam@example.com", "phone": "0400 000 000", "preferred_contact": "email",
  "campaign": "", "source": "website", "status": "new",
  "received_utc": "2032-03-01 09:00:00", "privacy_consent": true, "booking_id": 0, "first_response_utc": null,
  "intent": "", "urgency": "", "spam": false
}
```

`privacy_consent` says whether the customer agreed; the stored consent record itself is not included.

### GET /manage/enquiries/{id}

One enquiry in the same shape, plus the sanitized `enquiry` message text. The list never returns that text. Held or confirmed spam remains inspectable by an authorized owner/admin through detail.

### POST /manage/enquiries/{id}/status

| Parameter | Type | Notes |
|---|---|---|
| `status` | string, required | One of `new`, `reviewed`, `closed` |

Calls `TZSEM_Enquiry_Review::set_status()`, the code behind the Enquiries screen: the change and its audit log entry are saved together or not at all. Answer: `{ "enquiry_id": 7, "status": "reviewed", "changed": true, "enquiry": { ... } }`.

### GET /manage/customers

| Parameter | Type | Notes |
|---|---|---|
| `page`, `per_page` | integer | See Paging |
| `search` | string | Up to 100 characters, matched against name, email and phone |

Each customer: `{ "id": 5, "name": "...", "email": "...", "phone": "...", "created_at": "..." }`.

### GET /manage/customers/{id}

The list fields plus `address`, `notes` and `bookings` (from `TZSEM_API::bookings_for_customer()`: `date`, `slot`, `service` and `cancelled` for up to 100 appointments, newest first).

### GET /manage/services

Accepts `page`, `per_page`; pages the newest 200 active, unarchived services: `id`, `name`, `description`, `price` (text, two decimals), `duration_minutes`, `gst_applies`.

### GET /manage/workers

| Parameter | Type | Notes |
|---|---|---|
| `kind` | string | One of `provider`, `equipment`, `room` |

The resources on the Workers screen, as the resource catalogue stores them: `id`, `name`, `kind`, `location_id`, `enabled`, `capacity`, `service_ids`, `buffer_before`, `buffer_after`, `weekly` (opening windows), `blackouts`, `role`, `phone`, `email`, `notes`.

### GET /manage/locations

| Parameter | Type | Notes |
|---|---|---|
| `source` | string | `catalog` (default): the locations on the Locations screen (`id`, `name`, `timezone`, `enabled`, `postcodes`, `address`, `phone`). `registry`: the locations used for staff location access (`id`, `name`, `timezone`, `status`, `weekly_hours`) |

### GET /manage/calendars

Accepts `page`, `per_page` and returns calendars in ID order, e.g. `[{ "id": 3, "name": "Main calendar" }]`.

### GET /manage/calendars/{id}

One calendar in the same shape, or 404 for unknown/out-of-company IDs.

### GET /manage/calendars/{id}/booked-slots

| Parameter | Type | Notes |
|---|---|---|
| `date` | string, required | `Y-m-d` |

The time slots that already have an active appointment on that calendar and date, from `TZSEM_Bookings::booked_slots()`:

```json
{ "calendar_id": 3, "date": "2032-03-10", "booked_slots": ["09:00/10:00"], "active_appointments": 1 }
```

This is not a list of free times. Free times for a calendar are worked out by the booking form from the calendar's own settings, and that has no server-side reader yet, so the API does not offer an availability route.

## Examples

Replace the site address, user name and application password with your own.

```sh
SITE=https://example.com
AUTH='owner:abcd efgh ijkl mnop qrst uvwx'

# What can I do?
curl -s -u "$AUTH" "$SITE/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage"

# Confirmed bookings in March, 50 a page, with the totals in the headers
curl -s -D - -u "$AUTH" "$SITE/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage/bookings?status=confirmed&from=2032-03-01&to=2032-03-31&per_page=50"

# New enquiries
curl -s -u "$AUTH" "$SITE/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage/enquiries?status=new"

# Mark an enquiry as reviewed (administrators)
curl -s -u "$AUTH" -X POST -d status=reviewed "$SITE/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage/enquiries/7/status"

# Cancel a booking (administrators)
curl -s -u "$AUTH" -X POST -H 'Content-Type: application/json' -d '{"status":"Cancelled"}' "$SITE/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage/bookings/42/status"

# Find a customer
curl -s -u "$AUTH" "$SITE/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage/customers?search=sam"

# What is already booked on calendar 3 on 10 March?
curl -s -u "$AUTH" "$SITE/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage/calendars/3/booked-slots?date=2032-03-10"
```

## Not included yet

- Creating, editing or deleting bookings, enquiries, customers, services, workers or locations. Those screens' save code reads its own form fields and nonces, so it cannot be called from REST without changing it; it will get routes when that code is split out.
- Changing one appointment of a multi-appointment booking. The status route changes the whole booking, as Titan Zero Invoicing does.
- Free time slots (see booked slots above).

## Record ids

A record id is read only from the address (for example `/manage/bookings/42`). A request that also sends an `id` in the query string, form body or JSON body is refused with 400 `tzsem_rest_ambiguous_id` before anything is read or changed. The address id must be a positive whole number without leading zeros; anything else gets 400 `tzsem_rest_invalid_id`.

