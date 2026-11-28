# ADR 0047: Expenses and profit

- **Status:** Accepted
- **Date:** 2026-11-28

## Context

Owners see what their gym takes (the dashboard, insights and the payments report, ADR 0040), but not what it spends. Rent, salaries, electricity and equipment were kept on paper or in a spreadsheet, so nobody could see whether the gym, or a branch, made money.

## Decision

### Who records and sees expenses

- **Owners and accountants** record and see every expense, at any branch or for the whole gym, and the whole gym's profit.
- **Managers** record and see their branches' expenses and profit.
- **Receptionists and trainers** see no expenses and no profit.

### An expense

- **Where it lives.** Expenses are in `Billing`, beside payments, where the gym's money already lives.
- **What it holds:**
  - a category, the amount and the day it was paid (today or earlier, never later);
  - how it was paid (cash, Telebirr, CBE Birr or bank transfer, `PaymentMethod::forTheDesk()`);
  - who was paid, a reference and a note, all optional;
  - an optional receipt.
- **Branch or whole gym.** An expense belongs to one branch, or to the whole gym (rent of a shared building, advertising) when it has no branch. Only owners and accountants record whole-gym expenses, and a manager only at their own branches.
- **Mistakes.** An expense recorded by mistake is voided with a reason, never deleted. It stays listed, marked, and no longer counts.
- **Logged.** Recording and voiding, and starting, changing or stopping a repeating expense, go in the money log (ADR 0046) in the same transaction:
  - an expense dated before today is flagged;
  - a void is always flagged;
  - so is a change to a repeating expense's amount.

### Categories

- **The starting list.** Each gym starts with a built-in list, made when the gym is opened (`GymOpened`) and by the migration for gyms that already existed: rent, salaries, electricity water and internet, equipment, maintenance, cleaning and supplies, marketing, taxes and fees, other.
- **The gym's own.** Built-in categories are kept by key, so they show in the staff member's language. The gym can rename them, add its own and archive any. Archived ones stay on old expenses but can't be chosen. Owners and accountants manage the list.

### Repeating expenses

- **What it is.** A repeating expense records itself every month on a day from 1 to 28, so it falls in every month. It runs from its first day until an optional end, or until it is stopped.
- **The job.** `expenses:record-repeating` runs hourly. From 06:00 gym time, it records each month due once, with a unique index on the repeating expense and the day. A month missed, for instance while the server was down, is caught up at most 2 months back.
- **Who recorded it.** Nobody did by hand, so these expenses name no staff member. The log entry says it was repeating.
- **Changes.** Changing the amount, payee or note changes the months to come only. Stopping keeps what was already recorded.

### Receipts

- **What's accepted.** A photo (JPEG, PNG or WebP) or a PDF, up to 5 MB, recognised by its contents and not its name.
- **Storage.** Receipts are kept on the private photos disk (ADR 0036) under `receipts/{gym}/`. They are shown through a link that works for 10 minutes, only to those who see the expense. A new receipt replaces the old one.

### Profit

- **The sum.** Profit is money taken less what was spent, each by the gym's day it was paid. Money taken is `Payment::moneyTaken()`, as everywhere (ADR 0044): payments less refunds, not voided, money brought in left out. It is cash-based, so a 12-month membership counts in the month it was paid.
- **Whole-gym expenses.** These count only in figures for the whole gym: for an owner or accountant looking at all their branches (`Expense::figuresTakeInTheWholeGym()`). A branch's profit leaves them out, and the panel says so.
- **Where it shows:**
  - "Spent" and "Profit" beside "Taken" on the dashboard;
  - **Profit by month** in Insights, with spending by category, and as a CSV;
  - the **Expenses** report.

  These are for those who see expenses.

### Where

- **The panel.** The Money group has **Expenses** (record with a receipt and a live summary; view; void; totals; filters for every field) and **Repeating expenses** (start, change, stop; the next day each records itself). **Expense categories** are under Gym setup.
- **The staff API:**
  - `expenses`, `expenses/{id}/void` and `expenses/{id}/receipt`;
  - `expense-categories`;
  - `repeating-expenses` and `repeating-expenses/{id}/stop`;
  - `insights/profit` and `reports/insights/profit`.

  What the domain refuses comes back as a `422` on its field.

## Consequences

- **Profit at last.** An owner sees each month what the gym took, spent and kept, and where the money went.
- **Rent and salaries take care of themselves.** Fixed monthly costs are entered once.
- **A branch's profit is not the gym's.** Branch profit is before shared costs, so the branches' profits add up to more than the gym's. The panel says so beside the figures.
- **Cash counts unchanged.** Paying an expense in cash from the drawer doesn't change a cash count (ADR 0046). The count still expects the cash taken, so staff should pay expenses from elsewhere, or note it on the count.

### Deferred

- Cash paid out of the drawer, counted in the cash count.
- Spreading a membership's revenue over its months (accrual), and VAT on expenses.
- Repeating weekly or yearly, and budgets per category.
- Expenses in the platform admin's figures.
