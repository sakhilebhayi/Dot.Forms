# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Forms)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26).
- Run on Dot.Forms on 2026-12-01.
- Structure copied from InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and from the Dot.Files and Dot.Design EA runs. Every finding here was measured afresh.

**What was audited:** `main` at `57107c5`. `gh repo view` confirms `main` is the default branch; the only other long-lived branch, `feature/ecosystem-sso`, was last touched 2026-06-27 and is stale.
- Live site: `https://forms.infodot.co.za`.
- Deploys are manual only (`deploy.yml`, `workflow_dispatch`), so merging does not deploy.
- The stack is **Laravel 13.37** (not 12, as older docs say), Livewire 3.8, Jetstream 5.5, PHP 8.4, one SQLite file in production.

**Method:**
- Three read-only code audits in parallel:
  - security, authentication and tenant isolation;
  - public submission abuse, uploads and respondents' personal data (POPIA);
  - email, notifications, cron, operations, CI, performance and code quality.
- The tooling: the full PHPUnit suite, the frontend build, PHPStan, Pint, `composer audit` and `npm audit`.
- Live checks from an ordinary client: status codes, the SSO sign-in path, headers, cookies, exposure probes and mail DNS.
- Proofs of concept as local tests against a throwaway SQLite database (never production). The headline findings were each reproduced.
- A rendered pass on a local copy, signed in as a throwaway test user, with a form made from the "Job application" template:
  - an axe-core sweep (WCAG 2.2 A/AA) of 14 pages at 1440 and 390 px, light and dark: 56 states;
  - screenshots of each page, and a walk through the public form;
  - the Impeccable detector over `resources/views` and `resources/css`.

Nothing in production was changed and no real data was touched. **The repository is public**, so exploit detail for the open security findings is kept out of it, in the owner's private audit folder (`~/Dot/forms-audit-private/SECURITY_DETAILS.md`). The rows below name the area and the fix, not the method.

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 101 PHP files in `app/`. The product is 9 Livewire components; `Builder.php` alone is 1,080 lines, `PublicView.php` 460, `Submissions.php` 319. 67 test files | file counts |
| PHP tests | **554 tests: 551 pass, 3 skipped** (Jetstream API tokens, which are off), 4,202 assertions, 38 s on SQLite | `php artisan test` |
| Frontend | `npm run build` succeeds in 2.5 s. `app.js` 38 kB gzip, `chart.js` 52 kB gzip. No JS tests exist | `npm run build` |
| Static analysis | PHPStan level 5: **169 errors** (86 are Eloquent property typing). CI runs it with `continue-on-error` | `phpstan analyse` |
| Style | `pint --test` passes (0 files) | `pint --test` |
| Dependencies | `composer audit`: **14 advisories in 6 packages**: symfony http-foundation ×5, routing ×3, http-kernel ×2, mailer ×2 (STARTTLS), yaml ×1, laravel/framework ×1 (low). Informational in CI. `npm audit`: 0 | audits |
| Live sign-in | `/login`, `/forgot-password`, `/reset-password/x` → 302 `/sso/login`. `/register` → `/sso/login?screen=register`. `/sso/login` → InfoDot authorize with state, nonce and PKCE S256. `/dashboard` → `/login` | `curl` |
| Live exposure | `.env`, `.git/config`, `storage/logs/laravel.log` → 403. `vendor/*`, `composer.json`, `phpinfo.php` → 404. Unknown route → branded 404. `/api/user` (JSON) → 401. **`/.well-known/security.txt` → 404** | `curl` |
| Live headers | **CSP is report-only** and allows `'unsafe-inline' 'unsafe-eval'`. HSTS 180 days without `includeSubDomains`. `X-Frame-Options: SAMEORIGIN`, nosniff, Referrer-Policy, Permissions-Policy. Server LiteSpeed, no `X-Powered-By` | `curl -I` |
| Live cookies | `dotforms-session`: secure, httponly, `samesite=lax`, 2 hours. XSRF-TOKEN: secure, lax | `curl -I` |
| Live health | `/up` 200 (3.2 s on one sample). `/up/scheduler` 200: the scheduler and queue heartbeats are fresh | `curl` |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address. DKIM `default._domainkey` present | `dig` |
| Accessibility (axe) | **34 of 56 states clean.** Failures are all colour contrast: the `mailto:` link on the three legal pages (every width and scheme), the Jetstream profile and team pages (in dark mode the team page's own heading is unreadable), and the page-break marker in the builder in dark mode | local sweep |
| Design detector | 11 hits, 9 false positives (mail button borders, a doc comment, the carbon selected-field rule). Two real: `max-width` and `width` transitions in `carbon.css:364, 435` | `impeccable detect` |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **3.0** | **One Critical open (S-01): a signed-in user can read other companies' submission answers.** Reproduced locally. Highs: respondent uploads served from the app's own origin (S-02, S-19), a builder authorisation gap that bypasses integration approval (S-03), viewers can delete and change copies (S-04), weak bot defences (S-20). POPIA: consent never recorded, no retention, files never deleted, no way to find or erase one respondent's data, no notice on the public form (D-01..D-04).<br>Positive: a strict OIDC client (RS256, PKCE, nonce, `jti` replay guard, no open redirect), a global team scope on `Form`, scoped relations everywhere else, mount-time gates, a hashed form password, a safe formula parser, an SSRF guard with redirects off |
| Functional correctness and regression stability | 15% | **3.5** | **One Critical open (F-01): every builder save, including the 30-second autosave, cuts all earlier answers loose from their fields**, so they show blank in the desk, the exports and the AI summary. Reproduced locally. Open and close dates, response limits and unpublishing are not enforced when a response comes in (F-02, F-03). 551 tests are green but none covers these paths |
| UX/UI quality and usability | 15% | **6.5** (partially verified) | The Carbon Book is coherent and distinctive on every product surface at 1440 and 390 px; the mobile press works. Points lost on: Jetstream team and profile pages still in the old style and broken in dark mode (U-01); uploaded files shown as bare paths with no download (U-03); the public form's `<title>` is "Dot.Forms", not the form's name (U-02). Checked on a local copy with one form, not with a production-sized desk |
| Accessibility | 10% | **6.0** (partially verified) | 34/56 states clean, every failure is contrast (A-01). Earlier R-work gave labels, focus rings and reduced-motion guards. Points lost on: no accessibility check in CI (A-02), no keyboard or screen-reader pass recorded (A-03), 16 identical "Use it" buttons on the templates page (A-04) |
| Email and notification reliability | 10% | **4.5** | The owner's "new copy" email is queued on its own queue and drained by a separate crontab line, so the essential-only order does not stop it (`/up/scheduler` proves the worker runs). Points lost on: nothing guards the host mail settings and production delivery was not proven (E-01); one recipient only, no opt-out (E-02); retries with no backoff (E-03); invitations sent synchronously with no recovery (E-04); no in-app notifications and no respondent receipt (E-06); webhooks sent inside the respondent's request, no retry, no delivery log (E-08); DMARC `p=none` (E-07) |
| Performance and scalability | 10% | **5.5** | SQLite is tuned (WAL, `busy_timeout`, `IMMEDIATE`), the public form is cached at 0 queries, the desk paginates. Points lost on: the autosave rewrites every field and writes a version every 30 s even when nothing changed (P-03); no index on `form_fields.form_id`, `forms.team_id` and other hot columns (P-04); an analytics N+1 (161 queries for 20 forms, P-01); exports built in memory in the request (P-02); no measured response time or concurrency figure (P-05) |
| Code quality and architecture | 10% | **6.0** | Pint clean, a registry (`FieldTypes`) owns field behaviour, a 551-test suite. Points lost on: 169 PHPStan errors not gating CI (Q-01); `Builder.php` at 1,080 lines owning persistence, roles, integrations and AI (Q-02); delete-and-recreate persistence (root of F-01); stale docs (Q-03); missing tests for the broken paths (T-01) |
| Infrastructure and operational reliability | 10% | **5.0** | Strong deploy engineering: manual and confirmed, CI in front, forced `APP_DEBUG=false`, a sensitive-path probe, a flock-protected crontab write with read-back, `/up`, `/up/scheduler` with a 15-minute watchdog, a token-protected Guardian health endpoint. Points lost on: the nightly SQLite backup is paused and the only other copies are hot deploy tarballs on the same host (O-01); deploy not pinned to the tested commit (O-02); logs that never rotate and a log workflow that shows the wrong file (O-03, O-04); report-only CSP (S-07); advisories not gating CI (S-08) |
| **Weighted total** | 100% | **4.8 / 10** | |

Weighted: 3.0×0.20 + 3.5×0.15 + 6.5×0.15 + 6.0×0.10 + 4.5×0.10 + 5.5×0.10 + 6.0×0.10 + 5.0×0.10 = **4.80**.

**Gate: FAILED.** Two Critical findings are open (S-01 and F-01). The brief says a high overall score can never compensate for an unresolved Critical, tenant-isolation failure or data-integrity risk, so no score can stand until both are fixed and retested.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron:** every platform runs only essential jobs (email and notification) until the ecosystem is built.
  - Here `config/dot_cron.php` has an empty `essential` list. For mail that is **correct**: the owner's submission email is a queued notification, drained by `queue:work` on its own crontab line (`deploy.yml:486`), outside `schedule:run`, so the order does not reach it. The heartbeats stay on.
  - The order does pause two jobs that matter: `forms:close-expired`, which is today the only thing enforcing close dates (F-02), and the nightly SQLite backup (O-01). EA-2 removes the first dependency by enforcing dates at submit time; the backup needs an owner decision.
- **Backups:** nightly backups are paused. InfoDot's `backups.yml` (mode=run, then mode=verify) is the pre-deploy backup for every EA deploy.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" marks an item that needs the owner's access, credentials, DNS or a decision. "Private" means the method is in the private file.

### Security
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | **Critical** | Cross-tenant read: a signed-in user can read submission answers belonging to other companies. Reproduced locally. Once fixed, the host logs should be checked for past use (POPIA s22 notification is then the owner's decision) | private |
| S-02 | **High** | Respondent file uploads can carry active content that is then served from the app's own origin (stored XSS). Proven against Livewire's real upload path | `PublicView.php`; private |
| S-03 | **High** | A form-level authorisation gap in the builder lets a lower role bypass the R-30 two-person integration approval | `Builder.php`; private |
| S-04 | **High** | The Viewer role (and a per-form viewer) can change status, stamp, assign, annotate, export and hard-delete copies: actions authorise only at mount, which admits viewers. The buttons are shown to them | `Submissions.php:50-177`; `JetstreamServiceProvider.php:67` |
| S-05 | Medium | Authorisation runs only at `mount()`: a member removed from the company keeps working through a saved page state | `Submissions.php`, `Builder.php`; private |
| S-06 | Medium | CSV/XLSX formula injection: respondent text starting with `=`, `+`, `-`, `@` becomes a live formula (default value binder) | `FormSubmissionsExport.php:53-66` |
| S-07 | Medium | CSP is report-only with `'unsafe-inline' 'unsafe-eval'`; files under `/storage` get no security headers at all | `SecurityHeaders.php:33, 63-75`; live headers |
| S-08 | Medium | 14 framework advisories (symfony mailer STARTTLS, http-foundation, routing, http-kernel); `composer audit` does not gate CI | `composer audit` |
| S-19 | **High** | Respondent files and signatures are public URLs with no access control; the desk shows the raw path and offers no authorised download; webhook payloads carry the paths | `config/dotforms.php:10`; `PublicView.php:419` |
| S-20 | **High** | Public-form bot defences are weak: they can be bypassed, there is no global ceiling per form and no challenge option | `PublicView.php`; private |
| S-21 | Medium | No trusted-proxy configuration; if the host sits behind a proxy every respondent shares one IP for the limiter and the stored IP (unverified on the host) | `bootstrap/app.php` |
| S-16 | Medium | The public form stores answer keys that are not fields of the form (any size, any shape) and forwards them to webhooks | `PublicView.php:249` |
| S-23 | Medium | No length caps on several answer types (email, url, number, date); no item limit on optional multi-value answers | `FieldTypes`, `PublicView::rules()` |
| S-09 | Low | Two gaps in the outbound-request (SSRF) guard | `SsrfGuard.php`; private |
| S-10 | Low | Outbound webhooks are unsigned | `FormSubmissionIntegrationDispatcher.php` |
| S-11 | Low | Builder media paths are client-writable (pointing at another stored file; output is escaped) | `Builder.php:529, 569-571` |
| S-12 | Low | Other client-writable component state; the AI builder calls OpenAI synchronously with no throttle (spend) | `AiAnalytics.php:23`, `AiFieldSuggestion.php:20`, `AiBuilder.php` |
| S-13 | Low | `DOTSSO_ENABLED` defaults to false; while off, local login and reset are live and reset reveals whether an account exists (**Owner**: production appears on, confirm the host value) | `config`, `User.php` |
| S-14 | Low | `POST /auth/ecosystem` is unthrottled and its sessions skip the SSO revocation middleware | `routes/web.php:31` |
| S-15 | Low | `SESSION_SECURE_COOKIE` is not forced (live cookie is secure today); HSTS without `includeSubDomains` | `config/session.php` |
| S-17 | Low | The builder presence-channel authoriser admits former members (broadcasting is off in production) | `FormBuilderChannelAuthorizer.php:34-36` |
| S-18 | Info | The entitlement check lets requests through when InfoDot is unreachable (documented continuity trade-off) | `EnsureCompanyEntitled` |
| S-24 | Low | A client-chosen submission token can return another copy's receipt (UUIDs, not guessable) | `PublicView.php` |
| S-25 | Low | The custom-CSS sanitiser allows external `url()`, so a form can call a third-party server with every respondent's IP | sanitiser |
| S-26 | Low | Public uploads are not scanned for malware | — |
| S-27 | Low | Livewire temporary uploads use defaults (12 MB, 60/min), about 720 MB/min of writes per IP on a shared host | `config/livewire.php` |

### Data protection (POPIA, respondents)
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| D-01 | **High** | Consent is checked but never recorded: no time, no wording or version stored, so a company cannot prove what a respondent agreed to | `PublicView.php:43, 243` |
| D-02 | **High** | No retention: the builder offers "retention days" but nothing reads it. Deleting copies, forms, teams or users removes rows only; uploaded files and signatures stay on disk forever, though the privacy policy says deletion removes the data | `Builder.php:501, 558`; `Submissions.php:173`; `Index.php:99`; no `Storage::delete` in `app/` |
| D-03 | **High** | No access or erasure path for respondents: no "find everything for this email", no per-person export or erase, no record of erasures | `Submissions.php:184, 306` |
| D-04 | **High** | The public form carries no privacy notice or link: it says "Your answers go to {team} only", which is inaccurate when integrations are on, and it does not say the IP address and browser are stored. The policy omits the user agent | public form; `FormSubmissionIntegrationDispatcher.php:30-46`; `policy.md` |
| D-05 | Medium | Raw IP and full user agent are kept forever, shown to every desk viewer and sent to integrations | `PublicView.php:314-315` |
| D-06 | Medium | No audit trail for exports, deletions or approval decisions on personal data | — |
| D-07 | Medium | Unsubmitted answers stay in the browser's `localStorage` (draft safety), visible to the next person on a shared device | R-30 draft safety |
| D-08 | Medium | Integrations receive every answer plus IP and user agent, with no field filtering and nothing told to the respondent | dispatcher |
| D-09 | Low | Backups (when they run) keep 14 copies, so deleted rows survive there; not stated in the policy | `BackupSqliteDatabase` |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | **Critical** | Every builder save deletes and recreates every field with new ids, while answers are stored and read by field id. One edit, or the 30-second autosave of any open builder tab, makes every earlier answer show blank in the desk, the CSV/XLSX export, webhooks' resolved data and the AI summary. The answers are still in the database (the JSON is intact) and can be re-attached. Reproduced: field id 1 became 2 and the export row went blank. Behaviour dates from the first commit; no test covers it. **Owner**: production data is affected to the extent forms were edited after receiving copies; EA-1 ships a dry-run repair report first | `Builder.php:601, 303-350, 417`; `PublicView.php:249`; `Submissions.php:261`; `FormSubmissionsExport.php:56`; `builder.blade.php:657` |
| F-02 | **High** | Open date and response limit are stored but never enforced; the close date is enforced only by `forms:close-expired`, which the essential-only order has paused. Reproduced: a form closed yesterday accepted a copy and emailed the owner | `Builder.php:489-491, 550-552`; `CloseExpiredForms.php:39`; `routes/console.php:15` |
| F-03 | **High** | Submit never re-checks that the form is still published: a page loaded before unpublishing keeps submitting. Reproduced, together with a response limit of 1 being exceeded | `PublicView.php:70-73, 192-330` |
| F-04 | Medium | Conditional logic evaluates raw input before validation: an array where a value is expected gives a 500, which also feeds the Guardian error counter | `FormFieldVisibilityEvaluator::normalize` |
| F-05 | Medium | Embedded forms probably cannot submit: the session cookie is `SameSite=lax`, so Livewire calls from a third-party iframe carry no session (unverified in a browser) | `config/session.php:202` |
| F-06 | Medium | Desk search runs `LIKE` over the stored JSON: it cannot find non-ASCII text or text with `/`, matches JSON keys and does not escape `%`/`_` | `Submissions.php:306` |
| F-07 | Low | View and start counters can be inflated (no dedupe without a cookie) | `PublicView.php:94` |
| F-08 | Low | Duplicate-submit guard is check-then-insert on a non-unique index: concurrent submits can create two copies and two emails | `form_submissions(form_id, client_token)` |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | **High** | Jetstream team and profile pages are still in the pre-Carbon style (white cards, yellow buttons) and in dark mode the team page's heading is near-invisible on the dark desk | screenshot `dark-1440 /teams/1`; axe |
| U-02 | Low | The public form's `<title>` is "Dot.Forms", not the form's name (tabs, history, screen readers) | local render |
| U-03 | Medium | Uploaded files appear in the desk as a bare storage path with no download action (ties to S-19) | `submissions.blade.php` |
| U-04 | Low | `max-width` and `width` transitions in `carbon.css` (layout animation) | `carbon.css:364, 435` |
| A-01 | Medium | Contrast failures in 22 of 56 states: the `mailto:` link on the privacy, terms and cookies pages; profile and team pages; the builder's page-break marker in dark mode | axe sweep |
| A-02 | Medium | No accessibility check in CI | `ci.yml` |
| A-03 | Medium | No keyboard walk or screen-reader pass recorded for the builder's click-to-select canvas, ranking, matrix and signature fields | — |
| A-04 | Low | The templates page has 16 buttons all named "Use it" with no distinguishing accessible name | local render |

### Email, notifications and integrations
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | Nothing guards the mail settings: `config/mail.php` defaults to `log`, `MAIL_FROM_ADDRESS=null` defeats the default sender, there is no deploy invariant or Guardian mail check, and with `log` the jobs "succeed". Production delivery was not proven in this audit (**Owner**: confirm host `MAIL_*`, or copy InfoDot's as for Dot.Files and Dot.Design, then one test send) | `config/mail.php:17, 114` |
| E-08 | **High** | Webhooks and CRM pushes run inside the respondent's submit request (8 s timeout × up to 5 targets), with no retry and no delivery log; a slow target can error the respondent after the copy is saved | `PublicView.php:329`; dispatcher `:63` |
| E-02 | Medium | One email per copy, only to the form's creator; no team routing, opt-out, digest or throttle against shared-host SMTP quota; a creator who left the team keeps receiving answers' notice | `NewFormSubmissionNotification` |
| E-03 | Medium | Queue retries have no backoff (3 tries in seconds), and `retry_after` equals the worker timeout (duplicate risk) | `config/queue.php`; `deploy.yml:486` |
| E-04 | Medium | Team invitations send synchronously after the row is written; an SMTP error leaves an orphan invite that blocks a retry | `InviteTeamMember.php:32-37` |
| E-05 | Low | The owner email links to the public form, not to the copy in the desk; time has no timezone; plain-text layout prints `config('app.name')` | mail templates |
| E-06 | Medium | No in-app notification centre and no respondent receipt email | — |
| E-07 | Medium | DMARC `p=none` with no `rua`; SPF softfail (**Owner**: DNS) | `dig` |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | Analytics dashboard N+1: 161 queries for 20 forms | `Analytics.php:50-54, 83-94` |
| P-02 | Medium | Exports load every copy into memory and build XLSX inside the request | `FormSubmissionsExport.php:36-40` |
| P-03 | Medium | Autosave rewrites every field and writes a version every 30 s even with no change (~120 versions per hour per open tab, a write lock each time) | `Builder.php:347` |
| P-04 | Medium | Missing indexes: `form_fields.form_id`, `forms.team_id`/`user_id`, `form_submissions.submitted_at`/`assigned_to`/`user_id` | migrations |
| P-05 | Medium | No measured response time or concurrency figure on the production engine | — |
| P-06 | Low | The `ai` queue is drained but unused: AI jobs run synchronously in the request (20 s timeout) | `AiFormGenerator` |

### Operations and CI
| ID | Sev | Finding | Owner |
| --- | --- | --- | --- |
| O-01 | **High** | The nightly SQLite backup is paused by the cron order; the only other copies are deploy tarballs taken hot before maintenance mode (WAL files copied as plain files), 3 deep, on the same host. `deployment-cpanel.md` still says the backup runs nightly | **Owner**: decide whether the backup runs as an exception; InfoDot `backups.yml` covers deploys |
| O-02 | **High** | Deploy not pinned to the commit CI tested: CI and the build run on the dispatched ref, the host runs `git reset --hard origin/main` (`deploy.yml:263-266`) | |
| O-03 | Medium | `server-logs.yml` tails the newest `*.log`, which is always a cron log, never `laravel.log`; cron logs keep one minute of output | |
| O-04 | Medium | `LOG_STACK=single`, `LOG_LEVEL=debug`: the log never rotates; errors go nowhere but the file | |
| O-05 | Low | The post-deploy smoke check skips `/up/scheduler` and any database-backed page | |
| O-06 | Low | `config:cache` is skipped because of one `env()` call outside config (`AiFormGenerator.php:42`) | |
| O-07 | Low | `set-guardian-token.yml` puts the token on a remote command line and rewrites `.env` with `mv`; two workflows have no `permissions:` block | |
| O-08 | Low | No `security.txt` and no root `SECURITY.md` | |

### Code quality and tests
| ID | Sev | Finding |
| --- | --- | --- |
| Q-01 | Medium | 169 PHPStan level-5 errors; CI runs it informationally, so the count can only grow |
| Q-02 | Medium | `Builder.php` (1,080 lines) owns persistence, roles, integrations, versions and AI; persistence by delete-and-recreate is the root of F-01 |
| Q-03 | Low | Stale docs: `tasklist.md` (April), `wiki.md` (`DB_DATABASE=infodot`), generic `deployment.md`, `deployment-cpanel.md` silent on the cron pause, stale "npm audit is red" comment in `ci.yml`, docs say Laravel 12 |
| T-01 | Medium | No test for F-01, F-02, F-03, S-01, S-03, S-04; `EssentialCronTest` loops over an empty list and asserts nothing, and no test pins the heartbeats as essential |

## 4. Verified sound (positive evidence)

**Sign-in (InfoDot OIDC)**
- Authorisation code with PKCE S256; state and nonce server-side, single use, 10-minute expiry, at most 5 pending.
- ID tokens RS256 only (no `none`, no HMAC confusion); signature by `kid`, `iss`, `aud`, `azp`, `exp`, `iat`, max age, nonce via `hash_equals`; `email_verified` required.
- Session regenerated at login; logout POST-only. Back-channel logout signature-checked with a one-time `jti`; revocation enforced per request.
- Account linking by uuid first, by email only when both sides are verified, otherwise an HMAC'd 6-digit claim code (10 minutes, 5 attempts).
- Deep-link sanitiser rejects other hosts, `//`, backslashes, `..` and control characters through three decoding levels. No open redirect found.
- Local login, register, reset and 2FA challenge are intercepted when SSO is on (live: all 302 to `/sso/login`). Registration closed by default. Jetstream API tokens off.

**Tenant isolation (apart from S-01, S-03, S-04, S-05)**
- `Form` has a global team scope; submissions, versions and templates are read through scoped relations.
- Every routed component checks the team `view` gate, `assertBelongsToTeam` and the role ability at mount; `Builder::persist()` re-authorises on every save.
- Livewire model properties cannot be swapped (checksummed snapshot).
- Search and the dashboard's form picker stay within the current team, with bound parameters and escaped wildcards.

**Public form**
- Form password: bcrypt hash only, checked server-side at render and at submit, unlocks throttled.
- Hidden fields record the master's value, never the client's. Calculated fields are computed server-side by a recursive-descent parser (no `eval`, character allow-list, 500-character cap).
- Fields hidden by conditional logic are neither required nor stored.
- Preview needs a login and edit rights; unpublished forms 404 at load.
- Signatures: PNG data-URL prefix, 280 KB cap, magic bytes checked, UUID file name. Logo, cover and element images use the `image` rule (no SVG), 5 MB cap.
- Answers are escaped everywhere they are shown; the only raw output is server-generated QR SVG, repo-authored legal pages and mail templates.
- The owner's notification email contains no answers.

**Integrations**
- `SafeWebhookUrl` at save and `SsrfGuard` at dispatch, http(s) only, private and loopback addresses refused, redirects off; editor-proposed URLs need an approver (but see S-03). Templates strip webhook URLs, the cover path and the password hash.
- Only the AI builder's prompt goes to OpenAI; submission analysis is local heuristics. The key is never logged.

**Operations**
- SQLite tuned: WAL, `busy_timeout` 5000, `synchronous=NORMAL`, `IMMEDIATE` transactions; builder saves are transactional.
- Deploy: manual and confirmed, a concurrency group, CI (tests, Pint, build, manifest) in front, a chmod-600 rollback tarball outside the web root, the site deliberately left down on a failed release with the rollback named, frontend swapped in by rename, `APP_DEBUG` forced false, an external probe of 9 sensitive paths, storage link repair.
- Crontab write under flock, refuses an empty read, verifies and restores on mismatch.
- `/up`, `/up/scheduler` (scheduler and queue heartbeat ages, 15-minute watchdog), token-protected `/guardian/health` (database, cache, scheduler, queue backlog and failures, error rate).
- The backup command, when it runs, uses SQLite's online backup API and keeps 14 copies at 0750.

## 5. Remediation plan

One PR per phase, each merged on green CI with the owner's go-ahead. Deploys:
- one at a time, never overlapping another Dot deploy;
- each preceded by InfoDot `backups.yml` for this app: mode=run, then mode=verify (confirm the key with mode=inventory before the first one).

Phases run in the brief's priority order. EA-1 is urgent: S-01 is exploitable on production today by any signed-in user of any company. Design work in EA-7 goes through the installed design skills inside the Carbon Book direction and ends with the Impeccable check.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Critical: tenant isolation and answer integrity** | Close the cross-tenant read with a regression test for the attack. Close the builder authorisation gap (S-03). Per-action permission on every desk mutation and export (`forms:manage-submissions` for admin and editor), re-authorised on every request, not only at mount. Persist fields in place by `field_key` so ids never change; autosave only when something changed. A `forms:repair-answer-keys` command that re-attaches orphaned answers using `form_versions.fields_snapshot` and field order, with a **dry-run report first**, run on a copy of the production backup before the live run. Tests for every path | S-01, S-03, S-04, S-05, F-01, P-03, T-01 (part) |
| **EA-2 Public submissions and uploads** | Enforce published state, open and close dates and the response limit from fresh state at load and again at submit (atomic limit); show closed / not yet open / full states. Build stored answers from the form's own fields only; length and item caps. Lock client-writable component state. A per-form global ceiling and an optional challenge (Cloudflare Turnstile, owner key). Upload allow-list per field, private disk, authorised and logged download route with `attachment`, nosniff and `CSP: sandbox`; move existing files; `.htaccess` defence on `storage/`. Explicit Livewire temporary-upload rules. Unique submission token. Trusted proxies after checking the host | F-02, F-03, F-04, F-07, F-08, S-02, S-11, S-12, S-16, S-19, S-20, S-21, S-23, S-24, S-27, U-03 |
| **EA-3 Respondents' data (POPIA)** | Record consent (time, wording, version) on each copy. A retention prune that honours `retention_days` and deletes files, plus file deletion when copies, forms, teams or users are deleted. A team tool to find, export and erase one person's data, with an audit log of exports, deletions and decisions. A privacy notice on every public form (team, purpose, recipients, IP and browser, a link to the policy) and an optional per-form notice URL. Minimise IP and user agent (truncate or hash after a short window; opt-in to send to integrations); field filter for integrations. Clear the local draft on lodge and offer "this is a shared device". Formula-safe exports. Draft the privacy policy update for the owner's approval | D-01..D-09, S-06, S-25 |
| **EA-4 Communication and integrations** | With the owner's go-ahead, copy InfoDot's `MAIL_*` through a mail-config workflow as for Dot.Files and Dot.Design, then one controlled test send. Preflight fails on `log` in production or a null sender; a Guardian mail check. Queue backoff and `retry_after` above the timeout. Recipients: form owners and opted-in editors, per-person opt-out, a link to the copy in the desk, timezone. Invitations sent after commit with recovery. Webhook and CRM delivery as a queued job with backoff, a delivery log per copy, HMAC-signed with a timestamp, the SSRF guard gaps closed. A minimal in-app notification list, and an optional respondent receipt | E-01..E-08, S-09, S-10 |
| **EA-5 Security hardening and operations** | Nonce-based enforced CSP (as InfoDot R-19), switchable. Framework and Symfony updates; `composer audit` gating CI; Dependabot. `security.txt` and `SECURITY.md`. Throttle `/auth/ecosystem` and bring its sessions under SSO revocation. Force secure cookies in production. Pin the deploy to the CI-tested `main` SHA and refuse other refs. A consistent pre-migration SQLite backup inside maintenance mode (`VACUUM INTO` + `integrity_check`). Log rotation and a log workflow that reads `laravel.log`. Smoke checks for `/up/scheduler` and a database page. `config:cache` unblocked. Workflow `permissions:` and secret handling | S-07, S-08, S-13, S-14, S-15, S-17, O-01 (deploy half), O-02..O-08 |
| **EA-6 Performance** | Indexes. Fix the analytics N+1. Chunked, queued exports with a download when ready. Searchable answer text (a normalised column) instead of `LIKE` over JSON. AI work on the `ai` queue. Measure load, desk, submit and export on SQLite, including concurrent submits, and record the numbers | P-01, P-02, P-04, P-05, P-06, F-06 |
| **EA-7 UX and accessibility** | Bring the Jetstream team and profile pages into the Carbon Book (and simplify them for SSO-only accounts). Fix the contrast failures at the source tokens. Form name in the public `<title>`; distinct names for repeated buttons; replace layout transitions. Keyboard walk and screen-reader notes for the builder canvas and the complex fields. Wire an axe sweep into CI as a gate. Check embeds (F-05) | U-01, U-02, U-04, A-01..A-04, F-05 |
| **EA-8 Code quality and CI** | PHPStan to zero (or a baseline with a falling count) and gating CI. Split `Builder` (persistence, roles, integrations, AI) into services. Fill the remaining test gaps, including a real `EssentialCronTest`. Reconcile the docs (Laravel 13, SQLite, the cron pause, backups) and remove stale files | Q-01, Q-02, Q-03, T-01 |
| **EA-9 Independent re-score** | Three fresh reviewers who did not do the work, on the merged result. Fix what they find. Write `docs/programme/EA_FINAL_REPORT.md` with the Phase 12 scorecard and the Phase 13 deliverables | all |

## 6. Owner items (not done here)

| Item | Exact action |
| --- | --- |
| EA-1 urgency | Approve EA-1 to start now; S-01 is open on production. After it ships, decide whether the host access logs should be searched for past use of the desk read path and whether a POPIA s22 notification is needed |
| Answer repair | Approve running the EA-1 repair on production after you have seen its dry-run report |
| Mail | Confirm the host `MAIL_*`, or approve copying InfoDot's settings into Dot.Forms' host `.env` (as for Dot.Files and Dot.Design), then approve one test send to an address you name |
| Backups | Decide whether the nightly SQLite backup runs as a recorded exception to the essential-only cron order; add an off-host copy |
| Retention | Decide whether the EA-3 retention prune runs as an exception to the cron order (it deletes respondents' data on the schedule owners set) |
| Challenge | Optional: a Cloudflare Turnstile site key and secret if you want the bot challenge available |
| Privacy policy | Approve the updated wording (EA-3 drafts it) |
| DMARC | Move `_dmarc.infodot.co.za` from `p=none` to `p=quarantine` with a `rua` address once mail is confirmed; tighten SPF from `~all` to `-all` |
| Host settings | Confirm `DOTSSO_ENABLED=true`, `DOTFORMS_UPLOAD_DISK`, and whether a proxy sits in front of the host (`REMOTE_ADDR`) |
| Branch protection | Your call; not changed |
| Screen reader | A manual VoiceOver or NVDA pass by a person |
