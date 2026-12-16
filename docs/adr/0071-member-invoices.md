# ADR 0071: Member invoices

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

A payment paid for a membership, a training pack or a class pass (ADR 0008, 0052, 0057). Gyms also charge members for other things: a locker for a month, a towel, a lost key, a broken mirror. They had nowhere to record that money, so it went unrecorded or was squeezed into a membership's price. ADR 0008 always meant an invoice to cover "money owed for anything else", with payments pointing at it.

## Decision

- **A price list.** Owners keep **Charges** (Billing, `Charge`): a name and a price, archived rather than deleted. Each price set is logged as a money change (`charge_priced`). Everyone who raises invoices or takes their payments reads it (`GET charges`).
- **An invoice** (Billing, `Invoice` with `InvoiceLine`s) is for one member, raised at a branch: one to 20 lines, each a description, a quantity (1 to 99) and a price each, picked from the price list (its `charge_id` kept) or typed. The total is the sum of the lines, fixed when raised. It has a number per gym (`INV-1`, `INV-2`, …, from `invoice_counters`, as receipts are numbered), the gym's today as its day, an optional due date (not before today) and an optional note.
- **Raising.** `Invoice::raise()`, by owners, managers and receptionists at a branch they work at (`InvoicePolicy`). It is logged (`invoice_raised`) and announces `InvoiceRaised`; the member is told by push, or by SMS when no phone has the app (`invoice_raised`, under the payments preference).
- **Paying.** A payment now pays for one of four things (`payments.invoice_id`; the CHECK widened). `Payment::receive()`, `refund()`, `balanceOf()`, `balancesOfInvoices()`, `paidFor()` and `paidForName()` ("Invoice INV-7") take an `Invoice`, so receipts, the Payments report, Takings, Daily closing (invoices raised and taken), the dashboard (`invoices_net`, **Taken on invoices**) and revenue by plan include it. What is owed is the total less payments plus refunds; `balancesDueOf()` adds it, so a member's balance, Members who owe and the **Owes money** filter count invoices. Accountants take payments on invoices as on anything else.
- **Where it stands** is worked out, never stored (`InvoiceStatus`): open, part paid, paid or cancelled; overdue when something is owed after the due date. Lists filter on it in SQL (`withStatus()`, `overdueOn()`).
- **Cancelling.** Owners and managers cancel an invoice raised by mistake, with a reason, only while nothing counted is paid on it: a payment taken by mistake is voided first. It is logged and flagged (`invoice_cancelled`). Its open payment link is cancelled with it; if the member still pays it on Chapa's page, the link needs a refund. So an invoice gets no refunds in practice; `refund()` takes one for a cancelled invoice only, as for passes.
- **Payment links.** `payment_links.invoice_id` pays what is owed on an invoice, at most one open link each. Staff create and text one from the invoice; the member opens one in the app. It is not a purchase: it doesn't count against the member's one open purchase (`purchases()`), as paying what is owed on a pass doesn't.
- **Panel.** **Gym setup > Charges**; **Raise invoice** on a member's page (lines from the list or typed, a running total, due date and note); **Money > Invoices**, with status, overdue, member, branch, raiser and date filters, and an invoice's page showing its lines and payments, with **Take payment**, **Create payment link**, **Send by SMS** and **Cancel invoice**.
- **APIs.** Staff: `GET/POST invoices`, `GET invoices/{id}`, `POST invoices/{id}/cancel`, `/payments` and `/payment-link`. Members: `GET /me/gyms/{gym}/invoices`, `GET .../{id}` and `POST .../{id}/payment-link`.
- **People's data.** Erasing a member clears their invoices' notes and keeps the invoices with no name; a member's data download has `invoices.csv`.

## Consequences

- **Money for anything else is recorded and collected** like the rest, with numbers, receipts, links and the money log.
- **What a member owes includes invoices** everywhere balances are shown.
- **An invoice can't be edited.** A mistake is cancelled (payments voided first) and raised again, so the log tells the whole story.
- **No tax lines, discounts or recurring invoices.** A charge repeated monthly, such as a locker, is raised each month; a promo code or group price doesn't apply to invoices.
