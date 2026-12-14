# Approval chains: the walk (A5)

Phase A5 of `APPROVAL_CHAINS_PLAN.md`. The walk was run on 2026-12-14 on a local copy with A1 to A4 together, on the
branch that holds A4, which is built on A3. It used a scratch SQLite database, mail written to the log, and a queue
that runs straight away. Screens were checked at 375 x 812 (phone) and 1280 x 800 (desktop).

## People

| Person | Role on the company | In the chain |
|---|---|---|
| Thandi | Owner | Sets the chain; not on it |
| Sipho | Editor | Step 1, Line manager; later removed from the company |
| Lerato | Editor | Step 2, Finance |
| Ayanda | Editor | Step 2, Finance (either of the two may decide) |
| Vusi | Viewer | Named on step 1 in place of Sipho |
| Other Company | Another company | None |

## What was walked

| # | Step | Size | Result |
|---|---|---|---|
| 1 | Template preview of the purchase request | Phone | "Suggests approval in 2 steps: Line manager, then Finance." |
| 2 | Start from it, then Publish at once | Phone | Refused: "Choose who approves each step ... Still without anyone: Line manager and Finance." Both steps read "Nobody yet". |
| 3 | Name Sipho, then Lerato and Ayanda; turn on the outcome email; save | Phone | Saved. The step 2 picker did not offer Sipho. The "choose who approves" hint went. |
| 4 | Add an email question, save, publish | Phone | Published |
| 5 | Three copies sent by the public (Laptop, Office chairs, Printer) | Phone | Each copy took the 2-step chain. The owner got "New copy" and Sipho got "Waiting for your approval: Line manager". No answers in either email. |
| 6 | Sipho's dashboard | Phone | "3 wait for your approval", linking to the desk with "Waiting for me" chosen |
| 7 | Sipho approves the Laptop | Phone | It moves to Finance. Lerato and Ayanda each get "Waiting for your approval: Finance". |
| 8 | Sipho rejects the chairs with no reason | Phone | Refused: "Say why it is rejected, so the person who sent it knows what to change." |
| 9 | He rejects with a reason, undoes, then rejects again with a new reason | Phone | Stamp REJECTED. The later step reads "Not reached". The undo reopened the step. Naledi's email carries the reason. |
| 10 | Lerato's "Waiting for me" | Phone | Only the Laptop. She approves it: stamp APPROVED, and Thabo gets "Approved: Purchase request (FRM-001/1)". |
| 11 | Lerato opens the builder | Phone | The chain is read-only: "Only the form's owner can change who approves". The switch is greyed out. |
| 12 | The owner removes Sipho from the company | Desktop | The Printer row reads "Line manager waits for an approver". The copy explains why and offers a picker. |
| 13 | The owner names Ayanda for step 1 | Desktop | Refused: "Someone you chose is on another step of this copy." |
| 14 | The owner names Vusi | Desktop | "The open step has new approvers." Vusi gets the email. The owner has no Approve button anywhere (not on the chain). |
| 15 | Vusi approves the Printer with the keyboard (Enter) | Desktop | Approved, and it leaves his "Waiting for me". Tab reaches "Undo my decision" with a 2px focus ring. |
| 16 | Other Company opens the desk and the builder | Desktop | 404 on both. No copy, name or step shows. |

Final database state: copy 1 APPROVED by Lerato; copy 2 REJECTED by Sipho, with the second reason; copy 3 at Finance,
step 1 approved by Vusi. The audit log holds, in order: chain saved (with the outcome switch), decided, decided,
undone, decided, decided, reassigned, decided.

## Found and fixed

- **The replace picker offered people who would be refused** (step 13). It now leaves out anyone on or deciding
  another step of the copy, and the sender, and says why. There is a test for it (A5, this PR).
- Earlier walks, already merged in their own phases:
  - "Not reached" after a rejection (A2);
  - "1 waits" and the "Not approved" subject (A3).

## Notes, not changed

- **The outcome email and undo.** Locally the queue runs at once, so step 9 sent Naledi two emails, one for each
  rejection. Live, the email waits 10 minutes and is dropped if the copy no longer has that stamp (A3 tests). So only
  the second one would go.
- **Viewers can be named as approvers** (Vusi). This is consistent: every company role may read copies, and the
  runner checks that. If the owner wants approvers limited to editors and admins, that is a small change.
- **Approval templates have no email question.** The purchase request, expense claim and leave application don't ask
  for an email address. So the outcome email reaches only senders who were signed in, or forms where the owner adds
  an email question (as in step 4).
- **Local only, not from this work:**
  - The builder's "form saved" broadcast fails without a local realtime server. Live it is queued.
  - A console error about `X-CSRF-TOKEN` comes from the realtime client set-up. No JavaScript changed in A1 to A5.
  - "Please wait a moment before submitting" is the existing spam guard, met when a copy was sent within seconds of
    the page loading.
- **The design check** found nothing in the seven changed views. Its one finding in `carbon.css` (line 94) dates from
  R-30.
