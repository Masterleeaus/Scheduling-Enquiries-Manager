# REST API (tzsem/v1)

The plugin's own REST API for owners and staff. The machine-readable spec is [`docs/api/openapi.json`](api/openapi.json) (OpenAPI 3.1). `tests/unit/rest-api-spec-test.php` fails if the spec, this guide and the registered routes drift apart.

Base address: `https://your-site/wp-json/tzsem/v1`

## Signing in

Every route needs a signed-in WordPress user with the `tz_sem_access` capability (administrators, and the `titan_zero_worker` and `titan_zero_manager` roles), on a site where the business has been set up.

- **From the site's own pages** (admin screens, scripts): WordPress cookie login, with the `wp_rest` nonce in the `X-WP-Nonce` header (`wp_create_nonce( 'wp_rest' )`).
- **From another program**: a WordPress [application password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/) for that user, sent as HTTP Basic authentication over https.

Without a login the API answers 401; signed in without booking access, or before the business is set up, it answers 403.

## Rules every route follows

- **One business:** each route reads only the current business's records. Another business's record answers 404, the same as an unknown id, so ids can't be probed.
- **Validation first:** parameters are checked against the route's schema before anything is read. A missing or bad value answers 400.
- **Errors:** WordPress's standard shape, `{"code": "...", "message": "...", "data": {"status": 404}}`. The plugin's own codes start with `tzsem_rest_`.
- **Lists:** `page` (from 1) and `per_page` (1 to 100, default 20). Totals come back in the `X-WP-Total` and `X-WP-TotalPages` headers.
- **Times:** `*_utc` fields are `Y-m-d H:i:s` in UTC.
- **On this site only:** the API reads the site's own database. It never contacts Titan Zero or any other service, on Free or on a paid plan.

## Routes

| Route | What it returns |
|---|---|
| `GET /calendars` | The business's calendars (booking forms): `id`, `name`. |
| `GET /calendars/{id}` | One calendar. |
| `GET /services` | Active services: `id`, `name`, `description`, `price` (decimal string), `duration_minutes`, `gst_applies`. |
| `GET /enquiries` | Website enquiries, newest first, without the message text. `status` (`new`, `reviewed`, `closed`) filters; enquiries held or confirmed as spam are left out unless `include_spam=true`. |
| `GET /enquiries/{id}` | One enquiry, with its `message`. |

## Other routes the plugin has

These older routes serve one integration each and keep their own namespaces and checks (see `docs/ROUTE-INVENTORY.md`):

- `titan-zero-scheduling-enquiries-manager/v1/bookings/{id}`: one booking's status, for administrators.
- `titan-zero-scheduling-enquiries-manager/v1/service-contract`: the signed route the paid Titan Zero services call.
- Public form routes under `tzsem/v1` (`guided-booking/step`, `cancel-assistant/plan`) and webhook routes for phone and text providers, each with its own nonce or signature.

## Coming next

Bookings, Smart Tasks and customer photos (read), then status changes that go through the plugin's existing booking and enquiry rules.
