# ADR 0072: Repeating invoices, reminders and overdue invoices

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

Member invoices (ADR 0071) left three gaps. A charge that comes back every month, such as a locker, had to be raised by hand each time. A member who owed on an invoice heard about it once, when it was raised, and never again. Staff could filter the Invoices list to overdue ones but saw nothing about them on the dashboard, and had no list to call members from.

## Decision

- **Repeating invoices** (Billing, `RepeatingInvoice`): a member's lines, branch, note and days to pay (0 to 60, 7 by default), repeating on a Shared `Repetition` (ADR 0066): monthly on a day from 1 to 28, or weekly on a weekday, always at 08:00 gym time (`RAISED_AT`), until stopped. The lines and total are kept as JSON; invoices already raised keep their own.
- **Starting, changing, stopping.** `RepeatingInvoice::start()`, `change()` and `stop()`, by the staff who raise invoices at a branch they work at (`RepeatingInvoicePolicy`); accountants see them. Each is in the money log (`repeating_invoice_started`, `_changed`, `_stopped`, with the stop's reason). The log keeps how often and the day, never English words, so `MoneyLogText` writes "every month on day 1" or "every Monday" in the reader's language.
- **Raising.** `invoices:raise-due` runs hourly over active gyms and calls `RepeatingInvoice::raiseDue()`. Each run is claimed by moving `next_run_at` on, so it is raised once, through `Invoice::raise()` with the repeat (`invoices.repeating_invoice_id`), due the days to pay later. A run more than six hours late (the gym was paused) is skipped, never made up. A repeat stops by itself, with the reason, when the member is archived or being erased, or when whoever set it up no longer works at the branch.
- **In the panel**, **Raise invoice** has **Repeat**: this invoice is raised now and the repeat starts tomorrow, so the same day is never raised twice. **Money > Repeating invoices** lists them at the staff member's branches with the next run (filters: status, branch, member), with **Change** and **Stop** (an optional reason). An invoice from a repeat shows **Repeats** and links to it; the Invoices list filters by repeat.
- **Reminders to members.** The hourly running-low job (ADR 0059) also reminds a member of an invoice still owed on: 3 days before it is due (`invoice_due_soon`), on the day (`invoice_due_today`) and 3 days after (`invoice_overdue`), from 09:00, with what is still owed, once each (`sent_pack_reminders.invoice_id`, the CHECK widened). Nothing goes for an invoice paid, cancelled or without a due date, an archived member's, or at a paused gym. Like the invoice, a reminder goes by SMS to a member with no phone signed in to the app, under the payments preference.
- **Overdue for staff.** The dashboard's money has `overdue_invoices` (`count`, and `amount` still owed), at the staff member's branches and not tied to the period, shown as **Overdue invoices** and linking to the overdue filter. The **Overdue invoices** report (panel and `GET reports/overdue-invoices`, for the roles that see money) lists each, the longest overdue first, with the member's phone, days overdue, total and what is still owed.
- **APIs.** Staff: `GET/POST repeating-invoices`, `GET/PATCH repeating-invoices/{id}` and `POST repeating-invoices/{id}/stop`; starting one raises the first invoice now unless `raise_now` is false. Invoices have `repeating` in both APIs.

## Consequences

- **A monthly charge is set up once**, and each month's invoice is numbered, logged, told to the member and paid like any other.
- **Members hear about what they owe** before and after it is due, without staff chasing them, and staff see what is overdue at a glance and have a list to call from.
- **A repeat never changes what was raised.** Changing one affects the next invoices only, and a wrong invoice is cancelled as before (ADR 0071).
- **No catching up.** Runs missed while a gym was paused are skipped, as for repeating offers, so a gym that reopens isn't billed for the paused months by surprise.
- **Prices don't follow the price list.** A repeat keeps the price it was set up with; staff change it when the charge's price changes.
