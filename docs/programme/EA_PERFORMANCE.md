# Dot.Forms EA-6: performance, measured

Findings P-01, P-02, P-04, P-05, P-06 and F-06 of `EA_ENTERPRISE_AUDIT.md`. Re-run any time with
`php bin/ea6-measure.php run --copies=10000 --workers=8 --submits=60 --label=now`.

## How it was measured

- Real SQLite file in the production configuration (WAL, `busy_timeout` 5000, `IMMEDIATE` transactions, cache, queue
  and sessions in the same file), PHP 8.5.9, Apple silicon laptop, throw-away database.
- Requests go through the HTTP kernel in the same process (no web-server or network time, no cold boot), so the
  figures compare the code before and after, not a customer's browser. Each is the median (p50) of 10 to 40 runs
  after two warm-ups.
- One "big" form with 10,000 (and again 50,000) copies and 20 small forms. Submits drive the real public
  `PublicView` component; "concurrent" is 8 (or 4) separate PHP processes released at the same instant.
- Before is `origin/main` at 75e707c; after is this branch. Same script, same data.

## Results, 10,000 copies

| Measure | Before | After |
| --- | --- | --- |
| Public form load (p50 / p95) | 2.1 / 2.5 ms, 5 queries | 2.0 / 2.2 ms, 5 queries |
| Desk first page (p50) | 7.7 ms, 11 queries | 7.9 ms, 12 queries (the export panel adds one) |
| Desk search, term with non-ASCII (p50) | 11.1 ms (and missed text with `/` or non-ASCII, F-06) | 10.2 ms (finds it as typed) |
| Analytics page, 21 forms (p50) | **116 ms, 171 queries** | **8.7 ms, 5 queries** |
| One submit, sequential (p50 / p95) | 7.3 / 7.8 ms | 7.0 / 7.5 ms |
| 8 processes, 480 submits at once | 480 ok, 0 failed, p95 49 ms, max 181 ms, 320 submits/s | 480 ok, 0 failed, p95 53 ms, max 131 ms, 335 submits/s |
| Same, while one export runs | 480 ok, 0 failed, p95 46 ms, max 565 ms | 480 ok, 0 failed, p95 57 ms, max 159 ms |
| CSV export: time the web request is held | **3,580 ms**, 103 MB peak | **4 ms** (queued); built in 0.48 s by the job, 34 MB peak |
| XLSX export: time the web request is held | **2,340 ms**, 132 MB peak | **4 ms** (queued); built in 2.4 s by the job, 100 MB peak |

## Results, 50,000 copies

| Measure | Before | After |
| --- | --- | --- |
| Desk search (p50) | 27.4 ms | 19.1 ms |
| Analytics page (p50) | **516 ms**, 171 queries | **15.5 ms**, 5 queries |
| CSV export request | **17.8 s**, 397 MB peak | **4 ms**; job 2.6 s, **34 MB** peak (flat) |
| XLSX export request | **11.5 s**, 462 MB peak | **4 ms**; job 13 s, 282 MB peak |
| 4 processes, 40 submits at once, with an export running | 40 ok, 0 failed, max 54 ms | 40 ok, 0 failed, max 58 ms |

Reading the numbers:

- The public form, desk page and a single submit were already fast; they are unchanged, within noise. The audit's
  "no figure" gap (P-05) is closed: these are the figures.
- The analytics page was the real cost and grew with the number of forms and copies. It is now five queries.
- The old export held the request for 3.6 s at 10,000 copies and 17.8 s at 50,000 (a typical web request limit is
  30 to 60 s, and a typical `memory_limit` of 128 MB was already exceeded at about 12,000 copies). It now returns
  in milliseconds and the file is built on the queue.
- CSV memory stays flat (34 MB) however many copies. XLSX holds every cell in memory (about 6 MB per 1,000 copies),
  so above `DOTFORMS_EXPORT_XLSX_MAX_ROWS` (20,000) the desk offers CSV instead.
- Concurrent submits: no "database is locked", no failure, and an export running beside them does not move the
  submit latency. The export job only reads (one short `SELECT` per 500 copies), never opens a write transaction,
  and the backfill writes one row at a time. A test (`Ea6PerformanceTest`) repeats the concurrent-submit run on
  every CI build.

## What changed

| ID | Change |
| --- | --- |
| P-04 | Migration `2026_12_02_000001`: indexes on `form_fields (form_id, order)`, `forms.team_id`, `forms.user_id`, `form_submissions.submitted_at / assigned_to / user_id / decided_by`, `form_user_roles.user_id`, `ai_suggestions.form_id`. Idempotent, additive, no row rewritten. (`form_submissions (form_id, submitted_at)` already existed from EA-3.) |
| P-01 | Analytics: one aggregate for the average, one grouped query for the seven days. 171 queries became 5, whatever the number of forms. A query-budget test fails if it grows with forms. |
| P-02 | Export is a queued job (`BuildSubmissionsExportJob`, 85 s timeout inside the cron worker's 90 s). CSV is streamed from chunked reads of a snapshot; XLSX reads in chunks. Tracked in `form_exports`. The desk lists the person's exports with a signed link (15 minutes) to a route that checks: signature, signed in, company membership, may still read this form's copies, owner of the export, not expired. The file lives on the private disk for 24 hours and is pruned hourly (`forms:prune-exports`) and on the next request. Formula-injection protection (`safeCell`) is unchanged; requests and downloads are audited. At most three waiting per person per form. |
| F-06 | `form_submissions.search_text`: normalised, flat, lower-case answers, written by the model on every save. The desk and People search match it (no JSON escapes, keys or wildcards). Migration `2026_12_02_000002` backfills in one-row writes; `php artisan forms:backfill-search-text` re-runs it. A copy still without text is found the old way, so a deploy never hides a copy. |
| P-06 | With a provider key set, AI drafts and summaries are dispatched on the `ai` queue and the page polls for the result (cache, 10 minutes, bound to the asking user). Without a key the draft is instant and runs inline. |

## Notes for the owner

- The cron worker runs `queue:work --queue=notifications,ai,default`, so the `ai` queue **is** drained, and exports go
  on `default`, also drained. With the one-minute cron a queued export or AI draft appears within about a minute.
  Nothing in cron or workflows was changed.
- Fixed on the way: the AI builder and AI summary read the result of `dispatchSync()`, which returns an exit code,
  so the inline draft came back empty. They now call the job's handler.
- Left alone: the autosave rewrite (P-03, EA-6 row does not list it); the People JSON export still builds in memory
  (a per-person search, small by nature).
