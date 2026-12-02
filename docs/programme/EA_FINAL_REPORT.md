# Enterprise readiness audit: final report (Dot.Forms)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **4.8 / 10**, two Critical (S-01 cross-tenant read of answers, F-01 answers detached by every builder save) |
| Independent re-score (EA-9, `d2ea5ed`) | **7.0 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-9 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. The reviewers probed other teams' submissions, builder, AI pages and file route, a viewer's desk actions, a removed
member's open desk, the public submission endpoint (unpublished, replay, honeypot, limits) and webhook SSRF with odd IP forms. They could not break any
of them. They did reproduce three Highs (self-approval of a webhook, a stale tab deleting another editor's fields, a template round trip that lost
data) and two accessibility/UX Highs on the public form, all fixed in EA-9, plus operational items that need the owner.

**Why the target is not reached.**

1. **Backups and retention are paused by default (N-O1, N-O2, N-S4).** `DOT_CRON_ESSENTIAL_ONLY` defaults to true with an empty essential
   list, so the nightly backup, the retention purge, export pruning and the close-expired job do not run unless the host overrides it. Backups
   are plain SQLite copies on the same host; respondent files and exports are in no backup.
2. **Policy wording against the code (N-S2, N-S3, N-S4, N-S5).** The policy promises automatic deletion after 30 days, encrypted backups, and
   that deleting a team or account deletes the response files. The code does not do the last two, and the first depends on the paused job. This is a
   legal wording decision as much as a code one.
3. **Concurrent editing in production has no live signal.** There is no websocket, so there is no "someone else is editing" banner. EA-9 makes the
   save safe (a stale tab is refused), but two people still find out at save time.
4. **Notices (N-E1 to N-E3).** Nothing tells the owner when a webhook is proposed, when delivery fails all retries, or when a form closes or hits its
   response limit, and there is no digest.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #169 | Baseline 4.8, findings register, plan |
| EA-1 critical | #170 | Cross-tenant read closed; builder saves keep field ids so answers stay attached; roles and desk actions authorised |
| EA-2 public submissions | #172 | Open date, close date, response limit and published state enforced at submit; private respondent files; bot limits |
| EA-3 POPIA | #173 | Respondents' data: retention, erasure, export |
| EA-4 communication | #174 | Notices and integrations |
| EA-5 security and operations | #175 | Hardening and deploy safety |
| EA-6 performance | #176 | Indexes, queued exports, searchable text, analytics N+1 |
| EA-7 UX and accessibility | #177 | Carbon Book team pages, contrast, axe gate in CI |
| Deploy fixes | #182, #184 | Remote script moved to a file; CI reuse |
| EA-8 code quality and CI | #185 | PHPStan 50 to 0 and blocking, builder logic moved into services, real essential-cron test, docs reconciled |
| EA-9 independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `d2ea5ed`. The EA-9 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.3** | Security and operations | Tenant isolation, desk roles, signed expiring exports and files, honeypot, timer, replay, in-transaction limits, strong webhook SSRF protection; deducted for the non-two-person approval, erasure leaving files, policy overstating |
| Functional correctness | 15% | **6.8** | Functional | Submit-time enforcement is solid; stale-tab data loss, template round trip, webhook self-approval, duplicate-label payloads |
| UX/UI quality | 15% | **7.6** | UX and code | A real, consistent Carbon Book language with no slop; a failed submit on a paged form hid its own error |
| Accessibility | 10% | **6.8** | UX and code | The repo sweep has zero axe violations on resting states; a selected builder field had a serious nested-interactive violation, and public form errors had no `aria-invalid`, no description link and no focus move |
| Email and notifications | 10% | **6.3** | Functional | One well-built queued notice with a signed mute link; no notice for a proposed webhook, failed delivery or a closed form; no digest |
| Performance and scalability | 10% | **7.0** | Functional | Flat query counts on the main pages, chunked queued exports; forms-book N+1, a 108-query save of a 40-field form, a write per public view |
| Code quality and architecture | 10% | **7.0** | UX and code | PHPStan, Pint and audits clean; `Builder.php` still 1,100 lines; 315 inline styles |
| Infrastructure and operations | 10% | **6.6** | Security and operations | Careful pinned deploy with verified backup; scheduled protection off by default; backups never leave the host |
| **Weighted total** | 100% | **7.0** | | 4.8 at baseline |

## 4. New findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| N-S1, N-F3 | High | The "two-person" webhook approval let the proposer approve it, approved whatever address was pending at click time, and a plain save re-opened a rejected address | **Fixed**: the proposer cannot approve, an approval applies only to the address the approver saw, and a rejected address stays rejected until a different one is proposed. Tests added. **Behaviour change:** a team with one member cannot activate a webhook until a second member approves it |
| N-F1 | High | A tab left open from before another editor's save deleted the fields that editor added (reproduced) | **Fixed**: a builder revision counter; a stale tab's save, publish or revert is refused with a clear message. Migration `builder_revision`. Test added |
| N-F2 | High | A saved template dropped matrix rows, formulas, text-block bodies and media, and carried a past close date, a response limit and a quiz key keyed to the old form's ids | **Fixed**. Test added |
| N-U1 | High | On a paged public form a respondent could skip a required field on page 1 and then be unable to finish: the error sat on a hidden page | **Fixed**: after a failed submit every page opens. Needs the browser sweep to confirm in CI |
| N-A2, N-A3 | High | Public form errors had no `aria-invalid`, no `aria-describedby`, and focus fell to the page body | **Fixed**: errors are tied to their fields and focus moves to the first one. Needs the browser sweep to confirm in CI |
| N-A1 | High | A selected builder field was `role=button` around real buttons (axe: nested-interactive) | **Fixed**: a selected field is a group, an unselected one a button. Needs the browser sweep to confirm in CI |
| N-F4 | Medium | Two fields with the same label overwrote each other in the webhook payload | **Fixed**. Test added |
| N-F6 | Low | A required checkbox left unticked submitted | **Fixed**. Test added |
| N-F7 | Low | A duplicated form inherited the original's view and start counts and version | **Fixed**. Test added |
| N-F9 | Low | A form could be published with no fields or a close date already past | **Fixed**. Test added |
| N-P4 | Medium | Every public view wrote to `forms.updated_at` and reordered the dashboard | **Fixed**: the counters no longer touch `updated_at`. Test added |
| N-S6 | Low | Changing a form's password did not lock sessions that had already unlocked it | **Fixed**. Test added |
| N-S7 | Low | The custom-CSS filter missed CSS escapes and `image-set()`/`src()` | **Fixed**. Test added |
| N-O1, N-O2, N-S4 | High/Med | Backups and retention paused by default; same-host backups; files not backed up | **Owner**: cron scope; InfoDot `backups.yml` for `forms`, the respondent-files folder and an off-host copy |
| N-S2, N-S3, N-S5 | Medium | Erasure and account deletion leave files and exports; "encrypted backups" is not true | **Owner (legal and code)**: change the wording or build file clean-up |
| N-E1 to N-E3 | Medium | No notice for a proposed webhook, failed delivery, a closed form or a reached limit; no digest | Open |
| N-F5 | Medium | A revert re-creates a deleted field with a new id and does not restore integrations; the close job turns a closed form into a 404 | Open |
| N-P1 to N-P3 | Medium | Forms-book N+1, 108-query save, unpruned version snapshots | Open |
| N-U2 to N-U6, N-A4 | Medium/Low | Dark native radios on the light sheet, no undo on removing a field, "Delete selected" live with nothing selected, header-only matrix, consent error copy | Open: design work through the design skills |
| N-C1, N-C2, N-C4 | Medium | `Builder.php` `persist()` still about 280 lines, 315 inline styles, README and wiki stale | Open |
| N-O3 to N-O6, N-S8 to N-S11 | Low | `server-logs.yml` prints logs into Actions, actions pinned by tag, watchdog may be disabled after 60 days, CSP `unsafe-eval`, and the rest in the reviewers' reports | Open |

## 5. Regression check

The one real risk named in the earlier Dot.Design lesson (a fix that holds a SQLite write lock) was checked. The revision claim is one small
indexed UPDATE at the start of a save that already runs in an IMMEDIATE transaction; it adds no wait. The counters now use a single UPDATE without
touching `updated_at`. The full suite (679 tests), PHPStan (zero, no baseline) and Pint pass. The three browser-facing fixes (paged form, error
association, builder role) have no PHPUnit coverage and are exercised by the CI accessibility sweep.

## 6. What the owner needs to do

1. Decide the cron scope (backup, retention, export pruning, close-expired) and run InfoDot `backups.yml` for `forms`, with the respondent-files folder and an off-host copy (N-O1, N-O2).
2. Decide the privacy policy wording against what the code does, or ask for file clean-up on erase and delete (N-S2 to N-S5).
3. Accept that a webhook now needs a second person to approve it, or say how a one-person team should activate one.
4. Decide which events should notify the owner (N-E1, N-E2).
5. Run a screen-reader pass on the public form and the builder, and a phone test of a paged form.
