# ADR 0062: One offer to many members

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

Codes for one member (ADR 0061) are given one at a time from the member's page. A gym winning back everyone who lapsed last month would have to open each member in turn. The Members list already finds such groups (**To win back**, a branch, **Expired, nothing since**), so what was missing was giving them all the same offer at once. A personal code each still matters: shared codes spread.

## Decision

### The offer

- **The name.** `promo_codes.offer` is an optional name, such as "Win back December", that codes given together share.
- **Giving to many.** `PromoCode::giveToEach(members, offer, terms…)` gives each member their own code with `giveTo()`, so each is told theirs.
  - **The limit.** At most 500 members at once (`MOST_MEMBERS_AT_ONCE`).
  - **Who is skipped.** Members who are archived or being erased, and members at branches the staff member doesn't work at, are skipped (`mayReceive`). It returns the codes given and how many were skipped.
- **One member.** A single code may carry an offer name too.

### In the panel

- **The bulk action.** The Members list has **Give a promo code** for the members ticked. Staff filter first, such as **To win back**, then tick or select all. The form is the member page's, with the offer's name required.
- **Before confirming,** the modal says how many get a code, how many will hear by SMS because they have no app, and how many are skipped.
- **Who can use it.** Owners and managers, as for promo codes.
- **The Promo codes list** has an **Offer** column and filter.

### In the figures

- **"Gave the most"** (ADR 0060) counts an offer's codes as one row under its name, as source `offer`, so 120 gift codes don't fill the top five.
- **The Discounts CSV** shows a code with its offer, such as `GIFT-7K2QXM (Win back December)`.

### Staff API

- `POST promo-code-offers` takes `member_ids` (up to 500), `offer` and the same terms as `POST members/{member}/promo-codes`. It answers `201` with `given`, `skipped` and the codes.
- Promo codes give `offer`, the list filters with `?offer=`, and a single code takes an optional `offer`.

## Consequences

- **A win-back campaign takes a minute:** filter, select all, give. Each member gets a code nobody else can use.
- **SMS costs are visible** before sending.

### Deferred

- Scheduling an offer for later.
- Choosing the members by a saved audience, as announcements do.
