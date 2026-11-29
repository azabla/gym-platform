# ADR 0049: Member data and cleanup

- **Status:** Accepted
- **Date:** 2026-11-29

## Context

A member may ask a gym for a copy of what it holds about them, or to be forgotten. The platform could do neither. Staff could only archive a member, which keeps every detail, or export the whole gym's reports.

Inbox messages were also kept forever, though they name people and amounts nobody needs after a while. Closing a gym (ADR 0048) already erases a whole gym's people; erasing one member needs the same steps, done once.

## Decision

### A copy of a member's data

- **The file.** `App\Reports\MemberData` writes one ZIP, `{gym}-member-{name}-{date}.zip`, containing:
  - a short README in the member's language;
  - `details.csv`: name, phone, email, gender, birthday, emergency contact, home branch, language, push choices;
  - `memberships.csv`, with freezes and cancellations;
  - `payments.csv`, with refunds and voids;
  - `visits.csv`, let in or turned away;
  - `messages.csv`: their inbox, written in their language;
  - their photo.

  The CSVs are written the way the reports are (`Csv::text()`), with formula-safe cells.
- **Who downloads it:**
  - owners, and managers for members at their branches (`MemberPolicy::downloadData`), from **Download member's data** on the member's page or `GET members/{id}/data` in the staff API;
  - the member themselves from `GET /me/gyms/{gym}/my-data` in the members app, at most 3 an hour.
- **Logged.** Each download is noted in the money log (ADR 0046) as `member_data_copied`, by the staff member or by the member.
- **Support visits can't download.** The ability isn't one a support visit may use (ADR 0048).

### Erasing one member

- **Asking.** **Erase member** on the member's page is for owners only (`MemberPolicy::erase`). It asks why, and for the member's full name typed to confirm. It is refused while the member owes money, which must be settled first.
- **What happens at once** (`Member::requestErasure()`):
  - the member is archived, and `erase_on` is set 30 days on;
  - once the transaction commits, `MemberErasureRequested` makes a listener cancel their running and upcoming memberships, revoke their QR credentials, and tell them by SMS and inbox the day their details go, so a mistake can be caught at the gym.
- **Finding and undoing it.** A member being erased stays reachable: the members list's **Being erased** filter shows them with "Erasing on …", and their page says why. **Undo erasure** (`Member::undoErasure()`) brings them back. Memberships cancelled when it was asked stay cancelled, and a new one is sold at the desk.
- **Erasing.** `members:erase-due` runs daily at 02:45, paused gyms included. On the member's erase date, in their gym's today, it erases:
  - their name, phone, email, birthday, emergency contact and photo;
  - their imported rows and inbox messages;
  - their member account, signed out, when they belong to no other gym and aren't staff anywhere.

  Payments, memberships and visits stay, with no name.
- **The money log is kept.** Its entries don't hold member names: they show the member through the record, which now reads "Erased member". So the log stays as it is, and the trigger isn't changed.
- **One place for the steps.** The steps that forget members and users are in `App\Console\Commands\Concerns\ErasesPeople`, shared with `gyms:erase-closed`. A new table holding a member's personal data must be erased there.

### Clearing old messages

- **The rule.** The nightly `model:prune` now also deletes inbox messages, members' and staff's, 90 days after they were sent (`App\Domains\Notifications\Models\InboxMessage`).
- **Already pruned.** Sign-in codes, password links and finished import rows were already pruned (ADRs 0010, 0019 and 0044).

### Amharic

- **A word for erasing.** Erasing data has its own word, ማጥፋት (button አጥፋ), apart from ሰርዝ, which cancels a membership. A member is never "erased": their data is (የአባሉን መረጃ አጥፋ). ADR 0048's closed-gym messages were changed to match.

## Consequences

- **A gym can answer both requests** in a minute: a copy of a member's data, or forgetting them, with 30 days to catch a mistake.
- **Money records survive an erasure.** The gym's takings and reports don't change when a member is erased; they show "Erased member".
- **Inboxes forget after 90 days.** Members and staff lose messages older than that, including in the apps.

### Deferred

- Erasing on request from the members app, without asking at the gym.
- A copy of a staff member's own data.
- Writing off a debt so a member who owes can be erased.
