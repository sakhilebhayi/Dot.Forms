# Dot.Forms approval chains: plan

Connected template library, owner decision 6 (2026-12-13): "build them as their own piece of work (several approvers in
order), after the templates." The templates (T1-T7) are done, so this is next. This file is the plan: nothing is built yet.

## 1. What exists today (main a51b949)

- **One stamp per copy.** `Submissions::decide()` sets `decision` (`approved` or `rejected`), `decided_by` and
  `decided_at` on `form_submissions` (migration `2026_10_31_171749`). Anyone who can manage the form's copies can stamp,
  lift the stamp or change it. Each change is written to the audit log (`copy.decided`). The code says plainly that "a
  chain of stages is not built and not claimed".
- **Who manages copies:** the team owner, the team roles that may edit forms, and form roles `owner` or `editor`
  (`Form::canManageSubmissionsBy`). `Form::isApprover` is a narrower check, used for integrations and form roles, not
  for copies.
- **Status is separate from the stamp:** `new`, `in_review`, `actioned`, `closed`, plus who the copy is assigned to.
- **Who hears of a new copy:** the form's creator and its owners and editors, by email and in the app
  (`SubmissionRecipients`, `NewFormSubmissionNotification`). Muted people are skipped.
- **InfoDot card:** `ReportActivityToInfoDot` sends counts (new, in review) and items. An item goes to one person, or to
  "approvers" when nobody is named.
- **Templates that are approvals by nature:** leave application, expense claim, purchase request. Today each gets the
  single stamp only.
- **Elsewhere in the ecosystem:** Dot.Finance has its own approval presets for expense claims and bills, and Dot.HR
  approves leave. A Forms chain is a general tool for any form. It must not copy those two or compete with them (see
  decision 4).

## 2. What a chain is

A form can have an **approval chain**: 1 to 5 steps, in order. Each step has:

- a short label ("Line manager", "Finance");
- **who approves:** one named person, or any one of up to 5 named people. All of them must be members of the form's
  team (decision 1).

When a copy comes in, step 1 is open. Each step can do one of two things:

- **Approve:** the next step opens. When the last step approves, the copy is **approved**.
- **Reject**, with a reason (required): the chain stops and the copy is **rejected** (decision 2).

A form with no chain keeps today's single stamp exactly as it is. Nothing changes for forms already live.

## 3. Rules

- **Order is enforced on the server.** Only the people named on the open step can decide it, and only that step. A
  person who is not on the open step gets a 403, even if they can manage copies.
- **No self-approval.** Someone who sent the copy in while signed in can't approve it at any step (decision 5).
- **One person, one step.** The same person may not decide two steps of the same copy, so a chain can't be cleared by
  one person.
- **The chain is fixed for each copy.** A copy keeps the chain it came in under. Changing the form's chain affects only
  new copies, so nobody's approval moves under them.
- **An approver leaves the team:** their step can't be decided until someone who may edit the form picks a new person
  for that open step. That change is written to the audit log. The page says the step is waiting for an approver.
- **Undo:** the person who decided may undo their own decision only while the next step is still undecided. Undoing a
  rejection reopens the chain at that step. Every decision and every undo is written to the audit log.
- **Status still works:** the chain sets the stamp. `approved` and `rejected` keep their meaning, so the desk, the
  dashboard counts and exports go on working. Status (`new` and the rest) and assignment are unchanged.
- **Tenant isolation:** every query is scoped to the form's team, and every approver must be a member of that team. A
  test covers another team trying to decide.

## 4. What people see

- **In the builder, under Settings:** "Approval". With no steps, copies keep the single stamp. Adding steps makes a
  chain (built in A1: there is no separate "no approval" switch, because the stamp is optional anyway).
  Chain steps are added in order, with a person picker that lists only team members. Steps move up and down with
  buttons, not dragging, so it works on a phone and with a keyboard.
- **On the desk:** each copy shows its chain as a short row of steps ("Line manager ✓ · Finance, waiting"). The open
  step's people see "Approve" and "Reject". Everyone else sees who it waits for.
- **A "Waiting for me" filter** on the desk, plus a count on the dashboard.
- **InfoDot card:** an item for each person with copies waiting at their step (audience `person`), so the digital
  office shows "2 copies wait for your approval".
- **Emails** (mail and in-app, queued, respecting mutes):
  - the open step's people when it opens;
  - the person who sent the copy in, when it is finally approved or rejected, only if the form turns this on and the
    copy has an email address (decision 3).

## 5. Templates

Leave application, expense claim and purchase request suggest a 2-step chain ("Line manager", then "Owner" or
"Finance") when made from the template. The people are left blank, because a template can't know them: the form can't
be published until each step has someone, and the builder says so.

## 6. Phases

| Phase | What | Done when |
|---|---|---|
| A1 | Data: `form_approval_steps` (form, position, label, approver ids) and `submission_approvals` (copy, step snapshot, decision, reason, by, at). Builder editor under Settings. No change on the desk yet. | Tests for the editor, the limits, team-only people and isolation; the chain saves and reloads |
| A2 | Running the chain on the desk: open step, approve, reject with a reason, undo, order enforced, no self-approval, one person per step, the stamp set at the end, audit events | Tests for every rule in section 3, including another team and a viewer |
| A3 | Notifications: open step by email and in the app; the final outcome to the sender when turned on; the InfoDot card items per person | Tests with a fake mailer; the card payload test |
| A4 | Templates: the 2-step suggestion on leave, expense and purchase request; publishing blocked while a step has nobody | Template tests |
| A5 | Local walk at desktop and phone size, with two users and a chain of 2 steps; QA notes; detector on changed views | Walk written up |

Each phase is one PR, merged on green. Deploy as usual: Forms is a manual deploy after CI, never at the same time as
another Dot deploy. There is one migration, in A1, which only adds tables.

## 7. Decisions for the owner

**Decided 2026-12-14:** the owner approved the plan with all five recommendations (named people only; a rejection
ends the chain; the outcome email is off by default and turned on per form; HR and Finance keep their own approvals;
no self-approval and one person per step, always on). A1 started.


1. **Who can be an approver:** named people only (recommended), or also "anyone with a team role", such as admin?
   Named people are clearer, and a role could change who approves without anyone noticing.
2. **A rejection:** ends the chain (recommended), or sends the copy back one step?
3. **Telling the sender the outcome:** off by default, turned on per form (recommended), or always on?
4. **Leave and expense claims:** keep Dot.HR's and Dot.Finance's own approvals as the place for those. The Forms chain
   is for any other form, and the templates only suggest a chain (recommended). Or should a Forms approval also start
   the HR or Finance record? That would be a later piece, through the work contract.
5. **No self-approval and one person per step:** both on, with no switch (recommended)?
