# ADR 0068: Receptionists pay from their own drawer

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

Cash paid out of the drawer (ADR 0067) comes off the cash count of whoever recorded the expense. Only owners, accountants and managers recorded expenses (ADR 0047), so the receptionists who hold most of a gym's cash still showed short when they paid for water or detergent from the drawer. ADR 0067 deferred this.

## Decision

- **A receptionist records only cash paid from their own drawer**, at a branch they work at, on the gym's today: any category, an amount, the payee, a note and a receipt photo. Anything else is refused by `Expense::record()`, on `from_drawer` (not cash, or not from the drawer), `paid_on` (not today), or `branch_id` (the whole gym or another branch).
- **They see only the drawer expenses they recorded** (`Expense::seenBy()`), and no other expense, repeating expense, report or profit (`ExpensePolicy::export` is unchanged). They may list expense categories to choose one (`ExpenseCategoryPolicy::choose`), but not manage them.
- **They void one of theirs until it is counted**, with a reason in the money log. Once in a closed count, only owners and managers void it (`ExpenseRefused::alreadyCounted`, a 422 on `expense`), and it stays with its count (ADR 0067).
- **No separate check.** The cash count shows float, taken and paid out, owners and managers check counts (ADR 0046), and the money log lists each payout.
- **Panel.** For a receptionist, Record expense asks what, how much, where and to whom; cash, today and the drawer are fixed whatever the form holds. **API.** `POST expenses`, `GET expenses` (theirs) and `GET expense-categories`.

## Consequences

- **Receptionists' drawers balance** when they pay small things from them.
- **Owners see every payout** in the money log and on each count, without a step of approval at the desk.
