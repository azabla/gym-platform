# ADR 0083: Admin control: extras for one gym, two kinds of admin, a log and figures

- **Status:** Accepted
- **Date:** 2026-12-30

## Context

A platform admin could move a gym between plans (ADR 0081), but not give one gym a single feature or a little more room. Admins were made with a command on the server, and each of them could do everything, with nothing recording what they did. The platform's name, TIN and bank accounts were in the server's settings. The dashboard had four figures, and nobody could see from the panel whether messages, jobs and the nightly backup were working.

## Decision

- **An extra is something one gym gets on top of its plan:** a feature the plan lacks, or so many more members, branches or staff. It lasts until a day or has no end, is free or has a price a month, and has a reason only admins read.
  - It opens at once. When it ends, what is open is finished and nothing is deleted, as when a plan loses a feature.
  - The gym must be billed, since one that isn't has everything. A feature its plan includes, or has as an extra already, is refused; room for more adds up.
  - The owners are told when it is given, three days before it ends, and when it is ended early. They see it on Platform plan and can switch the feature off (ADR 0082).
- **An extra with a price is a line of its own on the invoice,** VAT included, for each month of the invoice that starts while it runs.
  - The discount for paying several months at once is the plan's only.
  - It isn't charged while the plan includes the same thing.
  - One given in the middle of a period is free until the next, so nothing is charged for part of a month.
  - Ended early, it lasts to the end of the months it was invoiced for, so nothing is given back.
- **Two kinds of admin.** Full admins do everything. Support admins see gyms, how they use the platform and the system's health, open support visits and resend an owner's invite. Prices, income, plans, invoices, extras, admins and the log are for full admins. Every admin there was became a full one.
- **Admins are added, changed and removed in the panel,** and each time the admin doing it enters their own authenticator code. Nobody can change or remove themselves, so a full admin always remains. The server command stays for the first one and for emergencies.
- **Everything an admin does is logged,** in the same transaction, with what it was before. The database refuses to change or delete a line. It names gyms and admins, never a member.
- **The platform's details are kept in the panel.** The server's settings are used until they are first saved. An invoice keeps the name, TIN, address and phone it was issued with, and always shows today's accounts to pay into.
- **Figures.** Full admins see what was collected in each of 12 months, what a month is expected to bring by plan and from extras, and gyms opened, beginning to pay after a trial, paused and closed. Every admin sees **Use**: each gym's members, check-ins against the 30 days before, last activity, the gyms gone quiet (nobody let in for 14 days) and those at 80% of a limit or more. Counts only.
- **Health,** for every admin: failed and waiting jobs, SMS sent and failed by day, and every scheduled job with its last run and whether it is late, the backup included. A failed job shows its kind and the kind of error, never its words, which can hold a member's phone or name.
- **Where it is.** `GymExtra` and `GymInvoiceExtra` are in PlatformBilling; `PackageOfSubscription` adds extras to what the plan gives, so `Packages`, the panel, the APIs and the jobs follow. `PlatformLog` is in Activity, `PlatformAdmins` in Organizations. The figures are in `App\Dashboards`: `PlatformIncome`, `GymsByMonth`, `GymsUse` and `SystemHealth`.

## Consequences

- **Something new in the admin panel is a full admin's until it is said otherwise.** `KindsOfAdminTest` lists what support admins may open, and fails on anything else they can.
- **A new thing admins do must log itself:** a case of `PlatformAction`, and a line in `PlatformLogText`.
- **What a gym may use is still asked of `Packages`,** never of `GymExtra`.
- **A new scheduled job shows on Health by itself.** It must return a failure when it fails, or it looks well.
- **Health is on the server it watches.** When the whole server is down nobody sees it, and it alerts nobody.
- **The apps don't change:** `GET settings` already says what a gym has.
- **Left out:** charging or giving back part of a month, owners asking for an extra themselves, retrying failed jobs from the panel, alerts to admins, and limits on SMS for each gym.
