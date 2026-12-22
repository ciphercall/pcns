#!/usr/bin/env bash
set -euo pipefail
hub="$(cd "$(dirname "$0")" && pwd)"
transport="$hub/../PeoplesTransportLaravel"
frontend="$hub/../pphlTransportReact"
cd "$hub"
case "${1:-setup}" in
setup)
  php artisan pcns:install
  (cd "$transport"; php artisan pcns:install-transport; php artisan pcns:link-local)
  ;;
start)
  pids=()
  stop_services() {
    for pid in "${pids[@]}"; do kill -- "-$pid" 2>/dev/null || true; done
  }
  trap stop_services EXIT
  trap 'exit 130' INT TERM
  start_service() {
    local dir="$1"; shift
    (cd "$dir"; exec setsid "$@") &
    pids+=("$!")
  }
  start_reverb_if_installed() {
    if (cd "$hub" && php artisan list --raw | awk '$1 == "reverb:start" { found=1 } END { exit !found }'); then
      if ! (exec 3<>/dev/tcp/127.0.0.1/8080) 2>/dev/null; then
        start_service "$hub" php artisan reverb:start --host=127.0.0.1 --port=8080
      fi
    else
      echo 'Laravel Reverb package is not installed; live WebSocket updates are disabled.' >&2
    fi
  }
  start_service "$hub" php artisan serve --host=127.0.0.1 --port=8001 --tries=1
  start_reverb_if_installed
  start_service "$hub" php artisan queue:work --queue=critical,notifications --sleep=1
  start_service "$hub" php artisan schedule:work
  start_service "$transport" php artisan serve --host=127.0.0.1 --port=8000 --tries=1
  start_service "$transport" php artisan schedule:work
  start_service "$frontend" node_modules/.bin/vite --host 127.0.0.1 --port 5173 --strictPort
  wait -n
  ;;
workers)
  (cd "$transport"; php artisan pcns:link-local)
  pids=()
  stop_services() {
    for pid in "${pids[@]}"; do kill -- "-$pid" 2>/dev/null || true; done
  }
  trap stop_services EXIT
  trap 'exit 130' INT TERM
  start_service() {
    local dir="$1"; shift
    (cd "$dir"; exec setsid "$@") &
    pids+=("$!")
  }
  start_reverb_if_installed() {
    if (cd "$hub" && php artisan list --raw | awk '$1 == "reverb:start" { found=1 } END { exit !found }'); then
      if ! (exec 3<>/dev/tcp/127.0.0.1/8080) 2>/dev/null; then
        start_service "$hub" php artisan reverb:start --host=127.0.0.1 --port=8080
      fi
    else
      echo 'Laravel Reverb package is not installed; live WebSocket updates are disabled.' >&2
    fi
  }
  if ! (exec 3<>/dev/tcp/127.0.0.1/8001) 2>/dev/null; then
    start_service "$hub" php artisan serve --host=127.0.0.1 --port=8001 --tries=1
  fi
  start_reverb_if_installed
  start_service "$hub" php artisan queue:work --queue=critical,notifications --sleep=1
  start_service "$hub" php artisan schedule:work
  start_service "$transport" php artisan schedule:work
  wait -n
  ;;
demo)
  cd "$transport"
  php artisan pcns:demo-settlement
  ;;
*) echo 'Usage: bash local.sh [setup|start|workers|demo]' >&2; exit 2 ;;
esac
