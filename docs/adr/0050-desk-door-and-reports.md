# ADR 0050: Desk, door and reports

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

The desk, the door and the owner's reports worked, but the everyday jobs took too many steps or weren't there at all:

- **Renewing** was a full sale from a blank form, then a separate payment.
- **A walk-in** for a day needed the whole member form before anything could be sold.
- **Finding a member** meant opening the members list and searching.
- **Receipts** reached a member only in the app.
- **Nobody at the door could see what was happening,** and managers didn't hear when someone was turned away.
- **Owners had no answers** to who took how much, who owes, who stopped coming, or how a branch's day closed.

## Decision

### The desk

- **Renew.** **Renew**, on a member's page and in the members list, does the following in one step:
  - sells the plan of their latest membership again, from the first free day, at the best price they have today (their discount group's, as **Sell** gives it);
  - takes the payment unless the amount is left empty.

  It is the same sale and payment as **Sell** and **Take payment**, so the money log, receipts and messages don't change. It isn't offered when that plan is no longer on sale at the member's home branch.
- **Walk-ins:**
  - **The plans.** Owners mark plans as **Sold to walk-ins** (`plans.sold_to_walk_ins`), such as a day pass.
  - **The sale.** **Walk-in**, on the dashboard and the members list, takes a name and phone and does it all at once: it registers the visitor (or uses the member already registered with that phone), sells the pass for today, takes the payment and checks them in.
- **Desk search:**
  - **By name or phone.** A search box at the top of the dashboard shows matches as a name or phone is typed, the staff member's branches first, and Enter opens the first.
  - **By QR code.** A code from a USB or Bluetooth QR scanner, which types like a keyboard, opens its member after the door's checks (`AccessCredential::memberForCode()`), without letting them in or using the code up.
- **Receipts by SMS:**
  - **Where.** **Send receipt by SMS** on a payment, and a **Text the receipt** tick box when taking one.
  - **The text.** Receipt number, amount, plan and what is still owed, in the member's language, by SMS only (the inbox already has the payment).
  - **The limit.** At most once a minute per payment; `payments.receipt_texted_at` keeps when it last went.

### The door

- **Door screen.** **Front desk > Door screen** shows the latest 12 check-ins at a branch:
  - each with photo, name and **Let in** in green or **Turned away** in red with the reason;
  - today's counts, and about how many are in now.

  It refreshes every 5 seconds, and any staff member sees their own branches.
- **Who's in now:**
  - **The count.** Members let in during the last 90 minutes, counted once each, by branch (`CheckIn::insideNow()`).
  - **Where.** A dashboard stat and `inside_now` in the staff API dashboard.
  - **An estimate.** No check-out is recorded, so it is labelled "about".
- **Turned-away alerts:**
  - **Who hears.** A new staff topic, **Turned away at the door**, reaches the branch's owners and managers with the member's name and the reason. Push is on and SMS off until changed.
  - **Limits.** At most once an hour for the same member. Unknown codes, and scans uploaded later by the staff app, don't alert.

### Reports

All of these are for a branch or all of the staff member's branches, both as a card on Reports and in the staff API.

| Report | What it gives | For | API |
|---|---|---|---|
| Takings by staff | For a period: each staff member's payments taken, refunds given and voids, by method, with the net to account for. Brought-in money is left out. | Owners, managers, accountants | `reports/takings-by-staff` |
| Members who owe | Every member with money still owed, the most owed first, with the oldest unpaid membership and when they last paid. The members list's **Owes money** filter matches it, and the dashboard's **Owed** stat opens that filter. | Owners, managers, accountants | `reports/members-who-owe` |
| Members to win back | Members whose last membership ended 30 to 90 days ago with nothing since, with their last plan, phone and visits in its last month. The members list's **To win back** filter matches it. | Owners, managers | `reports/lapsed-members` |
| Daily closing | One branch's day: money taken by method, refunds, voids, expenses paid, net cash and the cash counts closed, check-ins let in and turned away, new members and memberships sold. It is a page to print (**Reports > Daily closing**) and a CSV, one figure a row. | Owners, managers, accountants | `reports/daily-closing?branch_id=&date=` |

### Throughout

- **Amharic.** The new text is in Amharic, using the glossary's words: money taken is የተሰበሰበ, turned away is ተከልክሏል, lapsed is ያልታደሰ.
- **Support visits.** A support visit (ADR 0048) can look at all of it but sell, text or download nothing.

## Consequences

- **Fewer steps.** Renewing, selling to a walk-in and finding a member each take one step at the desk.
- **The door can be watched.** Managers see a problem at the door as it happens, not at the end of the day.
- **Owners get their answers.** Who took what, who owes, who to call back and how each day closed, without exporting the payments list.
- **SMS costs.** Texted receipts and turned-away SMS (when staff turn them on) cost the gym an SMS each.
- **An estimate only.** "In now" is a guess until check-outs exist.

### Deferred

- Check-out at the door, for an exact count inside.
- A printed receipt, and receipts by email.
- Choosing the hours for turned-away alerts.
- Takings by staff compared with each cash count in one view.
