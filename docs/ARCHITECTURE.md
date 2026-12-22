# PCNS Hub Architecture

## Flow

```
Project business transaction
  └─ pcns_outbox (same DB transaction)                      [project]
       └─ pcns:dispatch (signed POST /api/v1/events)        [project → hub]
            └─ notification_events (committed before 202)   [hub DB]
                 └─ ProcessEvent queue job (fan-out)
                      ├─ notifications (one per active recipient)
                      └─ notification_deliveries (inbox / reverb)
                           └─ pcns:signals → Reverb inbox.changed
Project frontend bell / inbox
  └─ GET/PATCH /api/v2/pcns/... (own backend proxy)
       └─ Hub /api/v1/notifications with short-lived inbox token
```

The hub never writes into project business tables and never decides who may see a record; projects
resolve recipients, enforce permissions and re-check record access on every deep link click.

## Data model (hub)

- `applications` — registered apps (`code`, `name`, `base_url`, `allowed_origins` JSON, `rate_limit`,
  `active`).
- `application_credentials` — service keys (`key_id`, encrypted `secret`, `expires_at`, `revoked_at`).
- `application_company_mappings` — `local_company_id` → `global_companies.id` per app.
- `global_users` — integer id (project local user id, because each hub serves one project), name,
  active flag. Invalid/inactive users receive nothing.
- `application_event_types` — versioned event registry (`event_key`, `schema_version`, schema JSON
  with `record_type` + `route_key`, `default_priority`, `mandatory`, `active`). Versions are immutable
  once registered; a schema change needs a new `schema_version`.
- `application_routes` — route registry (`route_key`, `url_pattern` with `{id}`, `label`, `active`).
- `notification_events` — immutable accepted events keyed by `(application_id, event_uuid)` with the
  raw digest, payload JSON, state (`pending|retry|processed|failed`), attempts, next_attempt_at.
- `notifications` — per-user inbox rows with bilingual `title`/`body` JSON, priority, `route_key`,
  `record_id`, `read_at`; unique `(event_id, user_id)`.
- `notification_deliveries` — per notification/channel delivery state (`inbox`, `reverb`).
- `notification_preferences` — optional user/event/channel opt-out (`enabled=false` skips non-critical
  inbox rows; `quiet_hours` reserved).
- `notification_audit_logs`, `event_processing_attempts` — audit/replay trail.
- `jobs`, `failed_jobs` — database queue.

## Authentication

1. **Service (event ingestion + registry/schema/catalog sync)**
   - Headers: `X-PCNS-Key-Id`, `X-PCNS-Timestamp` (Unix seconds, ±300 s), `X-PCNS-Signature`.
   - `POST events`: signature input is `timestamp + "." + raw_body`.
   - Other signed calls: `timestamp + "." + METHOD + "\n" + request URI + "\n" + raw_body`.
   - Events also require `Idempotency-Key` equal to `event_id`. Same UUID + same raw bytes → 200
     duplicate receipt; same UUID + different bytes → 409 conflict.
2. **User context token** (minted server-side by the project for inbox/socket calls)
   - Bearer `<base64url(JSON claims)>.<hex HMAC("pcns."+payload, secret)>`.
   - Claims: `sub` (int user id), `app`, `company_ref` or `company_refs[]`, `aud` (`inbox|socket`),
     `iat`, `exp` (≤ 600 s total lifetime). Every `sub` must exist as an active `global_users` row;
     every `company_ref` must be mapped and active.
3. **Admin** — `Authorization: Bearer <token>` whose SHA-256 hex equals `PCNS_ADMIN_HASH`; disabled
   when the hash is empty.
4. **Socket authorization** — `POST socket/authorize` with a socket token; checks `Origin` against the
   application's `allowed_origins` and only allows `private-user.{sub}` for the token's user.

Rate limiting: global `throttle:600,1` on `/api/v1` plus per credential `rate_limit` (default 120/min)
returning `429` + `Retry-After`. Body limit 256 KiB.

## Event contract

```json
{
  "event_id": "uuid-v4",
  "application": "scm_demo",
  "event_type": "scm_demo.purchase_order.approved",
  "schema_version": 1,
  "occurred_at": "2026-12-21T06:30:00Z",
  "company_ref": "3",
  "actor_ref": "12",
  "record": { "type": "purchase_order", "id": "4521" },
  "notification": {
    "priority": "high",
    "title": { "bn": "…", "en": "…" },
    "body": { "bn": "…", "en": "…" }
  },
  "recipients": [{ "user_id": "53" }],
  "link": { "route_key": "scm_demo.purchase_order.view", "record_id": "4521" }
}
```

Constraints: `event_type` max 160 chars, `schema_version` 1–32767, `company_ref`/refs `[A-Za-z0-9_-]{1,64}`,
500 recipients max, bilingual `title` ≤200 / `body` ≤1500 per locale, `link.record_id` must equal
`record.id`, `record.type` and `link.route_key` must match the registered event-type schema and the
route must be active. Unknown fields are rejected (422). A `mandatory` event type forces `critical`
priority.

## Processing and reliability

- `POST /events` commits the event row before dispatching `ProcessEvent` to the `critical` or
  `notifications` queue; queue failures never lose the accepted event.
- `ProcessEvent` locks the event row, throws away inactive users, filters non-critical recipients who
  disabled the inbox preference, inserts notifications/deliveries idempotently, and records
  `event_processing_attempts`.
- Retry backoff: 30 s, 120 s, 300 s, 900 s, 3600 s (+ jitter); after 6 attempts state becomes
  `failed`; `pcns:recover` every minute requeues due rows; admin `POST /admin/events/{id}/retry`
  replays the same UUID.
- Realtime is a hint only: `pcns:signals` (every second) publishes `inbox.changed` to
  `private-user.{sub}` for pending `reverb` deliveries with backoff; the browser refetches the inbox
  over HTTP on signal. Polling remains the fallback and source of truth.

## Docker topology

- One image (`Dockerfile` / `deploy/Dockerfile`) built on `php:8.3-fpm-alpine` with nginx + supervisor.
- `api` container (default command): nginx listens on 8000; `/app/` is proxied to `reverb:8080` with
  WebSocket upgrade headers; PHP requests go to local php-fpm.
- `worker`: `php artisan queue:work --queue=critical,notifications --sleep=1 --tries=3`.
- `scheduler`: `php artisan schedule:work` (runs `pcns:recover`, `pcns:signals`).
- `reverb`: `php artisan reverb:start --host=0.0.0.0 --port=8080`.
- `entrypoint.sh`: on the api container (`RUN_MIGRATIONS=true`) runs `migrate --force` and, when
  `PCNS_AUTO_PROVISION=true` plus app env vars are present, `pcns:provision-app`. Other containers wait
  until migrations are ready, then start their command.

`REVERB_URL` (server-side publish) points at `http://reverb:8080`; the browser receives the public
WebSocket origin (`wss://pcns-<project>.ciphercall.dev`) from the project's `/socket-token` response.
