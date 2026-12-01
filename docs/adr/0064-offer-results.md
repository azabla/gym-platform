# ADR 0064: Offer results

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

Gyms can now run offers: shared promo codes (ADR 0030), codes for one member (ADR 0061) and one offer to many members (ADR 0062). The discounts insight (ADR 0060) shows what came off, but not whether an offer worked: how many members took it up, and what money it brought in.

## Decision

### What a row is

- **An offer:** all its codes together.
- **A shared promo code.**
- **"Given to one member":** all codes for one member without an offer, together.

The rows cover offers and codes made in the months chosen (3, 6 or 12), newest first, with all their sales so far.

### The figures

- **Codes given:** for offers and single codes; none for a shared code.
- **Codes used and sales:** for offers, "12 of 120 used (10%)".
- **Discount given:** list price less price.
- **Sold for:** what those sales cost.
- **Taken so far:** the money taken on those sales, net of refunds, voided payments and brought-in money left out. It grows as members pay what they owe.

**Branches.** Sales count at branches as in the Discounts CSV: memberships at the member's home branch, training and passes where they were sold. A manager sees their branches' sales and the codes given to their members.

**Where it's worked out.** `App\Insights\OfferResults` reads codes, the three kinds of sale and their payments in a few grouped queries, outside the domains, as the other figures are.

### Where it shows

- **Insights.** **Offers and codes** (`Insight::OfferResults`, `offer-results`), for the roles that see money, has:
  - a table;
  - a chart of taken against discount given for the eight that took the most;
  - its CSV.
- **Promo codes list.** It gets **Sold for** and **Taken so far** columns, looked up once per page.
- **Staff API.**
  - `GET insights/offer-results` gives `offers`, and `reports/insights/offer-results` its CSV.
  - Promo codes give `sold_for` and `taken`.

## Consequences

- **An owner sees whether a win-back offer paid** for what it gave away.
- **"Taken so far" counts the sales made with the code only,** not what the members spent afterwards.

### Deferred

- Spending by the members who used an offer in the months after.
