# ADR 0060: Discount totals on the dashboard and in Insights

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

Gyms give discounts through promo codes (ADR 0030), discount groups (ADR 0032) and discounts typed at the desk (ADR 0007), now on memberships, training and class passes (ADR 0058). The only way to see what they cost was the Discounts CSV, row by row. An owner couldn't see at a glance how much came off this week, or which code was worth running.

## Decision

### What counts

- **Given in discounts.** The list price less the price, for memberships, training and class passes sold below list price, by the gym's day sold.
- **Branches.** Memberships count at the member's home branch, training and passes at the branch where they were sold. This is the same as the Discounts CSV, so the two always agree.
- **The figures are what came off at the sale**, not scaled by how much has been paid.
- **One place works them out.** `App\Dashboards\DiscountsGiven` runs one SQL query across the three tables. It gives:
  - `between()`: the amount, the number of sales, by source (promo code, discount group, typed) and by kind (membership, training, class pass);
  - `byMonth()`: the same for each month;
  - `top()`: the five codes or groups that gave the most.

### Where it shows

- **On the dashboard.** **Money** gets a **Discounts given** stat: the amount, "on N sales, mostly by …", linking to memberships, where the CSV is. It shows only when something was discounted in the period.
- **In Insights.** A new **Discounts by month** (`Insight::Discounts`) has:
  - a chart stacked by source;
  - a table with each month's total, its sales, each source and, as extra columns, each kind;
  - the codes and groups that gave the most over the months shown;
  - its CSV, like the other insights.
- **Who sees it.** The roles that see money (owners, managers for their branches, accountants), as for revenue and the CSV.
- **Staff API.**
  - The dashboard's `money` gains `discounts`: `amount`, `sales`, `by_source`, `by_kind`.
  - `GET insights/discounts` gives `months` and `top`, and `GET reports/insights/discounts` gives the CSV.

## Consequences

- **Owners see what discounts cost** next to what was taken, and which offers bring in sales.
- **Domains are unchanged.** The figures read three domains' tables from `app/Dashboards`, as the rest of the dashboard does.

### Deferred

- Revenue a discount brought in, such as new members from a code.
- Comparing a period with the one before.
