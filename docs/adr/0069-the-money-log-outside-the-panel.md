# ADR 0069: The money log for accountants, and outside the panel

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

The money log (ADR 0046) records every action that moves a gym's money, and owners and managers read it under Activity in the panel. Accountants, who reconcile the money, couldn't see it, and nobody could take it out of the panel to check against bank statements or hand to an auditor. ADR 0046 deferred "a money-log report as CSV and in the staff API".

## Decision

- **Accountants read the money log**, every branch, as owners do: the Activity list, a record's history on its page, the CSV and the API. Managers still see their branches' records and the gym-wide ones. Receptionists and trainers don't (`ActivityRecordPolicy`, `export` = `viewAny`).
- **One set of words.** Each record's line is written by `App\Reports\MoneyLogText`, which the panel (`ActivityText::of()`), the CSV and the API all use, so the three always say the same thing. Reports may not depend on the panel, so the words moved out of it; the panel keeps only the link to what a record was about (`ActivityText::urlOf()`).
- **CSV.** `MoneyLogReport`: the records of a period, oldest first, at the branches and the gym-wide ones, optionally one staff member's, some actions, or flagged or not. Columns: Done (the gym's time), Branch, Who, What, Line, Flagged, About, About id. From the Activity list (**Download CSV**, with the list's filters; the last 30 days with none), the Reports page (**Money log**), and `GET reports/money-log`.
- **JSON.** `GET money-log`, newest first, 50 a page, filtered by `from`, `to`, `branch_id`, `staff_id`, `action[]` and `flagged`. Each record has `occurred_at`, `branch`, `staff`, `action`, `action_label`, `line`, `flagged`, `subject {type, id}` and `details` as stored (amounts as written, dates as Y-m-d).

## Consequences

- **Accountants reconcile from the log itself**, in the panel or a spreadsheet.
- **A new log action needs its line once**, in `MoneyLogText`, and it shows in the panel, the CSV and the API.
