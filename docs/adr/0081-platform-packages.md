# ADR 0081: What each platform plan includes

- **Status:** Accepted
- **Date:** 2026-12-26

## Context

A platform plan was a name and prices (ADR 0045). Every gym had everything, so nothing gave a gym a reason to pay for a bigger plan, and a small gym's staff saw menus they never used.

## Decision

- **A plan says which features its gyms have and the most members, branches and staff.** Eleven features can be left out (`Feature`): group classes, personal training, member progress, staff shifts, staff pay, the desk shop, member invoices, online payments, offers and discounts, leads and trials, and insights. Everything else every gym has. Plans from before this have every feature and no limits, so nothing changed for any gym.
- **A gym on its free trial, or not billed, has everything.**
- **A plan with gyms on it can be given more, never less.** To sell a smaller one, retire it and add another. So no gym loses something because an admin edited a plan.
- **Up at once, down later.** A gym has its plan's features and those of the plan each invoice covering today was issued on. Moving up opens the new ones the same minute; moving down keeps the old ones until the time already invoiced ends. Each invoice keeps its plan (`gym_invoices.platform_plan_id`), so no separate record of changes is needed, and changing back and forth stretches nothing. The price still starts with the next invoice.
- **A feature that ends is finished, never cut off.** Nothing is deleted. While the gym has records of it, staff still see it, and what is there is used up, paid, cancelled or handed out; nothing new starts. A feature with no records is hidden.

| Feature | What still works once it ends |
|---|---|
| Classes | Passes and memberships already sold still book, and weekly classes are made until the last of those ends |
| Personal training | Training already sold is booked and marked |
| Progress | Measurements and goals are seen |
| Shifts | Past hours are seen, and whoever is in clocks out. Shifts to come leave the rota, nobody is judged late, and the rota is made again if the feature returns |
| Staff pay | Months up to the last one with it are approved and paid, and payslips read |
| Shop | Past sales are seen and can be voided |
| Invoices | Open ones are paid or cancelled; repeating ones wait |
| Online payments | Links already sent are paid and checked |
| Offers | Codes given work, scheduled offers go out and rewards earned are given; repeating offers wait |
| Leads | Leads are followed up; the sign-up page says to ask at the gym |
| Insights | Nothing: they are hidden |

- **The member limit counts members with a running membership.** At the limit nobody new is registered, walks in, starts a trial or is imported, but anyone already registered can buy and renew. So a gym can go over; it isn't stopped from taking money. An import that wouldn't fit is refused before it starts, saying how many would. Branches and staff count until archived, and an archived one isn't restored at the limit.
- **Where it is decided.** `App\Domains\Organizations\Packages` has the enums and `Packages`, which any domain may ask. `PlatformBilling` answers it (`PackageOfSubscription`), wired in `AppServiceProvider`, as no domain may depend on it. What a gym has of each feature comes from `App\Dashboards\PackageUse`.
- **One list for the panel and the staff API.** `PackageAbilities` says, for each model, which abilities only see, which start something and which finish it, and a `Gate::before` asks it. A test fails for a model or ability that isn't in it. The members app, the sign-up page and the scheduled jobs ask `Packages` where they start something. The API answers `403` with `NOT_IN_PACKAGE` or `PACKAGE_LIMIT`.
- **Staff aren't shown what they can't have; owners are.** Owners have a **Platform plan** page: each feature and until when, how much of each limit is used, the other plans with what they add and lack, and **Ask for this plan**. A gym has one request waiting at a time. Platform admins accept it under **Plan requests**, which opens the gym's plan and terms, or decline it and say why. Moving the gym to that plan by hand accepts it too.
- **Owners are told** by inbox, push and SMS, as for the platform's bill: the plan changed, with what opened and what ends when; a request was declined and why; and three days before a trial ends, once, if the plan lacks something the trial has or allows less than the gym has.

## Consequences

- **A gym that paid for months ahead and moves up has the new features at once but pays the new price only from its next invoice.** Agree on it before accepting.
- **Invoices from before this** are matched to a plan by its name. One whose plan was renamed since has none, so it keeps no features for its gym.
- **A new feature must be added to `Feature`,** by a migration to the plans that should have it, to `PackageAbilities` and to `PackageUse`.
- **Every request that asks about a feature reads the gym's plan and invoices once.**
- **Left out:** giving one gym an extra feature or a higher limit, and a log of what admins changed (the next piece on admin control); owners hiding features they don't use (gym settings); charging the difference partway through a paid period; and a limit on SMS, which aren't counted yet.
