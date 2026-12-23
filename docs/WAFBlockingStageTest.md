# WAF: Short-Term CRS Blocking Test on Stage

How to take the WAF's OWASP CRS rules out of detection-only ("warn-only") mode
on **stage** for a short window, measure what gets blocked, and put it back.
Builds on the detection-only rollout in [WAFCanaryTestPlan.md](WAFCanaryTestPlan.md).

| | |
|---|---|
| **Target** | stage (`beta-stage.usa.gov`, `cms-stage.usa.gov`, `api-proxy-stage.usa.gov`) |
| **Switch** | `MODSEC_CRS_BLOCKING=on` on the stage `waf` app |
| **Script** | `scripts/waf-verify-dev.sh <host> [detection\|blocking]` |
| **Window** | a few working days, announced in advance |

---

## What the data showed before this test

Collected 2026-12-16 to 2026-12-18 from prod and stage New Relic logs (30 days)
and a local blocking replay.

1. **ModSecurity never saw the URL.** GoRouter sends every request to a route
   service as `GET /` (or `POST /`), with the real URL only in the
   `X-CF-Forwarded-Url` header. Every ModSecurity line on prod showed
   `[uri "/"]`. CRS rules that inspect the path or query string (SQLi and XSS
   in parameters, `/.env`, restricted extensions, …) never fired. Only headers,
   cookies, the method and request bodies were inspected.
2. **93% of prod's would-be blocks were one cookie.** Qualtrics' survey cookie
   `QSI_HistorySession` stores `<url>~<timestamp>`, which CRS 932270 reads as
   Unix tilde expansion. That was 1.18M of 1.27M would-be blocks, about 6% of all
   prod requests through the WAF. Crazy Egg's `_ce.s` caused the same false positive.
3. **CMS editing would break.** CRS 4 no longer ships Drupal exclusions; the old
   `tx.crs_exclusions_drupal=1` setting did nothing. Replaying every
   formatted-text value in the CMS as a save: **361 of 2,324 were blocked**,
   including 270 of 877 node bodies and every `field_header_html`. Causes were
   HTML comments, `<meta>`/`<style>`, `<img>`/`<svg>`, and ordinary prose such as
   "Get-Help", Spanish text in parentheses, and `&nbsp;for`.
4. **The rest was mostly scanners.** That means SQL injection in fake `Referer`
   and `User-Agent` headers, Acunetix/DotNetNuke/Exchange exploit cookies, Wiz
   `PUT` probes and a one-day `PATCH` burst. Outbound rule 959100 never fired.

## What changed (this branch)

| Change | Files |
|---|---|
| ModSecurity moved from the `:80` route-service block to a new local `:8880` hop that receives the real path and query string. `:80` passes the real URL and the real `Host`; `:8880` then forwards to the same 8881/8882/88xx blocks as before. What the apps receive is unchanged; this was verified by diffing old and new against a local echo upstream. | `etc/nginx/conf.d/default.conf`, `etc/nginx/nginx.conf.tmpl` |
| Per-space blocking switch. The two `pass` lines moved to `owasp-crs-detection-only.conf`; the entrypoint empties it when `MODSEC_CRS_BLOCKING=on`, and logs `WAF_CRS_MODE: …` at startup. **The default is detection-only.** | `etc/nginx/snippets/owasp-modsecurity-main.conf`, `etc/nginx/snippets/owasp-crs-detection-only.conf`, `docker-entrypoint-waf.sh` |
| USAGov exclusions (see the comments in the file for evidence and scope): the `QSI_HistorySession` and `_ce.s` cookies; `ARGS` on CMS entity add/edit forms when a Drupal session cookie is present; `text` on CKEditor media preview; 932370 on legacy RSS feed URLs (`&amp;WT.rss_ev`). The dead `crs_exclusions_drupal` setting is removed. | `opt/owasp-crs/rules/REQUEST-900-EXCLUSION-RULES-BEFORE-CRS.conf` |
| Verification script: a blocking mode, and a URL canary that proves the path is inspected. | `scripts/waf-verify-dev.sh` |

Paths above are under `.docker/src-waf/` unless shown otherwise.

Local results with blocking on, simulating GoRouter's request shape:
- 0 of 2,324 CMS saves were blocked for a logged-in editor. Without a session cookie, the same 361 were blocked.
- 554 of 559 real visitor URLs from the prod and stage logs passed. The 5 blocked were 4 CRLF/`Set-Cookie` injection probes and the RSS `&amp;` false positive, which is now excluded.
- Redirect domains, favicon, api-proxy and requests with no header behave exactly as before.

> **Expect more detections after deploy, even in detection-only.** With the URL
> visible, CRS now sees probes it was blind to (`/.env`, SQL injection in query
> strings, …). Detection volume will rise, mostly from scanners. This is the
> main reason to run detection-only for a while before blocking.

---

## 00. Before the window

### 00.1 Deploy the branch in detection-only mode

- [ ] dev, then stage, through the normal pipeline. Nothing blocks yet.
- [ ] Startup lines on each space:
  ```sh
  cf logs waf --recent | grep -E "rules loaded|WAF_CRS_MODE"
  ```
  **Expect:** `rules loaded inline/local/remote: 0/810/0` and
  `WAF_CRS_MODE: detection-only`.
- [ ] `./scripts/waf-verify-dev.sh beta-dev.usa.gov` and
  `./scripts/waf-verify-dev.sh beta-stage.usa.gov`. Every check should pass,
  and step 5's `920440` line in `cf logs` must show
  `[uri "/usagov-waf-canary.bak"]`. If it shows `[uri "/"]`, the inspection hop
  isn't live.

### 00.2 Let detection-only run on the new config

At least 3–5 days on stage. Ideally deploy to prod too, since prod
detection-only changes nothing for users and gives the real URL false-positive
picture. Then run the "would-be blocks" queries in section 03 and add an
exclusion for any real false positive **before** turning blocking on.

### 00.3 Send the heads-up

Stage CMS has real users: in the 30 days to 2026-12-18, `cms-stage` handled
about 288k requests, nearly as many as `beta-stage`. Tell everyone who uses the
stage CMS, and the security contact, the window and how to report a
`Request blocked by USAGov WAF` page. Include the time and the URL.

---

## 01. Turn blocking on (stage only)

```sh
cf target -o gsa-tts-usagov -s stage
cf set-env waf MODSEC_CRS_BLOCKING on
cf restart waf
cf logs waf --recent | grep -E "WAF_CRS_MODE|rules loaded"
```

**Expect:** `WAF_CRS_MODE: blocking (MODSEC_CRS_BLOCKING=on)`. The app is a
Docker app, so a restart picks up the variable and no restage is needed.

Then:

```sh
./scripts/waf-verify-dev.sh beta-stage.usa.gov blocking
```

**Expect:** both canaries return 403 with the body
`Request blocked by USAGov WAF`, which is distinct from the IP allowlist's
`Forbidden by USAGov`. Normal pages return 200, and the malformed body still
returns 400.

> `MODSEC_CRS_BLOCKING` survives deploys until it is unset. A pipeline deploy to
> stage during the window keeps blocking on.

## 02. Exercise the site during the window

- [ ] **Cypress** run against stage
- [ ] **CMS:**
  - SAML login, then logout
  - Create and edit a basic page and each other content type in use
  - Paragraphs: add, reorder, remove
  - `field_header_html`
  - A body with an HTML comment, an image, an inline style and Word-pasted text
  - Media library: upload and embed an image (CKEditor media preview)
  - Spanish translation: add and edit
  - Taxonomy term edit, block content edit
  - Content moderation state change, content lock, redirect add
- [ ] **Public site:** benefit finder, full questionnaire in English and Spanish; search; pages with UTM parameters; the RSS feeds
- [ ] **api-proxy-stage** consumers

## 03. Measure (New Relic, account 3489164)

Attribute names are lowercase: `modsecurity.id`, `modsecurity.data`,
`modsecurity.host` (now the real site host), `modsecurity.uri` (now the real
path). Spaces are in `tags.space_name`.

Actual blocks on stage during the window (one line per blocked request):

```sql
SELECT count(*) FROM Log
WHERE tags.space_name = 'stage' AND message LIKE '%ModSecurity: Access denied%'
FACET modsecurity.host, modsecurity.uri SINCE '<window start>' LIMIT 100
```

What caused them (rule and matched variable):

```sql
SELECT uniqueCount(modsecurity.unique_id) FROM Log
WHERE tags.space_name = 'stage' AND modsecurity.id NOT IN ('949110','959100','980170')
FACET modsecurity.id, capture(modsecurity.data, r'.*found within (?P<v>[A-Z_]+(:[A-Za-z0-9_.\-]+)?).*')
SINCE '<window start>' LIMIT 50
```

Would-be blocks in a detection-only space (use with `'prod'` for section 00.2):

```sql
SELECT count(*) FROM Log
WHERE tags.space_name = 'prod' AND modsecurity.id = '949110'
FACET modsecurity.host, modsecurity.uri SINCE 7 days ago LIMIT 100
```

Sort each row into one of three groups:
- **Attack or scanner**: correct block.
- **Real user, unimportant**: e.g. odd bots.
- **Real user, important**: exclusion needed.

For the third group, add the narrowest exclusion to
`REQUEST-900-EXCLUSION-RULES-BEFORE-CRS.conf` with its evidence in a comment.

## 04. Turn blocking off

```sh
cf target -o gsa-tts-usagov -s stage
cf unset-env waf MODSEC_CRS_BLOCKING
cf restart waf
cf logs waf --recent | grep WAF_CRS_MODE   # expect: detection-only
./scripts/waf-verify-dev.sh beta-stage.usa.gov
```

## Stop conditions

| Symptom | Action |
|---|---|
| An editor or Cypress flow gets `Request blocked by USAGov WAF` | Note the time and URL, then turn blocking off (section 04) if it blocks work. Find the rule in NR and add an exclusion. |
| Normal pages return 403 with `Request blocked by USAGov WAF` | Turn blocking off; that's a broad false positive. |
| 5xx from the WAF after deploying the branch | Redeploy the previous WAF image; the inspection hop is the likely cause. |
| `WAF_CRS_MODE` missing from startup | The old image is running; the switch does nothing. |

## Known limits

- Exclusions are limited by libmodsecurity 3.0.14. A regex target isn't
  accepted inside `ctl:`, and a config-time regex cookie target parses but has
  no effect. Cookie exclusions therefore use exact names, and the CMS exclusion
  drops all `ARGS` on edit forms. The CMS is behind the IP allowlist and Drupal
  enforces the login, which limits the risk.
- The session-cookie check matches the cookie **name** only, so a forged name
  skips `ARGS` inspection on CMS edit paths. Drupal then rejects the request.
- `Dockerfile-waf` labels the engine `MODSECURITY_ENGINE_VERSION="3.0.13"`, but
  apt installs 3.0.14. The `SFTWR_AUDIT` line reports the label.
