#!/usr/bin/env bash
#
# WAF / OWASP CRS verification against a deployed environment (USAGOV-2834).
#
# DELIBERATELY SENDS NO ATTACK PAYLOADS.
#
# Everything here is either an ordinary request or a merely non-conforming one.
# The canary probe sends a GET with a request body, which trips CRS rule 920170
# ("GET or HEAD Request with Body Content"). That exercises the identical code
# path an attack would -- rule match -> anomaly score -> nginx error log ->
# New Relic -- without putting a single attack signature on the wire, so it will
# not show up in anyone's threat feed and will not page the network security
# team. (Production already sees this request shape constantly from internet
# background noise; it is unremarkable traffic.)
#
# Attack-payload testing belongs in the local container instead, where it never
# touches the network at all:
#   docker build -f .docker/Dockerfile-waf .docker -t usagov-waf:test
#   docker run -d --name waf-test usagov-waf:test
#
# Why not the empty User-Agent probe (920330)? It was tried first and does not
# work through the real request path: curl sends User-Agent present-but-empty,
# which is what 920330 matches, but an intermediary (GoRouter) strips the empty
# header before it reaches the WAF, so the rule never fires. 920170 depends on
# the method and body rather than on a header something upstream may rewrite.
#
# NOTE ON SCORING: 920170 is severity 2 (CRITICAL) = 5 anomaly points, which
# equals the inbound threshold. In detection-only mode it is logged and NOT
# blocked; with MODSEC_CRS_BLOCKING=on on the waf app the same probe must return
# 403. Pass the mode the environment is in as the second argument.
#
# The URL canary (step 5) requests a made-up path ending in .bak, which trips
# 920440 ("URL file extension is restricted by policy"). It proves ModSecurity
# inspects the real URL: GoRouter sends the route service "GET /" and the real
# URL only in X-CF-Forwarded-Url, and before the :8880 inspection hop CRS never
# saw paths or query strings at all. No attack signature; the path just 404s.
#
# Usage:  ./scripts/waf-verify-dev.sh [host] [detection|blocking]
#         ./scripts/waf-verify-dev.sh beta-dev.usa.gov
#         ./scripts/waf-verify-dev.sh beta-stage.usa.gov blocking

set -uo pipefail

HOST="${1:-beta-dev.usa.gov}"
MODE="${2:-detection}"
BASE="https://${HOST}"
case "$MODE" in
  detection|blocking) ;;
  *) printf 'Mode must be "detection" or "blocking", got "%s"\n' "$MODE" >&2; exit 2 ;;
esac

# Attribution marker. Carried on EVERY request, including the one with no
# User-Agent, so anyone reading the logs can immediately tell what this was
# and who to ask. Change the contact before running.
TICKET="USAGOV-2834"
CONTACT="mark.vitek@gsa.gov"
MARK="X-USAGov-WAF-Test: ${TICKET} verification, contact ${CONTACT}"
UA="User-Agent: USAGov-WAF-Verification/1.0 (+${TICKET}; ${CONTACT})"

pass=0; fail=0
say() { printf '%s\n' "$*"; }
chk() { # chk <label> <expected-regex> <actual>
  if [[ "$3" =~ $2 ]]; then say "  PASS  $1 (got $3)"; pass=$((pass+1))
  else say "  FAIL  $1 (expected $2, got $3)"; fail=$((fail+1)); fi
}

say "WAF verification against ${BASE} (expecting CRS ${MODE} mode)"
say "Ticket ${TICKET} | contact ${CONTACT}"
say "No attack payloads are sent by this script."
say ""

# ---------------------------------------------------------------------------
say "1. Normal traffic still serves correctly (regression -- the thing that"
say "   actually matters; a WAF change breaking real users is the real risk)"
for path in "/" "/es" "/benefit-finder"; do
  codeout=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
       -H "$UA" -H "$MARK" -H 'Accept: text/html' "${BASE}${path}")
  chk "GET ${path}" '^(200|301|302|304)$' "$codeout"
done
say ""

# ---------------------------------------------------------------------------
say "2. Benign canary -- GET with a request body, trips CRS 920170."
say "   detection: expect a NORMAL response code (logged, not blocked)."
say "   blocking:  expect 403 with body 'Request blocked by USAGov WAF'."
codeout=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
     -X GET --data 'x=1' -H "$MARK" -H "$UA" "${BASE}/")
if [ "$MODE" = blocking ]; then
  chk "canary blocked" '^403$' "$codeout"
  bodyout=$(curl -s --max-time 20 -X GET --data 'x=1' -H "$MARK" -H "$UA" "${BASE}/")
  chk "403 comes from the WAF, not the IP allowlist" 'Request blocked by USAGov WAF' "$bodyout"
else
  chk "canary not blocked" '^(200|301|302|304)$' "$codeout"
fi
say ""
say "   -> Now confirm the detection reached the log:"
say "        cf logs \$ROUTE_SERVICE_APP_NAME --recent | grep '\\[id \"920170\"\\]'"
say "      and in New Relic, Modsecurity.id = 920170"
say "      (\"GET or HEAD Request with Body Content\") in the last few minutes."
say "      If normal traffic above logged NOTHING and this logged a line,"
say "      the detection pipeline is working end to end."
say "      920170 scores 5, so 949110 should fire alongside it."
say ""

# ---------------------------------------------------------------------------
say "3. Malformed request body still rejected (pre-existing rule 200002,"
say "   must be UNCHANGED by this work -- expect 400)"
codeout=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
     -X POST -H "$UA" -H "$MARK" -H 'Content-Type: text/xml' \
     --data 'not-valid-xml' "${BASE}/")
chk "malformed XML body rejected" '^400$' "$codeout"
say ""

# ---------------------------------------------------------------------------
say "4. Retired test rule is gone (used to return 403 for ?testparam=test)"
codeout=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
     -H "$UA" -H "$MARK" -H 'Accept: text/html' "${BASE}/?testparam=test")
chk "testparam no longer 403" '^(200|301|302|304)$' "$codeout"
say ""

# ---------------------------------------------------------------------------
say "5. URL canary -- ${BASE}/usagov-waf-canary.bak trips CRS 920440, proving"
say "   ModSecurity sees the real path (not the route service's 'GET /')."
say "   detection: expect 404 (logged, not blocked).  blocking: expect 403."
codeout=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
     -H "$UA" -H "$MARK" -H 'Accept: text/html' "${BASE}/usagov-waf-canary.bak")
if [ "$MODE" = blocking ]; then
  chk "URL canary blocked" '^403$' "$codeout"
else
  chk "URL canary not blocked" '^(404|200|301|302)$' "$codeout"
fi
say "   -> Confirm the detection names the real path:"
say "        cf logs \$ROUTE_SERVICE_APP_NAME --recent | grep '\\[id \"920440\"\\]'"
say "      and look for [uri \"/usagov-waf-canary.bak\"]. If 920440 never"
say "      appears, the image predates the :8880 inspection hop."
say ""

say "-----------------------------------------------------------------"
say "passed: ${pass}   failed: ${fail}"
say ""
say "Still to check by hand in New Relic / cf logs:"
say "  a. Error-log VOLUME. ModSecurity logs one line per matched rule; with"
say "     the real URL now inspected, expect more lines than before (mostly"
say "     scanner probes). Compare lines/min before and after the deploy."
say "  b. FALSE POSITIVES. Exercise CMS login, benefit-finder submission and"
say "     site search, then look for any 9xxxxx ruleId against those paths."
say "     Anything that appears is an exclusion to add BEFORE blocking."
say "  c. Startup lines should read 'rules loaded inline/local/remote: 0/810/0'"
say "     and 'WAF_CRS_MODE: ${MODE}' (detection-only / blocking)."
[ "$fail" -eq 0 ]
