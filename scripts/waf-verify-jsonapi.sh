#!/usr/bin/env bash
#
# Checks the WAF's CMS JSON:API allowlist (USAGOV-3032) against a LOCAL
# container. Client addresses are simulated with X-Forwarded-For, which the WAF
# only trusts from private addresses, so this does not work on a deployed WAF.
#
#   docker build -f .docker/Dockerfile-waf -t usagov-waf:test .docker
#   ./scripts/waf-verify-jsonapi.sh [image]
#
# There is no CMS behind the container, so a request that passes the allowlist
# gets a 5xx. Only 403 (refused) or 5xx (let through) count as answers.

set -uo pipefail

IMAGE="${1:-usagov-waf:test}"
NAME="waf-jsonapi-test-$$"
HOST="cms.usa.gov"
OUTSIDE="203.0.113.9"
SALESFORCE="198.51.100.7"
GSA="159.142.10.20"
GSA6="2607:6540:2000:800::5"

pass=0; fail=0
trap 'docker rm -f "$NAME" >/dev/null 2>&1' EXIT

start() { # start <JSONAPI_IP_ALLOWED>
  docker rm -f "$NAME" >/dev/null 2>&1
  docker run -d --name "$NAME" -p 127.0.0.1::80 \
    -e WAF_SPACE=prod -e IP_ALLOW_ALL_CMS=1 -e IP_ALLOW_ALL_WWW=1 \
    -e JSONAPI_IP_ALLOWED="$1" -e IPV6_ALLOWED="2607:6540:2000:800::/64" \
    "$IMAGE" >/dev/null || exit 1
  PORT=$(docker port "$NAME" 80/tcp | head -n1 | sed 's/.*://')
  for _ in $(seq 60); do
    curl -s -o /dev/null --max-time 5 "http://127.0.0.1:${PORT}/" && return
    sleep 1
  done
  echo "WAF did not start:"; docker logs "$NAME" 2>&1 | tail -n 20; exit 1
}

check() { # check <refused|allowed> <client ip> <X-CF-Forwarded-Url> [request line path]
  local want='^5[0-9][0-9]$' code
  [ "$1" = refused ] && want='^403$'
  code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 --path-as-is \
    -H "X-Forwarded-For: $2" -H "X-CF-Forwarded-Url: $3" \
    "http://127.0.0.1:${PORT}${4:-/}")
  if [[ "$code" =~ $want ]]; then
    pass=$((pass+1)); printf '  PASS  %-7s %-22s %s %s (%s)\n' "$1" "$2" "$3" "${4:-}" "$code"
  else
    fail=$((fail+1)); printf '  FAIL  %-7s %-22s %s %s (%s)\n' "$1" "$2" "$3" "${4:-}" "$code"
  fi
}

PATHS=(
  /jsonapi /jsonapi/node/basic_page /jsonapi/archived-nodes
  '/jsonapi/deleted-nodes?deleted=1' /es/jsonapi /es/jsonapi/archived-nodes
  /JSONAPI/node/basic_page //jsonapi /%6asonapi /%4Asonapi /%256asonapi
  /%6a%73%6f%6e%61%70%69 /index%2ephp/jsonapi
)

echo "1. JSON:API with an allowlist, IP_ALLOW_ALL_CMS=1"
start "# comment 10.9.8.7
allow 159.142.0.0/16;
allow ${SALESFORCE};"
for p in "${PATHS[@]}"; do
  check refused "$OUTSIDE" "https://${HOST}${p}"
  check allowed "$SALESFORCE" "https://${HOST}${p}"
done
check allowed "$GSA" "https://${HOST}/jsonapi"
check allowed "$GSA6" "https://${HOST}/jsonapi"

echo "2. A forged address ahead of the real one does not help"
check refused "${SALESFORCE}, ${OUTSIDE}" "https://${HOST}/jsonapi"

# With USAGOV-3002 the WAF replaces a missing path with "/", so the request is
# let through but no longer asks for JSON:API. Either outcome is safe; what
# must never happen is the JSON:API path being sent to the CMS.
echo "3. Forwarded URL without a path, JSON:API in the request line"
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 30 \
  -H "X-Forwarded-For: $OUTSIDE" -H "X-CF-Forwarded-Url: https://${HOST}" \
  "http://127.0.0.1:${PORT}/jsonapi/pathless-probe")
sleep 1
upstream=$(docker logs "$NAME" 2>&1 | grep 'could not be resolved' | tail -n1)
if [ "$code" = 403 ]; then
  pass=$((pass+1)); echo "  PASS  refused (403)"
elif [[ "$code" =~ ^5 && "$upstream" == *'"GET / HTTP'* ]]; then
  pass=$((pass+1)); echo "  PASS  sent to the CMS as / ($code)"
else
  fail=$((fail+1)); echo "  FAIL  $code, upstream: $upstream"
fi

echo "4. The rest of the CMS, and www, are unaffected"
for p in / /node/1 /user/login '/about?dest=/jsonapi'; do
  check allowed "$OUTSIDE" "https://${HOST}${p}"
done
check allowed "$OUTSIDE" "https://www.usa.gov/about"

echo "5. An empty allowlist refuses everyone"
start ""
check refused "$SALESFORCE" "https://${HOST}/jsonapi"
check refused "$GSA" "https://${HOST}/jsonapi"
check allowed "$OUTSIDE" "https://${HOST}/node/1"

echo "passed: ${pass}   failed: ${fail}"
[ "$fail" -eq 0 ]
