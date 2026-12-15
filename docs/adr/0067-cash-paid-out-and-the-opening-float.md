# ADR 0067: Cash paid out of the drawer, and the opening float

- **Status:** Accepted
- **Date:** 2026-12-15

## Context

A cash count (ADR 0046) expects the cash a staff member took at a branch since their last count. Two ordinary things made honest drawers look wrong. Staff pay for cleaning supplies or a small repair from the drawer and record a cash expense (ADR 0047), but the count didn't know, so the drawer showed short. And the change a drawer starts the day with showed as cash over. ADR 0046 and 0047 deferred both.

## Decision

### The opening float

- **Each branch has an opening float** (`branches.cash_float`, 0 by default), the change its drawer starts with. Owners set it on the branch form or with `cash_float` on `PATCH branches/{id}`; each change is in the money log (`cash_float_set`).
- **A float of 0 keeps counts as they were.**

### Cash paid out of the drawer

- **A cash expense at a branch can be "paid from the drawer"** (`expenses.from_drawer`). It then comes off the drawer of the staff member who recorded it, at that branch. Only cash at a branch can; anything else is refused on `from_drawer`.
- **Only what is marked comes off.** In the panel the mark is on by default for cash at a branch; in the API `from_drawer` defaults to true for cash with a `branch_id`. An owner who paid from their own pocket turns it off, and the expense stays out of every count.
- **Who.** Those who record expenses (ADR 0047): owners, accountants and managers. Receptionists don't record expenses, so nothing comes off their drawers.
- **More than the drawer holds is allowed.** The panel says what the drawer should hold now and warns when the expense is more; the count then shows short, with a note, as any other.

### The count

- **Expected = the branch's float + cash taken (payments less refunds) − cash paid out**, since the staff member's last count there (`CashCount::breakdownFor()`).
- **Closing a count keeps its drawer expenses** (`expenses.cash_count_id`), as it keeps its payments, and keeps the float and paid out it used (`float_minor`, `paid_out_minor`), so a count's sums stand if the float changes later.
- **Voiding.** A drawer expense voided before its count drops out; one voided after stays with its count, as payments do.
- **A drawer that only paid out** can be counted; one with nothing taken or paid out can't.
- **The reminder of cash to count** takes payouts off.

### Panel and API

- **Panel.** Record expense has **Paid from the drawer** with what the drawer should hold; Expenses list and filter what came from the drawer; Close my cash explains float, taken and paid out; the counts list shows them.
- **API.** `POST expenses` takes `from_drawer`; expenses show it. `cash-counts/expected` adds `float`, `taken` and `paid_out` beside `expected`; counts show `float` and `paid_out`. Existing fields are unchanged.

## Consequences

- **Drawers balance** when staff pay small things from them and the float stays in.
- **An owner's float change** applies to counts from then on; closed counts keep theirs.

### Deferred

- Receptionists paying from the drawer (they would need to record expenses).
- Cash handed to the owner during the day, and banking the takings.
