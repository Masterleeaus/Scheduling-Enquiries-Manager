# Local management REST API

The sole local management namespace is `/wp-json/titan-zero-scheduling-enquiries-manager/v1/manage`. The metadata-only index requires WordPress authentication and `tz_sem_access`. All record reads and status writes additionally require `manage_options`; delegated worker/manager roles have no record access until location/entity grants are mapped. Reads use local data; status changes may invoke configured mail/SMTP and integration hooks. See [the full guide](LOCAL-REST-API.md) and the [OpenAPI 3.1 contract](api/openapi.json). Existing `/tzsem/v1` visitor/event endpoints are unchanged and are not this API.

## Contract operations

- `GET /manage`
- `GET /manage/bookings`
- `GET /manage/bookings/{id}`
- `POST /manage/bookings/{id}/status`
- `GET /manage/enquiries`
- `GET /manage/enquiries/{id}`
- `POST /manage/enquiries/{id}/status`
- `GET /manage/customers`
- `GET /manage/customers/{id}`
- `GET /manage/services`
- `GET /manage/workers`
- `GET /manage/locations`
- `GET /manage/calendars`
- `GET /manage/calendars/{id}`
- `GET /manage/calendars/{id}/booked-slots`
