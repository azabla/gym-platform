# ADR 0065: Saved audiences

- **Status:** Accepted
- **Date:** 2026-12-12

## Context

A scheduled offer (ADR 0064) goes to the members ticked when it was scheduled, so a Saturday win-back prepared on Thursday misses whoever lapsed in between. Announcements (ADR 0015) choose only a branch and "recently expired". The Members list already finds the right groups with its filters (To win back, a branch, Expired nothing since, Owes money); what was missing was keeping those filters and using them later. ADR 0062 and 0064 deferred this.

## Decision

### An audience

- **What it is.** `Audience` (in Members) is a name and the Members list's filters as rules (`AudienceRules`): home branch, membership today, discount group, gender, registered from/to, owes money, to win back, missed classes. Being erased is never a rule. At least one rule.
- **Its members are worked out each time it is used,** never stored, by `App\Audiences\AudienceMembers`, always at the staff member's branches. The rules draw on Memberships, Billing and Classes, so the resolver lives outside the domains, like the reports; an architecture rule keeps it free of the HTTP layer and the panel.
- **One source of truth.** The Members list's filters call the resolver's pieces, so what the list shows and what a saved audience holds can't drift.
- **Who.** Owners and managers save audiences and use any of the gym's; owners change and archive any, managers their own (`AudiencePolicy`). Archiving is a soft delete: an archived audience can't be chosen, while what was set to go to it still goes.

### Using one

- **Scheduled offers.** An offer goes to members chosen or to an audience (`ScheduledOffer::scheduleFor`). When it is due, `GiveScheduledOffer` works out the audience's members for the scheduler and passes them to `give()`, as Memberships can't call `App\Audiences`. `mayReceive()` still skips members as before.
- **Over 500.** An audience over 500 members now is refused. One past 500 when the offer is due isn't given: the offer is marked **Not given: too many** with the count (`not_given_at`), and whoever scheduled it is told (`staff_offer_not_given`, Offers topic). Nobody gets half a campaign.
- **Announcements.** An announcement goes to a branch (and optionally the recently expired), the whole gym, or an audience (`announcements.audience_id`, never with a branch). `SendAnnouncement` sends to the audience's members at the poster's branches when it goes, so a manager limited to some branches may use any audience.

### In the panel

- **Save as audience** on the Members list keeps the filters set, saying first how many members they hold now.
- **Gym setup > Audiences** lists them with the rules in words and how many members each holds now (counted once per page), opens one in the Members list with its filters, changes and archives.
- **Scheduled offers** has **Schedule for an audience**; the announcement form has **To a saved audience**.

### Staff API

- `GET/POST audiences`, `GET/PATCH audiences/{id}` (with the first 50 members), `POST audiences/{id}/archive|restore`; `rules` take the filter keys above.
- `POST scheduled-offers` takes `audience_id` instead of `member_ids`; the resource has `audience`, `not_given_at` and `not_given_count`, and `status` may be `not_given`.
- Announcements take `audience_id` instead of `branch_id`, and show `audience`.

## Consequences

- **Campaigns follow the members:** an offer or announcement reaches whoever is in the audience when it goes.
- **What an offer reaches can grow** between scheduling and giving; the 500 limit protects SMS costs, at the price of an offer not given when an audience grows too far.
- **Counts cost a query per audience,** so lists count only the page shown.

### Deferred

- Repeating offers and announcements to an audience (every month to who lapsed that month).
- Audiences in the members app or for other features (reports, exports).
