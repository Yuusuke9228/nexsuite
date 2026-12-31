#!/usr/bin/env sh
set -eu

APP_LANG_NORMALIZED=${APP_LANG:-${APP_DEFAULT_LOCALE:-ja}}
case "$APP_LANG_NORMALIZED" in
  en*) APP_LANG_NORMALIZED="en" ;;
  *) APP_LANG_NORMALIZED="ja" ;;
esac

msg() {
  key="$1"
  case "$key:$APP_LANG_NORMALIZED" in
    usage:en) printf '%s\n' "Usage: run_local_ai_python.sh <script_path> [args...]" ;;
    runtime_missing:en) printf '%s\n' "Python runtime not found for local AI scripts." ;;
    usage:*) printf '%s\n' "Usage: run_local_ai_python.sh <script_path> [args...]" ;;
    runtime_missing:*) printf '%s\n' "Python runtime not found for local AI scripts." ;;
  esac
}

if [ "$#" -lt 1 ]; then
  msg usage >&2
  exit 2
fi

SCRIPT_PATH="$1"
shift

BASE_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

try_exec() {
  PY="$1"
  shift
  if [ "$PY" = "python3" ]; then
    if command -v python3 >/dev/null 2>&1; then
      exec python3 "$SCRIPT_PATH" "$@"
    fi
    return 0
  fi

  if [ -x "$PY" ]; then
    exec "$PY" "$SCRIPT_PATH" "$@"
  fi
}

try_exec "$BASE_DIR/.venv-linux-ai/bin/python" "$@"
try_exec "$BASE_DIR/.venv_local_ai/bin/python" "$@"
try_exec "$BASE_DIR/.venv-local-ai/bin/python" "$@"
try_exec "/usr/local/bin/python3" "$@"
try_exec "/usr/bin/python3" "$@"
try_exec "python3" "$@"

msg runtime_missing >&2
exit 1
