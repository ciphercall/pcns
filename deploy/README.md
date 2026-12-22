# PCNS Hub — fleet / office deploy stack

Build context is the repository root; compose files live here.

```
docker compose -f docker-compose.yml -f docker-compose.fleet.yml --env-file .env -p pcns-scm up -d --build
```

Services: `api` (nginx + php-fpm on container port 8000, `/app/` proxied to `reverb:8080`), `worker`
(queue `critical,notifications`), `scheduler` (`schedule:work`), `reverb` (`reverb:start` on 8080).
No database container here — provide PostgreSQL 17 via `DB_*` in `.env`.

The `api` entrypoint runs `php artisan migrate --force` and, when `PCNS_AUTO_PROVISION=true` and the
`PCNS_APP_*` / `PCNS_KEY_ID` / `PCNS_SECRET` variables are set, `php artisan pcns:provision-app`.

See `../docs/OPERATIONS.md` for the fleet registry entry template and the update/verify procedure.
