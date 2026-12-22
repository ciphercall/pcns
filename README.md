# PCNS — Peoples Central Notification System (Hub)

Standalone Laravel 12 notification hub: accepts signed business events, fans them out into per-user
bilingual inbox items, and serves them to each project through a short-lived user context token.
Every project runs its **own isolated hub instance and database** — nothing is shared between
projects (SCM, Sales, Transport, HRM, Attendance) or between office and generalized copies.

Stack: Laravel 12, PHP 8.3, PostgreSQL 17, Laravel Reverb 1.15 (WebSocket), database queue.

## Repository layout

| Path | Purpose |
|---|---|
| `app/Http/{Events,Inbox,Registry,Catalog,Authenticate}.php` | Event ingestion, inbox API, registry/admin API, auth middleware |
| `app/Jobs/ProcessEvent.php` | Event fan-out worker (retries, dedupe, preference filter) |
| `app/Reverb.php` | Socket authorization + `inbox.changed` signal publisher |
| `app/Provisioning/ApplicationProvisioner.php` | Idempotent application/credential/schema/catalog provisioning |
| `app/Console/Commands/{ProvisionApp,InstallLocal,LinkTransport}.php` | `pcns:provision-app`, `pcns:install`, `pcns:local-import` |
| `database/migrations/` | Hub schema (`applications`, `application_*`, `notification_*`, jobs) |
| `routes/api.php`, `routes/console.php` | `/api/v1/*` endpoints and scheduled commands |
| `Dockerfile`, `docker-compose.yml`, `docker/` | Local all-in-one stack (api + worker + scheduler + reverb + db) |
| `deploy/` | Fleet/office deploy stack (context = repo root, external PostgreSQL) |
| `docs/` | Architecture, integration guide, operations |

## Quick start (local)

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan pcns:install          # creates/migrates the local database only (local env guard)
php artisan serve --host=127.0.0.1 --port=8001
php artisan queue:work --queue=critical,notifications --sleep=1
php artisan schedule:work
php artisan reverb:start --host=127.0.0.1 --port=8080
```

Docker alternative (from this directory): `cp .env.example .env` → set `APP_KEY` and DB values →
`docker compose up -d --build`. The API listens on `PCNS_PORT` (default 8001); `/app/*` is proxied
to the Reverb container by the API container's nginx.

Each project must use its own isolated hub database/port/Reverb app:

| Project | Hub port | Reverb port | Hub DB | App code (office / demo) |
|---|---|---|---|---|
| Transport | 8001 | 8080 | `pcns_transport` | `transport` |
| SCM | 8011 | 8091 | `pcns_scm` / `pcns_scm_demo` | `scm` / `scm_demo` |
| Sales | 8012 | 8092 | `pcns_sales` / `pcns_sales_demo` | `sales` / `sales_demo` |
| HRM | 8013 | 8093 | `pcns_hrm` / `pcns_hrm_demo` | `hrm` / `hrm_demo` |
| Attendance | 8014 | 8094 | `pcns_attendance` / `pcns_attendance_demo` | `attendance` / `attendance_demo` |

## Provisioning an application

Environment-driven, idempotent (safe to run on every deploy):

```bash
php artisan pcns:provision-app --manifest=/path/to/manifest.json
# or via env: PCNS_APP_CODE, PCNS_APP_NAME, PCNS_KEY_ID, PCNS_SECRET,
#             PCNS_BASE_URL, PCNS_ALLOWED_ORIGINS, PCNS_RATE_LIMIT
```

Existing credentials are verified (secret mismatch → `Credential conflict`). The manifest may contain
`routes`, `event_types`, `users` and `companies`; the project backend later keeps users, companies,
routes and event types in sync through the service-signed `PUT /applications/{app}/schema` and
`PUT /applications/{app}/catalog` endpoints.

## API surface (`/api/v1`)

- `POST events`, `GET events/{uuid}` — service-signed (HMAC) event ingestion and receipt.
- `PUT applications/{app}/routes` — route registry sync (service-signed).
- `PUT applications/{app}/schema` — idempotent routes + event types sync (service-signed).
- `PUT applications/{app}/catalog` — idempotent users + company mappings sync (service-signed).
- `POST socket/authorize` — private channel authorization (socket token, allowlisted Origin).
- `GET notifications`, `GET notifications/unread-count`, `PATCH notifications/{id}/read`,
  `POST notifications/read-all`, `GET routes/resolve` — inbox token endpoints.
- `/admin/*` — application/credential/user/company/event-type management (admin bearer hash;
  disabled when `PCNS_ADMIN_HASH` is empty).

See [docs/INTEGRATION_GUIDE.md](docs/INTEGRATION_GUIDE.md) for the full contract and
[docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for the data model and reliability behavior.

## Commands

| Command | Purpose |
|---|---|
| `php artisan pcns:provision-app` | Idempotent app/credential/schema/catalog provisioning |
| `php artisan pcns:recover` | Requeue due `pending`/`retry` events (scheduled every minute) |
| `php artisan pcns:signals` | Publish pending `inbox.changed` signals to Reverb (scheduled every second) |
| `php artisan pcns:install` | Local-only: create/migrate `notification_for` database |
| `php artisan pcns:local-import` | Local-only: legacy transport pilot import from stdin |

## Security and operations

- `APP_KEY` encrypts stored service credentials — keep it stable and backed up.
- `PCNS_ADMIN_HASH` = SHA-256 hex digest of a strong admin token; leave empty to disable admin API.
- Browsers never receive the service secret; only short-lived (≤5 min) user context tokens.
- Production: HTTPS origins only unless `PCNS_ALLOW_HTTP_ORIGINS=true` (private LAN setups).
- See [docs/OPERATIONS.md](docs/OPERATIONS.md) for deployment, key rotation, retries, backups and
  monitoring.

`PLAN.md` and `TRANSPORT.md` are the original Bangla design/transport notes from the delivery
package and are kept for reference.
