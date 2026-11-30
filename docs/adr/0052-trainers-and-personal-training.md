# ADR 0052: Trainers and personal training

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

Trainer was a staff role with nothing to do. In Ethiopian gyms trainers earn mostly from personal training: a member buys a number of sessions with a trainer, and the trainer is paid a share. Gyms tracked this on paper, so they didn't know what was owed, what was used, or what to pay trainers.

## Decision

### A new domain, Training

`App\Domains\Training` holds personal training. It depends on Members, Organizations and Activity, never on Memberships, Billing or Attendance. Billing depends on Training, as it already does on Memberships, to take payments for it. The ArchitectureTest enforces both.

### Packages and packs

- **A training package** (`TrainingPackage`) is what the gym sells: a name, a number of sessions (up to 200), the days they must be used in (up to 366), a price, and the branches it is sold at.
  - It is managed like a plan, by owners and managers, under **Personal training > Training packages**.
  - Its price is in the money log.
- **A training pack** (`TrainingPack`) is a package sold to a member, with a trainer, at a branch, from a first day. It keeps the package's sessions and price as sold.
  - The desk sells it with **Sell training** on the member's page. It warns when the member has no valid membership, but still sells.
  - The trainer must have the Trainer role and work at the branch; the first day is today or later.
  - Sessions not used by the last day are lost.
- **Its status** is worked out, never stored: upcoming, active, used up, expired or cancelled.
- **Cancelling** is for owners and managers, logged and flagged. Nothing more is owed and no more sessions are booked.

### Money: one payments table

- **Paying for either.** A payment now pays for a membership or a training pack, exactly one (a check constraint).
- **Naming the member.** It also names the member who paid (`payments.member_id`, filled in from memberships for payments already taken).
- **What this keeps working.** Receipts, takings, cash counts, refunds, voids, balances, "money taken", the money log and receipt texts work the same for training:
  - `Payment::receive()`, `refund()` and `balanceOf()` take either;
  - the desk's **Take payment** and **Refund** work on a pack's page.
- **Why one table.** A second payments table would have needed every report and total to join two tables.
- **Balances.** What a member owes (`balancesDueOf()`) includes their training. Payment links stay for memberships only.

### Sessions

- **Booking.** A session (`TrainingSession`) is booked with the pack's trainer, at a day and time in the gym's time zone, and stored in UTC. It lasts 30, 45, 60, 90 or 120 minutes, and has an optional note for the trainer.
- **Refusals:**
  - training that is cancelled, ended or used up;
  - nothing left to book;
  - a day outside the pack's days;
  - a length not offered;
  - a time the trainer already has a session;
  - a time already passed, when the member asks.
- **Marking.** Once a session starts it is marked **done** or **no-show**, and both use one up. A cancelled one goes back.
- **Who runs sessions.** Owners, managers and receptionists book, mark and cancel any session; a trainer those of the training they give.
- **Staff limits.** Staff limited to some branches see only the training sold at theirs, enforced by the policies and the `seenBy()` scopes.
- **Trainers see** **My clients** and **My sessions**, never a price or balance.
- **The Sessions list** offers today's, tomorrow's, the next 7 days', those still to mark, and those asked for in the app (counted on the menu).

### Trainer pay

- **The rate.** Each trainer has one pay a session (`TrainerRate`): a percentage of the training's price shared over its sessions (40% of a 6,000 ETB, 10-session package is 240 ETB), or a fixed amount.
  - Owners and managers set it, and it is in the money log.
- **Fixed when marked.** What a session earned is fixed on it when it is marked, so a new rate changes only later sessions. A trainer with no rate earns nothing until one is set.
- **Trainer pay** (owners, managers at their branches, and accountants):
  - shows each trainer's sessions completed and missed and their earnings for a month;
  - **Record pay** records it as an expense, Salaries by default (ADR 0047), so profit counts it;
  - it downloads as CSV, here and under Reports.
- **Trainers** see their own on **My earnings**.

### The members app

- **What members see:** their training (package, trainer, sessions used, booked and left, days, what is owed) and each pack's sessions.
- **Asking for a session.** A member asks for a time; it waits as `requested`, holding a session, and the trainer is told. The trainer, or the desk, confirms or declines it, and the member is told either way.
- **Cancelling.** A member cancels a session they asked for at any time, and a booked one up to 12 hours before; the trainer is told. Later, they call the gym, and staff may cancel or mark it a no-show.
- **Other messages.** Members hear when staff book a session for them or cancel one, and about two hours before a booked session (`training:remind-sessions`, every 15 minutes).
- **Topics.** Messages come under a new member topic, `training`, and a new staff topic, `training`. A paused gym sends none of them.

### Elsewhere

- The dashboard counts training sold, sessions given and what was taken for training, for gyms that sell it.
- The daily closing adds training sold and taken, and the payments report names the plan or training.
- The staff API covers all of it, as the panel does (see `docs/api/members-app.md`).
- Notes on sessions are erased with the member (ADR 0049).

## Consequences

- **What gyms know now.** They see what members owe for training, what is left to use, and what each trainer earned, from the same money records as memberships.
- **More places to check.** A payment may have no membership. Code reading a payment's plan uses `paidFor()` or `paidForName()`.
- **Busy trainers.** A trainer's time is held by sessions asked for, not just booked ones, so two members can't ask for the same hour.

### Deferred

- Buying training in the members app with Chapa.
- Group classes on a timetable.
- A trainer's working hours, to offer free times in the app.
- Discounts and promo codes on training.
