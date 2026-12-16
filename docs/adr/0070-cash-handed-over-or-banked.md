# ADR 0070: Cash handed over or banked

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

A cash count (ADR 0046, 0067, 0068) expects a drawer to hold the branch's float plus the cash a staff member took, less the cash they paid out for expenses. On a long day, staff hand cash to the owner or take it to the bank, and the count, not knowing, showed the drawer short by exactly what left it. ADR 0067 deferred this.

## Decision

- **A `CashHandover`** (Billing) takes cash out of a staff member's drawer at a branch: handed to a named owner, manager or accountant of the gym (not oneself), or banked with the bank's reference and an optional slip (a photo or PDF, kept beside the gym's expense receipts). Either way it goes into no one else's drawer.
- **Who.** Whoever closes a cash count (owners, managers, accountants, receptionists) hands cash over from their own drawer. Owners and accountants see every handover, managers their branches', and everyone those they gave or were given (`CashHandoverPolicy`).
- **The count.** Expected = float + taken − paid out − handed over (`CashCount::breakdownFor()`). A handover comes off the giver's count as soon as it is recorded; closing the count keeps it (`cash_count_id`) and its sum (`handed_over_minor`). The reminder of cash to count takes it off too. More than the drawer holds is allowed, with a warning in the panel, as for expenses.
- **Confirming.** The person handed cash is told (`staff_cash_handed_over`, under a new **Cash** topic) and confirms it, once. Hourly, `cash-handovers:flag-unconfirmed` flags in the money log, once, a handover to a person not confirmed within a day; a paused gym's wait. Banking needs no confirmation.
- **Cancelling.** The giver, an owner or a manager cancels one recorded by mistake, with a reason, until it is confirmed or counted; it then no longer comes off the count, and the money log keeps it flagged. Once counted, a disagreement about it is the owner's to follow up from the log.
- **The money log** records each handover, deposit, confirmation, cancellation and missing confirmation (`cash_handed_over`, `cash_banked`, `cash_handover_confirmed`, `cash_handover_cancelled`, `cash_handover_unconfirmed`).
- **Panel and API.** **Hand over cash** on the cash counts page and **Money > Handovers**, with **Confirm I got it**, **Cancel** and **View slip**; the counts show what was handed over. `GET/POST cash-handovers`, `GET cash-handovers/{id}`, `POST cash-handovers/{id}/confirm|cancel`; `cash-counts/expected` and counts add `handed_over`.

## Consequences

- **Drawers balance through the day**, and every movement of cash out of them is in the log.
- **Cash handed to a person is acknowledged**, and an unacknowledged one surfaces in a day.
