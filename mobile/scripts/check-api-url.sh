#!/usr/bin/env bash
# Validates the backend URL a test APK will be built against. Exits non-zero with a plain reason, so a workflow can never again
# produce an APK that points at a placeholder. Prints `https` or `local-http` on success (what kind of origin it is).
set -u
url="${1:-}"
fail() { echo "ERROR: $1" >&2; exit 1; }

[ -n "$url" ] || fail "no backend URL. Give the workflow the 'api_url' input, set the MOBILE_DEBUG_API_URL repository variable, or fix mobile/debug-backend-url.txt."
case "$url" in */) fail "remove the trailing slash from '$url'." ;; esac
case "$url" in *[[:space:]]*) fail "the URL contains whitespace." ;; esac

host="$(printf '%s' "$url" | sed -E 's#^[a-zA-Z]+://##; s#[:/].*$##' | tr 'A-Z' 'a-z')"

# Never production, never a placeholder.
case "$host" in
  getmotiongrove.com|*.getmotiongrove.com) [ "${ALLOW_PRODUCTION:-}" = "1" ] || fail "'$host' is production. Test builds must point at staging or a local disposable backend (or run the workflow with allow_production=true)." ;;
  *.invalid|invalid|*.example|example.*|*.example.com|*.example.org|*.example.net|*.example.test|*.test|your-*|*placeholder*|changeme*|*.local.invalid)
    case "$host" in localhost|127.0.0.1) ;; *) fail "'$host' is a placeholder, not a real backend." ;; esac ;;
esac

case "$url" in
  https://*) echo "https" ;;
  http://localhost|http://127.0.0.1) echo "local-http" ;;
  http://localhost:*|http://127.0.0.1:*)
    port="${url##*:}"; case "$port" in ''|*[!0-9]*) fail "'$url' is not a plain loopback URL." ;; esac; echo "local-http" ;;
  http://*) fail "plain http is only accepted for the phone's own loopback (http://localhost:PORT with 'adb reverse'). Use https for '$host'." ;;
  *) fail "'$url' is not an http(s) URL." ;;
esac
