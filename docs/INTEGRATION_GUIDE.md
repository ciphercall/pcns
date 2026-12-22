# PCNS Integration Guide (for project backends and frontends)

Every project (office + generalized copies) runs its own isolated PCNS Hub instance and database.
Application codes are per instance: office `transport`, `scm`, `sales`, `hrm`, `attendance`;
generalized demos `scm_demo`, `sales_demo`, `hrm_demo`, `attendance_demo`.

## 1. Hub side setup

1. Provision a hub instance (port/database/Reverb app per project; see README table).
2. In the hub `.env` set `APP_ENV`, `APP_KEY`, `DB_*`, `REVERB_APP_ID/KEY/SECRET`,
   `REVERB_URL=http://reverb:8080`, `REVERB_ALLOWED_ORIGINS=<project origin>`, `REVERB_HOST/PORT/SCHEME`,
   `PCNS_AUTO_PROVISION=true`, and:
   - `PCNS_APP_CODE` (e.g. `scm`)
   - `PCNS_APP_NAME`
   - `PCNS_BASE_URL` (public project origin, e.g. `https://scm.ciphercall.dev`)
   - `PCNS_ALLOWED_ORIGINS` (comma-separated browser origins)
   - `PCNS_KEY_ID` (UUID) and `PCNS_SECRET` (64 hex chars) — the same values go into the project env as
     `PCNS_KEY_ID` / `PCNS_SECRET`.
3. `php artisan pcns:provision-app` (or the container entrypoint) upserts the application, credential,
   and optional manifest (`routes`, `event_types`, `users`, `companies`). It is idempotent; a secret
   mismatch throws `Credential conflict`.

## 2. Project backend environment

```dotenv
PCNS_ENABLED=false            # true to emit/dispatch and proxy the inbox live
PCNS_SANDBOX=true             # true writes outbox rows as status=sandbox and never calls the hub
PCNS_APP_CODE=scm             # instance app code (scm_demo for the generalized copy)
PCNS_URL=http://127.0.0.1:8011
PCNS_KEY_ID=<uuid>
PCNS_SECRET=<64 hex>
PCNS_FRONTEND_ORIGIN=http://127.0.0.1:5173
PCNS_REVERB_URL=              # browser-facing ws://127.0.0.1:8091 or wss://pcns-<slug>.ciphercall.dev
PCNS_REVERB_KEY=              # hub REVERB_APP_KEY (public)
PCNS_ALLOW_HTTP=false         # true only for private/internal http URLs
```

Frontend build flag: `VITE_PCNS_ENABLED=false` (when false the UI uses a static demo inbox labeled
"Demo"; no inbox API calls).

## 3. Service-signed sync endpoints

Signature for all non-event service calls:
`X-PCNS-Signature: sha256=hex(HMAC_SHA256(secret, timestamp + "." + METHOD + "\n" + requestUri + "\n" + rawBody))`.

### `PUT /api/v1/applications/{app}/schema` (service signature, JSON)

```json
{
  "routes": [
    { "route_key": "scm.purchase_order.view", "url_pattern": "/purchase-order-details/{id}",
      "label": "Purchase order", "active": true }
  ],
  "event_types": [
    { "event_key": "scm.purchase_order.approved", "schema_version": 1,
      "record_type": "purchase_order", "route_key": "scm.purchase_order.view",
      "default_priority": "high", "mandatory": false }
  ]
}
```

- `route_key` and `event_key` must start with `<app>.` (`^<app>\.[a-z0-9_.-]+$`).
- `url_pattern` is relative and must contain a `{id}` segment:
  `^/(?:[A-Za-z0-9_-]+/)*\{id\}(?:/[A-Za-z0-9_-]+)*$`.
- Idempotent; re-posting an existing event version with a different `record_type`/`route_key` returns
  `409 Event version schema conflict` (bump `schema_version` instead).
- Route `active=false` disables an old link pattern.

### `PUT /api/v1/applications/{app}/catalog` (service signature, JSON)

```json
{
  "users": [
    { "id": 7, "name": "Demo Admin", "active": true },
    { "id": 8, "active": false }
  ],
  "companies": [
    { "local_company_id": "3", "name": "Demo Company" }
  ]
}
```

- Upserts `global_users` (active flag/name); newly created users default active=true.
- Idempotently creates company mappings; existing mappings are preserved. Optional `company_id`
  links to an existing `global_companies` row (422 if unknown).
- Run this whenever users/companies change (scheduled `pcns:sync-catalog` + on deploy).

## 4. Project backend layer (`app/Pcns/`)

| Class | Responsibility |
|---|---|
| `Client` | Signed service calls, user context token minting (aud `inbox`/`socket`, `sub`, `app`, `company_refs`, 300 s expiry), socket authorize, inbox proxy; rejects non-HTTPS URLs unless local/testing or `pcns.allow_http`; aborts 503 on connection failure |
| `EventCatalog` | One definition per event: `event_key`, `schema_version`, `record_type`, `route_key`, `url_pattern`, `default_priority`, `mandatory`, `permission`, allowed template placeholders/condition fields/recipient kinds, recipient resolver, `canView`, `company_ref`, optional reminder/detector scan |
| `Access` | Project active-user check, permission check (`notification.manage` only via super-admin or granted role), allowed companies, record `canView`, rule/recipient resolution, condition matching |
| `Outbox` | Transactional `emit($eventKey, $record)`: asserts an open business transaction, loads enabled rules for the event, resolves recipients, applies dedupe key `rule:record:window` + cooldown + reminder/escalation, renders templates, inserts `pcns_outbox` rows (chunks of ≤500 recipients, `status=sandbox` when sandbox); `dispatchOne()` leases with `FOR UPDATE SKIP LOCKED` (PostgreSQL; plain `lockForUpdate` on MySQL), signs and POSTs events, retries with 30/120/300/900/3600 s backoff, quarantines 400/409/413/422 or 10 attempts, pauses dispatch (`cache pcns-paused`) on 401/403 |
| `Controller` | `context` (enabled, sandbox, companies, manage, socket, `events` metadata), `socket-token`, `socket-authorize`, `inbox` (list/unread-count/{id}/read/read-all/resolve), `rules` CRUD + `preview` with optimistic `version` and audit |

Routes are mounted in the project's authenticated API group with prefix `pcns`
(transport/scm/sales: `/api/v2/pcns`; hrm: `/api/v1/pcns`; attendance: web-session `/pcns/*`).
Console commands: `pcns:dispatch`, `pcns:reminders`, `pcns:sync-registry` (schema sync),
`pcns:sync-catalog`, `pcns:scan` (detectors), `pcns:bootstrap` (deploy-time registry + catalog sync,
optional `--demo`). Scheduler: `pcns:dispatch` every 5 s (or every minute + immediate post-commit
dispatch when sub-minute scheduling is unavailable), `pcns:reminders` every minute,
`pcns:sync-catalog` hourly, `pcns:scan` per detector.

### Project tables (migration)

`pcns_rules` (event_key, company_id, sector_id, priority, cooldown, reminder_minutes,
escalate_minutes, conditions_json, channels, enabled, version, changed_by), `pcns_rule_recipients`
(kind role|user|requester|approver, ref), `pcns_rule_messages` (locale, title, body, route_key),
`pcns_rule_audit`, `pcns_dedupe` (dedupe_key primary), `pcns_outbox` (event_uuid unique, event_key,
payload, status, attempts, next_attempt_at, locked_until, lease, sent_at, last_error).

Permissions seeded idempotently with no role grants: `notification.manage` plus
`<module>.<action>.notify` for every event in the catalog (Transport defines 10 event permissions,
including `trip.cancelled.notify` and `trip.settlement_completed.notify`; SCM 9, Sales 10, HRM 6,
Attendance 2).

### Deep-link resolve flow

1. Frontend clicks an inbox item → `GET <pcns-prefix>/inbox/resolve?route_key=…&record_id=…`.
2. Project controller re-checks `Access::canView` for the record and returns 403 if no longer allowed.
3. Controller proxies `GET /routes/resolve` to the hub with an inbox token; the hub returns
   `base_url + url_pattern` with `{id}` replaced.
4. Controller validates the path against `pcns.origin`, returns `{ "path": "/relative/path" }`; the
   frontend navigates with its router.

## 5. Frontend integration

- `VITE_PCNS_ENABLED=true` switches from the static demo provider to the live provider. The provider
  loads `/context` (including the `events` metadata for the rule editor), inbox list + unread count;
  polls every 5 s until a WebSocket is connected, then every 45 s as reconciliation; refreshes on tab
  visibility and `online`; fetches socket credentials from `/socket-token` (server-supplied `url`, `key`,
  `channel`, `token`, `user_id`); connects with the dependency-free Pusher-protocol WebSocket client
  (ws for localhost HTTP, wss for HTTPS), authorizes through `/socket-authorize`, and refreshes on
  `inbox.changed`.
- Bell popover: latest 5 items, unread badge, mark-all-read, "View all" → `/notifications`.
- Inbox page: All/Unread toggle, priority filter, cursor pagination, mark-read/read-all, demo badge,
  click → resolve-and-navigate with a toast if access was revoked.
- Rules page `/notifications/rules` (requires `notification.manage`): event selector driven by
  `context.events`, company/sector scope, conditions, priority, recipients, bn/en templates with only
  allowlisted placeholders, cooldown/reminder/escalate, enable, preview, audit/outbox sidebar.
- Titles/bodies from the hub are `{bn,en}` objects; choose the app language with English fallback.

## 6. Verification checklist

1. Disabled/sandbox: business action creates no outbox row / creates a `sandbox` row and sends no HTTP.
2. Transaction rollback: no outbox row (emit must run inside the business transaction).
3. Dispatch: `pcns:dispatch` sends byte-identical payload on retry with the same `event_id`; 202 → sent;
   409/422 → quarantined; 401/403 pauses dispatch.
4. Hub worker: inbox rows for all active scoped recipients; preferences filter non-critical; duplicate
   event replay does not duplicate inbox rows.
5. Inbox proxy: user/company isolation, 403 for forbidden company, 404 for another user's notification,
   resolve 403 after permission/record access is revoked.
6. Rules: preview resolves recipients, version conflict 409, non-manager gets 403, audit row written.
7. Frontend: build + tests; bell/unread/read/read-all, pagination/filters, deep link, rules CRUD,
   live `inbox.changed` refresh with Reverb, polling fallback with socket disabled, demo mode when the
   flag is false.
