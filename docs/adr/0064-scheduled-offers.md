# ADR 0064: Offers scheduled for later

- **Status:** Accepted
- **Date:** 2026-12-12

## Context

One offer to many members (ADR 0062) is given the moment staff confirm it. Gyms plan offers ahead: a win-back prepared on Thursday to go out on Saturday morning, or the New Year offer lined up in December. ADR 0062 deferred scheduling. Announcements (ADR 0015) already go out at a set time, and an offer for later follows them.

## Decision

### The scheduled offer

- **What is kept.** `ScheduledOffer` (in Memberships, beside `PromoCode`) keeps the offer's name, its terms (discount, last day, what it covers, note), when it goes (`send_at`, in UTC), who scheduled it, and the members chosen (`scheduled_offer_members`, ids only).
- **The members are chosen when it is scheduled,** up to 500, as for an offer given now. When it goes, those archived, being erased or moved to a branch the staff member doesn't work at are skipped (`PromoCode::mayReceive`). Members are never worked out again at sending time; choosing by a saved audience stays deferred.
- **The rules** (`ScheduledOffer::refusalToSchedule`, shared by the panel and the API): at least one member and at most 500, a time in the future, a discount that reads, a last day no earlier than the gym's day it goes, and something covered.
- **Until it goes,** its terms and time can be changed (`edit`) or it can be cancelled (`cancel`). Both are conditional updates, so a change racing the sending loses cleanly. The members can't be changed; staff cancel and schedule again.

### Giving it

- **`offers:give-due`** runs every minute and queues `GiveScheduledOffer` for each due offer, as `announcements:send-due` does.
- **Once.** `give()` claims the offer (sets `sent_at` where it is still due) in the same transaction as `PromoCode::giveToEach()`, so it is given once however often the job runs, and a failure leaves it due.
- **Codes start the gym's day they are given** and are given in the scheduler's name, so the figures, "Gave the most" and the Discounts CSV (ADR 0060, 0062) treat them as any offer.
- **A paused gym's offers wait,** and go out once it is resumed (ADR 0043). If the last day has passed by then, the offer is cancelled rather than handing out dead codes.
- **The staff member who scheduled it is told** how many got a code and how many were skipped (`staff_offer_given`), under a new **Offers** topic they choose push and SMS for.

### In the panel

- **Give a promo code** on the Members list has **Give now**; turned off, it asks for **Give at** (the gym's time zone) and schedules the offer.
- **Gym setup > Scheduled offers** lists offers with their status, when they go, and members chosen or given and skipped; filters for status, date and who scheduled. One still scheduled can be edited or cancelled; its page lists the members chosen.
- **Who.** Owners and managers, as for promo codes; a manager sees and changes only the offers they scheduled (`ScheduledOfferPolicy`, `ScheduledOffer::seenBy`).

### Staff API

- `GET scheduled-offers?status=scheduled|given|cancelled`, `GET scheduled-offers/{id}` (with the members chosen).
- `POST scheduled-offers` takes the fields of `POST promo-code-offers` and `send_at`; with no `ends_on`, codes last 30 days from the day it goes.
- `PATCH scheduled-offers/{id}` changes the fields sent; `POST scheduled-offers/{id}/cancel`.
- Refusals are `422` on their field; an offer already given or cancelled is `422` on `scheduled_offer`.

## Consequences

- **Campaigns can be prepared ahead** and checked by someone else before they go.
- **What staff saw is what goes out:** the members are fixed, and only the rules that protect members (archived, being erased, another branch) are applied again.
- **Members still hear at the moment the codes are made,** so an offer at 03:00 sends SMS at 03:00; staff choose the time.

### Deferred

- Choosing the members by a saved audience, worked out when it goes.
- Repeating offers (every month to those who lapsed that month).
