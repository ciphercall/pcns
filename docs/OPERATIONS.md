# PCNS Operations Runbook

## Topologies

### Local development (isolated instance per project)

Run one hub per project with its own port, Reverb port and database (see README table). Minimum
processes: web (`php artisan serve --port=<hub-port>` or `docker compose up`), queue worker
(`queue:work --queue=critical,notifications`), scheduler (`schedule:work`), and Reverb
(`reverb:start --port=<reverb-port>`) when live WebSocket updates are needed. Polling works without
Reverb (`PCNS_REVERB_URL` empty → frontend polls every 5 s).

### Fleet / VPS (generalized demos)

Each active demo (`scm`, `sales`, `hrm`, `attendance`) gets its own hub fleet project, e.g.
`pcns-scm` at `https://pcns-scm.ciphercall.dev`:

- Registry entry `on-demand-gatekeeper/config/projects/pcns-<slug>.json`:
  - `slug: pcns-<slug>`, `hostnames: ["pcns-<slug>.ciphercall.dev"]`, route `upstreamPort` from
    8100–8199 (e.g. 8115–8118), `readyUrl: http://127.0.0.1:<port>/up`.
  - `repo: { "path": "pcns-<slug>", "branch": "main", "manage": false }` — each hub entry has its own
    clone of `ciphercall/pcns` at `/opt/github/pcns-<slug>` so every instance renders its own
    `deploy/.env` without clobbering the others.
  - `compose: { "file": "deploy/docker-compose.yml", "envFile": "deploy/.env",
    "fleetOverride": "deploy/docker-compose.fleet.yml", "projectName": "pcns-<slug>",
    "service": "api", "cwd": "deploy" }`.
  - `build: { "strategy": "on-first-provision", "images": ["pcns/app"], "gitShaArg": "GIT_SHA",
    "imagePrefix": "pcns" }`.
  - `env.manage: true`, `template: "deploy/.env.example"`,
    `generated: ["APP_KEY", "REVERB_APP_SECRET"]`,
    `secretRefs: { "PCNS_SECRET": "pcns_<slug>_secret" }`, overrides (public identifiers only):
    `APP_URL=https://pcns-<slug>.ciphercall.dev`, `WEB_PORT=<port>`,
    `REVERB_HOST=pcns-<slug>.ciphercall.dev`, `REVERB_PORT=443`, `REVERB_SCHEME=https`,
    `REVERB_URL=http://reverb:8080`, `REVERB_ALLOWED_ORIGINS=https://<slug>.ciphercall.dev`,
    `PCNS_APP_CODE=<app>_demo`, `PCNS_APP_NAME`, `PCNS_BASE_URL=https://<slug>.ciphercall.dev`,
    `PCNS_ALLOWED_ORIGINS=https://<slug>.ciphercall.dev`, `PCNS_KEY_ID` (a public UUID),
    `REVERB_APP_ID`, `REVERB_APP_KEY` (public), `PCNS_AUTO_PROVISION=true`, plus
    `BROADCAST_CONNECTION=reverb`, `QUEUE_CONNECTION=database`, `CACHE_STORE=file`,
    `SESSION_DRIVER=array`.
  - `database: { "mode": "shared", "engine": "postgres17", "name": "pcns_<slug>",
    "user": "pcns_<slug>", "migrate": "php artisan migrate --force", "seedMode": "never",
    "service": "api" }`.
  - `health: { "url": "http://127.0.0.1:<port>/up", "expectStatus": 200 }`,
    `resources: { "memoryMb": 1024, "cpus": 1.0 }`, `idleTimeoutMs: 7200000`.
- The hub and app entries must use the same `PCNS_KEY_ID`, `PCNS_SECRET` (via the same
  `secretRefs` name) and `PCNS_REVERB_KEY` (= hub `REVERB_APP_KEY`). The app entry overrides:
  `PCNS_ENABLED=true`, `PCNS_SANDBOX=false`, `PCNS_APP_CODE=<app>_demo`,
  `PCNS_URL=https://pcns-<slug>.ciphercall.dev`,
  `PCNS_REVERB_URL=wss://pcns-<slug>.ciphercall.dev`, `PCNS_REVERB_KEY`, `PCNS_KEY_ID`,
  `PCNS_FRONTEND_ORIGIN=https://<slug>.ciphercall.dev`, plus `secretRefs` for `PCNS_SECRET`.
- The app's frontend image must be built with `VITE_PCNS_ENABLED=true` (the updated `deploy/Dockerfile`
  defaults it to `true` for SCM, Sales and HRM; Attendance reads `config('pcns.enabled')` server-side).
- Registry changes: `npm run validate:registry` → commit/push `on-demand-gatekeeper` main → on the
  VPS pull and restart the gatekeeper (source/config is mounted; `docker restart fleet-gatekeeper-gatekeeper-1`),
  or `POST /_fleet/reload` for registry-only changes.

**Secret handling:** the hub's `deploy/.env` is rendered by the fleet provisioner. `APP_KEY` and
`REVERB_APP_SECRET` come from `env.generated` (per-entry secret files); `PCNS_SECRET` comes from
`env.secretRefs` (a shared secret file `/opt/fleet/secrets/pcns_<slug>_secret`, 0600, generated once and
referenced by both the hub entry and the app entry). All values placed in public `overrides` are
non-secret identifiers (app code, key id UUID, Reverb app id/key, URLs, origins). Never commit secrets
or copy generated values into public repositories/logs.

### Office deployments

Office deployment packages (SCM staging/transfer, Sales staging, HRM, ZKTeco) do **not** vendor a copy
of this repository; their runbooks document running a standalone hub stack cloned from
`https://github.com/ciphercall/pcns` next to the app (one per project, with its own port and PostgreSQL
database) and setting the `PCNS_*` keys from each package's `.env` template. The app backend talks to
`PCNS_URL` (use `http://host.docker.internal:<hub-port>` on Docker Desktop, or add
`host.docker.internal:host-gateway` on Linux; `PCNS_ALLOW_HTTP=true` only for private-network HTTP);
the browser connects to `PCNS_REVERB_URL` on the hub's published port (nginx inside the hub api
container proxies `/app/*` to Reverb). After migrating the app, run `php artisan pcns:bootstrap` inside
the app's api container.

## Update / redeploy procedure (VPS)

```bash
# per project slug (scm, sales, hrm, attendance) and its hub slug (pcns-scm, ...)
git -C /opt/github/<slug> fetch origin && git -C /opt/github/<slug> reset --hard origin/main
TOKEN=$(cat /opt/fleet/secrets/admin-token)
curl -s -X POST -H "X-Admin-Token: $TOKEN" http://127.0.0.1:8010/_fleet/projects/<slug>/redeploy
```

Verify: `/_fleet/healthz`, `/_fleet/projects/<slug>`, `https://<slug>.ciphercall.dev/api/health`,
`https://pcns-<slug>.ciphercall.dev/up`, then a live notification round-trip (bell count changes,
inbox item appears, mark-read persists, rule page loads for `notification.manage`).

## Credential rotation

1. Generate a new `key_id` (UUID) and 64-hex secret.
2. Update the hub env (`PCNS_KEY_ID`/`PCNS_SECRET`) and run `pcns:provision-app`, or use
   `POST /api/v1/admin/credentials` (admin hash required) to issue the new key.
3. Update the project env and redeploy the project; run `pcns:sync-registry` / `pcns:sync-catalog`.
4. Revoke the old key: `DELETE /api/v1/admin/credentials/{old_key_id}`.
5. If dispatch auto-paused after a 401/403, run `php artisan pcns:dispatch --resume`.

## Failed events and retries

- `GET /api/v1/events/{uuid}` (service token) shows `state`, `attempts`, `last_error`, `request_id`.
- `GET /api/v1/admin/events/failed` + `POST /api/v1/admin/events/{id}/retry` replay with the same
  `event_uuid` (idempotent on the hub).
- `php artisan pcns:recover` requeues due pending/retry events; scheduled every minute.
- Project outbox: statuses `pending|leased|sandbox|sent|quarantined`; `pcns:dispatch` is scheduled;
  `400/409/413/422` or 10 attempts → `quarantined`; inspect `pcns_outbox.last_error`, fix the payload,
  then reset the row to `pending`.

## Reverb / WebSocket troubleshooting

- Hub: `REVERB_URL` is the server-side publish URL (`http://reverb:8080` in Docker); the browser
  connects to `wss://<hub host>/app/<key>` — nginx proxies `/app/` to the `reverb` service.
- Project `PCNS_REVERB_URL` must be the public `wss://` URL (or `ws://127.0.0.1:<port>` locally) and
  `PCNS_REVERB_KEY` must equal the hub `REVERB_APP_KEY`.
- Hub `allowed_origins` (project origin) + `REVERB_ALLOWED_ORIGINS` must allow the frontend origin.
- Client logs `PCNS Reverb connection could not start` and retries with backoff; polling continues.
- `notification_deliveries` rows with channel `reverb` move `pending → sent` when the signal is
  published; if they stay `pending`, check `schedule:work` is running `pcns:signals` every second.

## Backups and monitoring

- Back up the hub database (`application_credentials` secrets are encrypted with `APP_KEY` — back up
  `APP_KEY` separately and keep it stable).
- Health: `GET /up` (Laravel health) and container status; queue depth = `jobs` table rows;
  failed events = `notification_events.state = failed`; pending signals =
  `notification_deliveries` where channel=`reverb` and status=`pending`.
- Log query failures at warning level with `request_id`; never log notification payload bodies.
- Security: keep `APP_DEBUG=false`, `LOG_CHANNEL=stderr`, admin API disabled unless needed
  (`PCNS_ADMIN_HASH` empty), HTTPS-only origins in production, rate limits enabled, and never commit
  `.env` or credentials.
