# ADR 0078: Changing plans

- **Status:** Accepted
- **Date:** 2026-12-24

## Context

A member on Monthly who wants 3 Months halfway through had no good way to get it. Staff could sell 3 Months to start after Monthly ends, or cancel Monthly, refund it by hand and sell again, working out the difference on paper. Refunding and taking the same money again also counted it twice in the day's takings, and nothing tied the two memberships together.

## Decision

- **The new plan starts today, for its full length,** at today's price, by a promo code, the member's discount group or a typed discount, as in any sale (ADR 0058). The old one ends yesterday.
  - One with no day before the change (sold today, or still to come) is cancelled instead, and a plan still to come is replaced on the day it would have started.
  - The day of the change belongs wholly to the new plan: a visit already made that day counts on the new plan, not on the old one.
  - Memberships queued after the old one move to follow the new one, with their freezes. A freeze going on ends.
- **What wasn't used comes off** (`UnusedPart`). It is the share of the days left, or on a visit pack the smaller of the shares of days and of visits left, of the price the member was charged. Frozen days count as neither used nor left. It is rounded down to a whole birr, except when nothing was used, which is worth the whole price.
  - The old membership then owes only the part used: `Membership::charged()` is its price less `unused_minor`.
  - **The credit** is what they paid less that. As much of it as the new plan costs moves to the new plan; anything more is left to give back. Someone who paid less than they used gets no credit, and still owes the difference on the old plan.
- **Moved money is never money taken.** It is recorded as two payments with the method "Moved between plans" (`plan_change`): a refund on the old membership and a payment on the new one. Balances count them; takings, revenue, cash counts and the money reports don't, as the money was counted on the day it came in (ADR 0044). They can't be recorded by hand or voided, and neither can a payment some of which has moved.
- **The desk makes the change; money going back needs an owner or manager.** Owners, managers and receptionists can change a plan. One that leaves money to give back is refused for a receptionist, as cancelling is (ADR 0006). The refund itself is an ordinary one on the old membership, up to what is left to give back.
- **Everything changes together,** in one transaction (`PlanChange::make()`): the memberships, the moved money, an open payment link and parts agreed on the old plan, which end, and one line in the money log, flagged when money goes back or the new plan costs less. `PlanChange::quote()` works out the same figures first, so what the desk confirms is what is made.
- **Booked classes follow the new plan.** A place it includes is kept. One it doesn't is kept with a class pass that covers it, and otherwise cancelled and offered to the waiting list. The desk sees which before confirming.
- **The member is told** the new plan and its dates, what came off, what is left to pay or will be given back, and how many places were cancelled: by push, or SMS without the app.
- **It counts as the same member staying.** A changed membership isn't in the renewals to win or the packs that ended. A friend whose first plan was changed still earns the reward once the new one is paid in full (ADR 0076).
- **Where.** **Change plan** is on a membership's page and the member's page, and can take what is left to pay, or agree to pay it in parts, at once. The Memberships list has a **Change of plan** filter, and its CSV what each was changed to. The staff API has `memberships/{id}/plan-change`: `GET` for what it comes to, `POST` to make it. In both apps a membership names the one it was changed to or from.

## Consequences

- **The desk changes a plan in one step,** with the same sum every time, and the member can be told it before agreeing.
- **Both memberships stay as they were sold,** each with its own price, payments and receipts, tied together by `changed_to_id`. Discount and revenue figures need no special case.
- **There is no undo.** A change made by mistake is put right by changing again the same day: nothing of the new plan is used, so all its money moves on.
- **The credit isn't kept for later.** It comes off the new plan, or is given back.
- **Left out:** changing plan in the members app, which can follow once the desk has used this for a while; a change from a later date; and moving training packs or class passes.
