# Gym Platform: Developer Documentation

## Getting started

Laravel is scaffolded and dependencies are locked in `composer.lock`. For a new checkout, follow [Cloning an existing checkout](development-setup.md#cloning-an-existing-checkout). After that initial setup, `make up` starts the environment and `make` lists every command.

## Where things live

```text
docker/                    Dockerfile, nginx, Postgres init scripts, storage config
docker/render/             The staging image for Render (render.yaml at the root declares the services)
app/Domains/<Domain>/      Business code, one folder per domain
app/Domains/Shared/        Small, framework-free building blocks used by every domain (Money, PhoneNumber, ...)
app/Domains/Identity/      Users: identities that can log in, independent of any gym; sign-in codes and password links
app/Domains/Organizations/ Gyms, branches and staff (who manages whom, archiving); Tenancy/ keeps each gym's data separate; Packages/ says what each gym may use, by its platform plan and what its owners switched off; Rules/ the numbers owners set
app/Domains/Members/       Gym customers: registering, finding, editing and archiving members
app/Domains/Memberships/   Plans a gym sells, and the memberships staff sell from them; promo codes, discount groups and offers, now or scheduled; leads and their free trials
app/Domains/Classes/       Group classes: class types and the plans they are in, the weekly timetable and its classes, bookings with a waiting list, and attendance
app/Domains/Training/      Personal training: packages a gym sells, members' training with a trainer, sessions booked and marked, and trainers' pay a session; members' body measurements and goals
app/Domains/Shifts/        Staff shifts: each person's week and the rota made from it, time off and asking for it, days of leave, swaps, clocking in with the code a branch's screen shows, and hours worked
app/Domains/Payroll/       Staff pay: what each person is paid, their month worked out, approved and paid, advances, income tax and pension, amounts that repeat, bank accounts and bank files
app/Domains/Billing/       Payments and refunds for memberships, training, class passes, invoices (with the price list of charges and repeating invoices) and shop sales, receipts and balances; the desk shop's products and stock; what the gym spends (expenses, categories, repeating expenses); Chapa/ talks to each gym's Chapa account
app/Domains/Notifications/ Sending messages: SMS through AfroMessage, or to the log in development
app/Domains/Announcements/ Announcements from a gym to its members, now or scheduled
app/Domains/Imports/       Bringing in the members a gym had before joining, from a CSV file, with their memberships and what they paid
app/Domains/Activity/      The money log: who did what with a gym's money, written in the same transaction as each action, never changed; and the platform admins' log
app/Domains/PlatformBilling/ What the platform charges gyms: plans and what they include, each gym's subscription, requests for another plan, extras for one gym, invoices, payments, reminders and pausing for an unpaid bill; the platform's own details
app/Http/                  The API: controllers, form requests, middleware and resources (v1); Me/ folders hold the members app's side
app/Filament/Staff/        The staff panel at /staff (Filament): its user, tenant middleware, dashboard, widgets and lists
app/Filament/Admin/        The admin panel at /admin, for platform admins: every gym, its figures, opening, pausing and closing gyms, extras, support visits, admins and their log, income, use and the system's health; signed in with an authenticator app (English)
app/Filament/Concerns/     What both panels share, such as signing in with a phone
app/Dashboards/            Figures drawn from several domains, shared by the API and the staff panel
app/Audiences/             Who is in a saved audience: its rules as a query on members, at a staff member's branches (ADR 0065)
app/Reports/               CSV reports of payments, expenses, memberships, check-ins, members, takings by staff, trainer pay, members who owe, lapsed members and the daily closing, shared by the API and the staff panel
app/Providers/Filament/    The staff and admin panels' configuration
app/Console/Commands/      Artisan commands, such as gyms:create, platform:admins and the check of open payment links
resources/views/staff-password/ The pages where staff set or reset their password from an SMS link
routes/api.php             API routes, versioned under /api/v1
routes/console.php         Scheduled tasks, run by the scheduler container
tests/Unit/Domains/...     Unit tests, mirroring app/Domains
tests/Feature/...          Tests that boot Laravel and touch the database
docs/adr/                  Architecture Decision Records (why we chose what we chose)
```

Tests live under `tests/` (mirroring the domain folders) instead of inside each domain. This keeps test code out of the production autoloader and works with Laravel's default PHPUnit/Pest configuration.

## Conventions

1. Every PHP file in `app/Domains` starts with `declare(strict_types=1);` (enforced by `tests/Unit/ArchitectureTest.php`).
2. Money is always a `Money` object in code and `amount_minor BIGINT` + `currency CHAR(3)` in the database. Never a float. See ADR 0001.
3. Value objects are `final readonly` and every "change" returns a new instance.
4. Code in `app/Domains/Shared` must not depend on Laravel.
5. Named constructors (`Money::of()`, `Money::ofMinor()`) instead of public constructors, so every way of creating an object is explicit and validated.
6. Gym-owned models use `BelongsToOrganization`, so every query is limited to the current organization (enforced by `tests/Unit/ArchitectureTest.php`). `organization_id` is never mass assignable. See ADR 0003.
7. Tables that link two gym-owned records carry `organization_id` and use composite foreign keys, so the database refuses links between gyms.
8. Gym-specific API routes sit under `/api/v1/organizations/{slug}` inside the `organization` middleware group. See ADR 0004.
9. Phone numbers are a `PhoneNumber` in code and an E.164 string (`+251911234567`) in the database, never stored as typed. See ADR 0005.
10. Anything that depends on "today" uses the gym's date, `Organization::today()`, never the server's (UTC) date. See ADR 0006.
11. The staff panel shows and does only what the API allows: it goes through the same policies, its figures come from the same code (`App\Dashboards`), and the rules for a change live in the domain (`refusalTo…` methods, and checks such as `Plan::nameTakenBy()`) that both call. Domains never depend on it. See ADR 0017, ADR 0018 and ADR 0023.
12. Staff limited to some branches see records where they happened (payments, links and check-ins by branch) and members where they belong (by home branch), through the models' branch scopes such as `Payment::takenAtAnyOf()`; a search still finds any member of the gym. Every list, total, report and dashboard uses the same scopes. See ADR 0025.
13. Every staff panel list starts from `Tables::standard()` and shows statuses through `Badges`, money aligned right, and a filter for each status, branch, date and owner; every form comes in sections with placeholders and help. See ADR 0033.
14. Every message text lives in `lang/en` with its Amharic in `lang/am`, under the same key and placeholders (checked by `tests/Feature/Lang/AmharicMessagesTest.php`), never in code. New Amharic is reviewed by a fluent speaker. See ADR 0034.
15. Every text the staff panel shows is written in English inside `__()` or `trans_choice()`, with values as placeholders, and its Amharic is in `lang/am.json` under the English, in the words of [the Amharic glossary](amharic-glossary.md). `tests/Feature/Lang/AmharicPanelTextTest.php` and `AmharicPagesTest.php` check it. Dates go through `Dates` in the panel and `ReadableDate` elsewhere: Ethiopian with the Gregorian beside it in Amharic. See ADR 0041.

## Glossary

| Term | Meaning |
|---|---|
| Organization | The gym business. The tenant. |
| Branch | A physical location of an organization. |
| User | An identity that can log in: staff with their phone and a password, members with a code sent to their phone. One user per phone number. |
| API docs | The interactive API documentation at /docs/api (and the OpenAPI document at /docs/api.json), generated from the code by Scramble, for staff signed in to the panel (ADR 0021). |
| Report | A CSV file of the gym's payments, memberships sold, check-ins or members, for a period and the staff member's branches, from the API or the panel's lists. Who may download each one depends on the role (ADR 0024). |
| Insight | A month-by-month figure owners look at: revenue by plan and method, renewals and churn (renewed within 14 days, lapsed or waiting), busiest hours, and members and visit packs. On the panel's Insights page as charts with tables, as CSV and in the staff API, each for the roles it is for (ADR 0040). |
| Staff panel | The website at /staff where staff sign in with their phone and password, choose a gym, see its dashboard and lists, work the front desk (members, sales, freezes, payments and check-ins), and, as owners and managers, manage the staff and set up the gym: plans, branches, opening hours and announcements (ADRs 0017 to 0019 and 0023). |
| Platform admin | Someone who runs the platform itself, added by a full admin in the panel, or on the server with `php artisan platform:admins`. They open the admin panel at /admin to see every gym's figures, open gyms, pause and close them, but never see a gym's members or payments except on a read-only support visit. They sign in with a code from an authenticator app as well as their password (ADR 0042, ADR 0048). |
| Full admin, support admin | The two kinds of platform admin: a full admin does everything; a support admin sees gyms, their use and the system's health, opens support visits and resends an owner's invite, but no prices, income or changes (ADR 0083). |
| Admin log | What platform admins did, with what it was before, kept for good; full admins read it, also as History on a gym's page (ADR 0083). |
| Problem (with the system) | What `health:check` finds wrong every five minutes: failed or waiting jobs, late scheduled jobs, SMS that don't go out. Admins see it across their panel, full admins are texted, and `/health` tells a service outside (ADR 0084). |
| Member import | A CSV file of the members a gym had before joining, uploaded by an owner or manager: each row is checked and shown first, then the ready ones are imported with their memberships and what they paid; duplicates are skipped (ADR 0044). |
| Money brought in | What a member paid before their gym joined, recorded by a member import as a payment of method `brought_in`. It counts towards what they owe, never as money taken (ADR 0044). |
| Paused gym | A gym the platform has stopped for now, keeping everything: its staff can't sign in, its API and members app answer `403 GYM_PAUSED`, the door refuses and it sends nothing, until it is resumed (ADR 0043). An admin pauses it, or the platform does for an unpaid bill and reopens it once paid (ADR 0045). On resuming, every membership gets back the paused days it had (ADR 0048). |
| Support visit | A platform admin's hour in a gym's staff panel to help it, read-only, opened with a reason from the admin panel. The gym's owners are told by SMS and see every visit under Gym setup (ADR 0048). |
| Closed gym | A gym closed for good by an admin: stopped like a pause (`403 GYM_CLOSED`) and no longer billed. For 90 days its owners can download its data and an admin can reopen it; then it is erased (ADR 0048). |
| Erased gym | A closed gym whose people were forgotten 90 days after closing: members' and staff's details, photos, receipts and the money log are gone, and memberships, payments and expenses stay with no one named (ADR 0048). |
| Member's data copy | A ZIP of everything a gym holds about one member (details, memberships, payments, visits, messages and photo), for them to keep: downloaded by owners and managers from the member's page, or by the member in the app (ADR 0049). |
| Member erasure | An owner's request to forget a member: they are archived at once, their memberships cancelled and they are told by SMS; their details go 30 days later unless an owner undoes it, and their payments and visits stay with no name (ADR 0049). |
| Walk-in | A visitor sold a day pass with just a name and phone, from a plan marked Sold to walk-ins; registered, paid and let in in one step (ADR 0050). |
| Door screen | A page for a tablet at the door: the latest check-ins with photo and let in or turned away, today's counts and about how many are in now, refreshing every 5 seconds (ADR 0050). |
| Public holiday | One of Ethiopia's public holidays: worked out for the fixed and Orthodox ones, announced for the Eids and Mawlid (which platform admins correct). Owners close branches for them with Add holidays on Closures (ADR 0051). |
| Daily closing | One branch's day on one page to print: money taken by method, refunds, voids, expenses, cash counts, check-ins and sales (ADR 0050). |
| Platform plan | What the platform charges a gym each month: a price for the first branch, one for each extra branch and discounts for paying 3, 6 or 12 months at once, VAT included (ADR 0045); and which features its gyms have and the most members, branches and staff (ADR 0081). |
| Included, finishing, not included | Where a gym stands with a feature a platform plan may leave out: it has it; its plan lacks it but it has records to see and finish, with nothing new started; or it is hidden (ADR 0081). |
| Gym's numbers (rules) | What owners set for the whole gym: how late members may cancel, when reminders go out, how long codes last, and how the door counts (ADR 0082). |
| Branch's own numbers | Cancel times, fees and door numbers a branch has instead of the gym's; without its own it uses the gym's (ADR 0087). |
| Late cancel fee, fee for not coming | What a member pays for giving up a class or a training session too late, or not coming to it, on an ordinary invoice (ADR 0087). |
| Switched off by the gym | A feature the plan includes but the owners don't use: finished while something in it is open, then hidden, until they switch it on again (ADR 0082). |
| Extra | A feature its plan lacks, or room for more members, branches or staff, that the platform gives one gym on top of its plan, until a day or with no end, free or for a price a month on its invoices (ADR 0083). |
| SMS a month | How many texts a gym may send in a month on its platform plan, counted as providers charge (a long text is more than one). Past it they are held for good, except payment links and what a member must be told (ADR 0084). |
| Plan request | An owner asking the platform for another platform plan, until an admin accepts or declines it or the owner takes it back (ADR 0081). |
| Money log | Who did what with a gym's money: payments, refunds and voids, sales and cancellations, discounts, payment links, plan prices, promo codes and cash counts, each with what changed. Flagged entries are the ones an owner checks first. Owners and managers read it on the Activity page and in each record's History (ADR 0046). |
| Cash count | A staff member's count, at the end of a shift, of the cash they took at a branch since their last count: what they should have, what they counted, and a note when it is off. Owners and managers mark it checked (ADR 0046). |
| Expense | What a gym spent: a category, the amount, the day it was paid, how, who was paid and an optional receipt, at one branch or for the whole gym. Owners and accountants record every one, managers their branches'; a mistake is voided, never deleted (ADR 0047). |
| Repeating expense | An expense such as rent or salaries that records itself every month on its day (1 to 28), until stopped or its end (ADR 0047). |
| Profit | Money taken less what was spent, each by the day it was paid. A branch's profit leaves out the whole gym's expenses (ADR 0047). |
| Sign-in (device) | One phone signed in to the staff app or the members app, with its own token. Unused for 30 days (staff) or 90 (members), it expires; it can be signed out from My devices or `/me/devices` (ADR 0046). |
| Platform invoice | The platform's bill to a gym for 1, 3, 6 or 12 months (`INV-000123`), issued a week before its period, due on its first day, and pausing the gym if still unpaid after its grace. Admins record what the gym paid; owners see it on their Platform bill page (ADR 0045). |
| Password link | A one-time link sent by SMS to set a staff member's first password (an invite, valid 7 days) or reset a forgotten one (valid 60 minutes). See ADR 0019. |
| Archived staff | Staff who left: they can no longer act at the gym, what they recorded still names them, and they can be restored (ADR 0019). |
| Members app | The app where members see their memberships, what they owe and their receipts, and pay with Chapa. It shows every gym where their phone number is registered (ADR 0010). |
| Sign-in code | A 6-digit code sent by SMS that signs a member in to the members app. It works for 10 minutes and 5 tries. |
| QR credential | What lets a member's phone show their QR code at one gym: a secret given to the phone once, from which it makes a code every 30 seconds (GQ1), even offline. One phone per member (ADR 0011). |
| Notification | A message to a member at one gym: in the app's inbox, by push when they allow it, and by SMS for expiry. See ADR 0012. |
| Staff notification | A message to a staff member at one gym, in the panel's Inbox and the API: money paid online, a refund to make, a freeze made or ended in the app, and the morning list of members to call, by role and branch. See ADR 0027. Each also goes by push to the staff app, and by SMS when the staff member turns it on for its topic (never from 21:00 to 07:00), as chosen on My notifications (ADR 0035). |
| Message language | The language messages are written in, English or Amharic. Each gym has one for its members, a member may have their own (set at the desk or by the app), and each staff member picks one for their own messages and the staff panel (ADR 0034, ADR 0041). |
| Announcement | A message from a gym to its members in its own words, to every branch or one, sent now or at a set time, in the inbox and by push (ADR 0015). |
| Check-in | A member coming through the door, by scanning their QR code or at the desk. Every attempt is kept, allowed or denied, with the reason when denied. |
| Door list | What the staff app downloads to let members in while offline, for two days: each QR credential's day keys (never its secret), what each membership allows each day, and each branch's hours, signed with Ed25519 (ADR 0038). |
| Offline scan | A QR scan the staff app made without internet and sent later. It is recorded at the time it happened with the door's decision, and marked Needs review when the server would have decided otherwise (ADR 0038). |
| Member | A gym customer, registered at a home branch but welcome at every branch of the gym. May or may not have a User. |
| Member photo | A 512 px square photo of the member, so the desk can see the person at the door is them. Taken at the desk or set from the members app, kept privately and shown through links that work for 10 minutes (ADR 0036). |
| Staff | A User's role at one organization: Owner, Manager, Receptionist, Trainer or Accountant. Works at all branches or only at assigned ones. |
| Plan | What a gym sells: a price and a length in days or months (e.g. Monthly, 2,500 ETB), valid at all branches or only some, with a number of days it can be frozen. |
| Membership | A plan sold to a member for set dates, both included. A member has one membership at a time. |
| Lead | Someone who asked about joining: who they are, where they came from, who follows them up and when, and whether they are new, contacted, on trial, joined or lost. One open lead a phone in a gym (ADR 0075). |
| Trial | A free membership of a plan for trials, given to a lead once and never sold (ADR 0075). |
| Sign-up page | A gym's public page, `/join/{gym}`, where people leave their name and phone and become leads (ADR 0075). |
| Invite code | A member's own code, six letters and digits, for friends they send to the gym, typed at the desk or carried by their link to the sign-up page (ADR 0076). |
| Refer a friend | What a gym gives when a member brings someone new: a promo code for the member once the friend's first plan is paid in full, and one for the friend when they are registered. Owners set both, or neither (ADR 0076). |
| Agreement (paying in parts) | What a member and the desk agreed about the money owed on one membership, training pack or class pass: parts, each an amount by a day. Payments fill them in order, and one is late from the day after its date (ADR 0077). |
| Due now | What a member paying in parts should pay today: what is late or due today or, with neither, the next part. Everything owed when no parts are agreed (ADR 0077). |
| Change of plan | Moving a member to another plan partway through: the new one starts today for its full length, the old one ends the day before, and what they paid and didn't use comes off the new price (ADR 0078). |
| Unused part | What the rest of a membership is worth when it is changed: the share of its days left or, on a visit pack, of its visits when that is smaller (ADR 0078). |
| Moved between plans | A payment method for money that follows a member from the old plan to the new one. It counts towards balances, never as money taken (ADR 0078). |
| Rota | Who works when: each person's shifts, made four weeks ahead from their week, and changed a day at a time (ADR 0079). |
| Week (of a staff member) | The hours someone usually works, by weekday and branch. A trainer's is their Trainer hours (ADR 0079). |
| Shift | One person at one branch from a time until another. Whether they were late, left early or missed it is worked out from their clock-ins, never stored (ADR 0079). |
| Clock-in | When a staff member came and went, with the code at the branch or recorded by a manager. Not a check-in, which is a member's (ADR 0079). |
| Clock-in screen | A browser at a branch that an owner or manager set up to show the clock-in code, on the door screen (ADR 0079). |
| Extra (time) | Time clocked in for no shift. It counts as hours worked (ADR 0079). |
| Day of leave | A day off someone would have worked, of a kind (annual, sick, unpaid, other), with the minutes it took. What is left of the annual days is worked out from them (ADR 0085). |
| Leave year | The twelve months annual days are for; each gym chooses its start (ADR 0085). |
| Request (for time off) | Days off a staff member asks for. Nothing changes until an owner or manager approves (ADR 0085). |
| Swap | A shift a colleague takes, or exchanges for one of theirs: the colleague agrees, then an owner or manager approves (ADR 0085). |
| To check | A clock-in closed for someone who forgot to clock out, until an owner or manager corrects it (ADR 0079). |
| Staff pay | What each staff member is paid for a month: a salary or an hourly rate, their sessions, and what is added or taken off. An accountant prepares it, an owner approves it, then it is marked paid (ADR 0080). |
| Suggested (pay) | An amount the month's hours or an advance suggest for someone's pay, such as a missed shift. It counts only once a person accepts or changes it (ADR 0080). |
| Salary advance | Money given to a staff member before their pay, taken back from it over 1 to 12 months (ADR 0080). |
| Payslip | One person's month of pay as it was approved, line by line, to read or print. They see their own once it is paid (ADR 0080). |
| Paid over | Income tax or pension of a month sent to the tax office or the pension fund, recorded as an expense (ADR 0080). |
| Repeating amount | An allowance or a deduction that counts in someone's pay every month until it is stopped (ADR 0086). |
| Untaxed part | How much of an allowance no income tax is taken from (ADR 0086). |
| Bank account (of staff) | Where someone's pay goes. A new one waits for an owner to confirm it, and the old one stays in use until then (ADR 0086). |
| Bank file | A month's approved pay to send through one bank, to download and give to it. Open until it is marked paid or cancelled (ADR 0086). |
| Visit pack | A plan that allows a number of visits within its dates, such as 10 visits in 60 days. A visit is a day with a check-in that let the member in (ADR 0016). |
| Opening hours | When a branch is open, by weekday, in the gym's time zone. A branch without any is always open. Check-ins outside them are turned away. A closing time earlier than the opening time means after midnight, such as Friday 18:00–02:00 (ADR 0037). |
| Closure | Days a branch is closed, or open other hours, such as a holiday or repairs, with a reason. It overrides the weekly hours on those days, and members of the branch are told by push when it starts within 14 days (ADR 0037), again at 09:00 the day before, and when it is taken back. A closure marked every year comes back on the same Ethiopian date (ADR 0039). |
| Freeze | A pause in a membership. The membership's end date moves later by the number of frozen days. Staff freeze at the desk; members freeze their own in the app, from today, within the freeze days left (ADR 0026). |
| Discount | A reduction of a plan's price at sale, as an amount or a percentage, with a reason. Only owners and managers can type one; anyone who sells can use a promo code. |
| Discount group | A group of members the gym prices lower, such as Student 10%, until a day if given. Its members pay its price in the app and at the desk, or a promo code's when lower, never both (ADR 0032). |
| Promo code | A code the gym shares, such as NEWYEAR, worth a discount on a plan in the app or at the desk, with optional dates, a total, once per member and some plans only. A use is a membership sold with it (ADR 0030). |
| Scheduled offer | One offer to many members set to be given at a time staff choose: the members are chosen when it is scheduled, and each still allowed gets their own code when it goes. It can be changed or cancelled until then (ADR 0064). |
| Audience | A saved set of the Members list's filters under a name, such as To win back at Main. Its members are worked out each time it is used, at the staff member's branches, for a scheduled offer or an announcement (ADR 0065). |
| Repeating offer | An offer to a saved audience that repeats monthly or weekly; each run is a scheduled offer made a day ahead, and members still holding an unused code from it are skipped. Announcements repeat the same way (ADR 0066). |
| Opening float | The change a branch's drawer starts with, set by owners; every cash count there expects it on top of the cash taken (ADR 0067). |
| Paid from the drawer | A cash expense at a branch paid out of the recorder's drawer; it comes off their next cash count there (ADR 0067). |
| Cash handover | Cash a staff member took out of their drawer and handed to an owner, manager or accountant, who confirms it, or banked with its reference; it comes off their next cash count (ADR 0070). |
| Payment | Money a member paid towards a membership, training, a class pass, an invoice or a shop sale (a walk-in's names no member), by cash, Telebirr, CBE Birr or bank transfer, or online through Chapa. Each can be paid in parts (ADR 0052, ADR 0053, ADR 0057, ADR 0071). |
| Training package | Personal training a gym sells: a number of sessions, the days they must be used in and a price, such as 10 sessions in 60 days for 6,000 ETB (ADR 0052). |
| Training (pack) | A training package sold to a member with a trainer at a branch. It keeps its sessions and price as sold; sessions not used by its last day are lost (ADR 0052). |
| Measurement | A day's body measurements of a member (weight, waist, body fat, …), recorded by the member in the app or by their trainer, an owner or a manager; BMI comes from the latest weight and height (ADR 0074). |
| Goal | A target for one measure from its latest value, such as weight 78 kg by 1 March; a later measurement at the target reaches it and the member is told (ADR 0074). |
| Session | An hour or so of a member's training with their trainer, at a time in the gym's time zone: asked for in the app or booked by staff, then done, no-show (both use one up), cancelled or declined (ADR 0052). |
| Class type | A group class a gym runs, such as Boxing, in every plan or only in chosen plans (ADR 0055). |
| Timetable | The weekly class slots: a class at a branch on a weekday and time, with places, room and trainer. Each class is made two weeks ahead, never on a day the branch is closed, and can be changed or cancelled on its own (ADR 0055). |
| Sale (pricing) | What a discount may apply to: a plan, a training package or a class pass, with its list price. Pricing gives the lowest of the list price, the member's group price (where the group applies) and a code's, never two together (ADR 0058). |
| Class pass | So many group classes sold to a member for so many days, covering every class or chosen ones; a drop-in is a pass of one. A booking uses one when no plan that day includes the class: held while booked, given back when cancelled in time, used by came or no-show (ADR 0057). |
| Trainer calendar | When a trainer is taken: their sessions, classes, the timetable's classes not made yet, and time off. Nothing is booked over it (ADR 0056). |
| Class booking | A member's place in a class: booked, or on the waiting list when full (the first waiting gets a freed place), then came or no-show, or cancelled. Allowed when their membership that day is active, valid at the branch and of a plan the class is in (ADR 0055). |
| Trainer hours | When a trainer works: windows of a weekday at a branch, and time off (a day or days). Sessions are booked only then, at the free times offered; a trainer without hours whenever the branch is open (ADR 0054). |
| Trainer pay | What a trainer earns for each session they give: a share of the training's price shared over its sessions, or a fixed amount, fixed on each session when it is marked. Recorded as a Salaries expense when paid (ADR 0052). |
| Chapa account | A gym's own account with Chapa, the payment gateway. The owner connects it with its secret key, and members' online payments go straight to it (ADR 0009). |
| Payment link | A link to Chapa's payment page for an amount owed on a membership or training, or for a plan or training a member is buying in the app (ADR 0013, ADR 0053). Staff copy it or text it to the member, and the payment is recorded once Chapa confirms it. Marked refund needed if paid when nothing was due any more, then refunded once the gym gives the money back (ADR 0031). |
| Refund | Money given back on a cancelled membership, up to what was paid. Stored as a payment going the other way. |
| Void | Marking a payment or refund as recorded by mistake. It stays on record but no longer counts. |
| Receipt | The record of a payment or refund for the member, numbered 1, 2, 3 in each gym with no gaps. |
| Balance due | What is still owed on a membership, training, a class pass or an invoice: its price or total, less payments, plus refunds. A cancelled one owes nothing more. |
| Invoice | Money a member owes for something besides plans, training and passes, such as a locker or a lost key: numbered lines from the price list or typed, an optional due date, paid at the desk, by link or in the app. Cancelled only while nothing is paid on it (ADR 0071). |
| Charge | An item on the gym's price list for invoices, such as Locker for a month, 300 ETB, kept by owners (ADR 0071). |
| Repeating invoice | An invoice raised again to a member every month or week at 08:00, until stopped, such as a locker; runs missed while the gym was paused are skipped (ADR 0072). |
| Overdue invoice | An invoice with something still owed after its due date. Members are reminded 3 days before, on the day and 3 days after; staff see them on the dashboard and in a CSV (ADR 0072). |
| Product | Something the desk shop sells, such as Water 500 ml: a price, an optional cost price and a low-stock level, kept by owners (ADR 0073). |
| Stock | How many of a product a branch has: the sum of its deliveries, sales, voided sales and counted differences, never stored twice (ADR 0073). |
| Shop sale | Products sold at the desk to a member or a walk-in (`SALE-4`), paid at once or, for a member, on an invoice to pay later; voiding it puts the stock back (ADR 0073). |
| Minor units | The smallest currency unit. 1 ETB = 100 santim. |

## Architecture Decision Records

| # | Decision |
|---|---|
| [0001](adr/0001-money-as-integer-minor-units.md) | Represent money as integer minor units |
| [0002](adr/0002-docker-development-environment.md) | Custom Docker Compose development environment |
| [0003](adr/0003-multi-tenancy-with-organization-scoping.md) | Multi-tenancy with organization scoping |
| [0004](adr/0004-api-sign-in-and-organization-per-request.md) | API sign-in and choosing the organization per request |
| [0005](adr/0005-members-and-phone-numbers.md) | Members and phone numbers |
| [0006](adr/0006-plans-and-memberships.md) | Plans and memberships |
| [0007](adr/0007-freezing-branch-only-plans-and-discounts.md) | Freezing, branch-only plans and discounts |
| [0008](adr/0008-billing-and-payments.md) | Billing and payments |
| [0009](adr/0009-online-payments-with-chapa.md) | Online payments with Chapa |
| [0010](adr/0010-members-app-sign-in-and-payments.md) | The members app: SMS sign-in, seeing memberships, paying |
| [0011](adr/0011-check-ins-and-rotating-qr-codes.md) | Check-ins and rotating QR codes |
| [0012](adr/0012-reminders-and-notifications.md) | Reminders and notifications |
| [0013](adr/0013-buying-a-membership-in-the-app.md) | Buying a membership in the app |
| [0014](adr/0014-dashboards.md) | Dashboards |
| [0015](adr/0015-announcements.md) | Announcements |
| [0016](adr/0016-visit-packs-and-opening-hours.md) | Visit packs and opening hours |
| [0017](adr/0017-staff-panel.md) | The staff panel |
| [0018](adr/0018-front-desk-in-the-staff-panel.md) | Working the front desk in the staff panel |
| [0019](adr/0019-gyms-and-staff.md) | Gyms and staff |
| [0020](adr/0020-staging-on-render.md) | Staging on Render |
| [0021](adr/0021-api-documentation-with-scramble.md) | API documentation with Scramble |
| [0022](adr/0022-back-from-chapa-and-the-gym-in-pushes.md) | Back from Chapa, and the gym in every push |
| [0023](adr/0023-gym-setup-in-the-staff-panel.md) | Setting up a gym in the staff panel |
| [0024](adr/0024-reports-exports-and-charts.md) | Reports, exports and charts over time |
| [0025](adr/0025-lists-limited-to-a-staff-members-branches.md) | Lists limited to a staff member's branches |
| [0026](adr/0026-freezing-in-the-members-app.md) | Freezing a membership in the members app |
| [0027](adr/0027-staff-notifications.md) | Staff notifications |
| [0028](adr/0028-going-live.md) | Going live: real accounts, error tracking and backups |
| [0029](adr/0029-chapa-in-the-staff-panel.md) | Chapa and payment links in the staff panel |
| [0030](adr/0030-promo-codes.md) | Promo codes, in the members app and at the desk |
| [0031](adr/0031-refunds-made-and-links-by-sms.md) | Refunds made, open links on memberships, and links by SMS |
| [0032](adr/0032-discount-groups-and-the-discounts-report.md) | Discount groups and the discounts report |
| [0033](adr/0033-staff-panel-look-and-conventions.md) | The staff panel's look and conventions |
| [0034](adr/0034-message-languages.md) | Message languages (English and Amharic) |
| [0035](adr/0035-staff-push-and-sms.md) | Push and SMS to staff |
| [0036](adr/0036-member-photos.md) | Member photos |
| [0037](adr/0037-closures-and-late-hours.md) | Holiday closures and late hours |
| [0038](adr/0038-offline-scanning.md) | Offline scanning |
| [0039](adr/0039-closure-reminders-and-yearly-holidays.md) | Closure reminders and yearly holidays |
| [0040](adr/0040-reports-and-insights.md) | Reports and insights |
| [0041](adr/0041-amharic-panel.md) | The staff panel in Amharic |
| [0042](adr/0042-platform-admin-panel.md) | The platform admin panel and opening gyms |
| [0043](adr/0043-pausing-a-gym.md) | Pausing a gym |
| [0044](adr/0044-importing-members.md) | Importing members and money brought in |
| [0045](adr/0045-billing-gyms.md) | Billing gyms for the platform |
| [0046](adr/0046-money-safety.md) | Money safety: who did what, cash counts and lost phones |
| [0047](adr/0047-expenses-and-profit.md) | Expenses and profit |
| [0048](adr/0048-admin-safety-and-fair-pauses.md) | Admin safety and fair pauses: two-factor sign-in, support access, closing and erasing a gym, memberships extended after a pause |
| [0049](adr/0049-member-data-and-cleanup.md) | Member data and cleanup: a member's data on request, erasing one member, clearing old inbox messages |
| [0050](adr/0050-desk-door-and-reports.md) | Desk, door and reports: renew, walk-ins, desk search, SMS receipts, the door screen, turned-away alerts and four reports |
| [0051](adr/0051-ethiopian-calendar-and-holidays.md) | The Ethiopian calendar and holidays: the Ethiopian date picker, public holidays, Add holidays on Closures |
| [0052](adr/0052-trainers-and-personal-training.md) | Trainers and personal training: packages, members' training paid like memberships, sessions, trainer pay, the members app |
| [0053](adr/0053-buying-training-in-the-app.md) | Buying training in the app: a package with a chosen trainer and branch through Chapa, and paying what is owed on training |
| [0054](adr/0054-trainer-hours.md) | Trainers' working hours: weekly windows by branch, time off that cancels sessions, free times to book |
| [0055](adr/0055-group-classes.md) | Group classes: class types in plans, a weekly timetable made two weeks ahead, booking with a waiting list, attendance |
| [0056](adr/0056-trainer-clash-checks.md) | Trainer clash checks: a trainer calendar both classes and personal training report to; clashes refused, time off takes the trainer off their classes |
| [0057](adr/0057-class-passes.md) | Class passes and drop-ins: passes of classes sold at the desk or in the app, booked with when no plan includes the class |
| [0058](adr/0058-discounts-on-training-and-class-passes.md) | Discounts on training and class passes: codes and groups say what they cover, one pricing for every sale, typed discounts at the desk, the discounts report |
| [0059](adr/0059-running-low-reminders.md) | Reminders when training or a class pass runs low, is used up or ends soon, sent hourly once each; a running-low filter for the desk |
| [0060](adr/0060-discount-totals.md) | Discount totals: what came off list prices on the dashboard and in a Discounts by month insight, by source, by what was sold and the codes that gave the most |
| [0061](adr/0061-codes-for-one-member.md) | Promo codes for one member: given from the member's page, used once by them only, told by push or SMS, listed in the app |
| [0062](adr/0062-one-offer-to-many-members.md) | One offer to many members: a bulk action on Members gives each their own code under the offer's name, counted together in the figures |
| [0063](adr/0063-classes-on-visit-packs.md) | Classes on visit packs: a class marked uses its day's visit, a booked one holds it, and visits are counted from sources in Memberships |
| [0064](adr/0064-scheduled-offers.md) | Offers scheduled for later: the members chosen now, given once when due by `offers:give-due`, changed or cancelled until then |
| [0065](adr/0065-saved-audiences.md) | Saved audiences: the Members list's filters under a name, worked out each time, for scheduled offers and announcements |
| [0066](adr/0066-repeating-offers-and-announcements.md) | Repeating offers and announcements: monthly or weekly to a saved audience, each run made a day ahead as an ordinary one, nobody holding two codes from one repeat |
| [0067](adr/0067-cash-paid-out-and-the-opening-float.md) | Cash paid out and the opening float: cash expenses paid from the drawer and each branch's float are part of what a cash count expects |
| [0068](adr/0068-receptionists-pay-from-the-drawer.md) | Receptionists pay from their own drawer: cash today at their branch only, seeing only theirs, voiding one until it is counted |
| [0069](adr/0069-the-money-log-outside-the-panel.md) | The money log for accountants, and outside the panel: one set of words (`MoneyLogText`) for the panel, a CSV report and `GET money-log` |
| [0070](adr/0070-cash-handed-over-or-banked.md) | Cash handed over or banked: out of a drawer to an owner, manager or accountant (who confirms it) or the bank, off the giver's count |
| [0071](adr/0071-member-invoices.md) | Member invoices: lines from an owner-kept price list or typed, paid at the desk, by link or in the app, counted in what members owe |
| [0072](adr/0072-invoice-follow-ups.md) | Repeating invoices, reminders and overdue invoices: monthly or weekly until stopped, members reminded before and after the due date, overdue on the dashboard and in a CSV |
| [0073](adr/0073-desk-shop-and-stock.md) | Desk shop and stock: products, stock per branch as a ledger, sales to members and walk-ins paid at once or on an invoice, counts, and CSVs with cost and margin |
| [0074](adr/0074-member-progress.md) | Member progress: body measurements and goals, recorded by the member, their trainers, owners and managers, seen only by them, with a chart and a message when a goal is reached |
| [0075](adr/0075-leads-and-trials.md) | Leads and trials: people who ask about joining, their follow-ups and free trials, a public sign-up page, and who joined |
| [0076](adr/0076-refer-a-friend.md) | Refer a friend: invite codes and links, who sent whom from lead to member, and a promo code for each side once the friend is registered and has paid for a first plan |
| [0077](adr/0077-paying-in-parts.md) | Paying in parts: dates and amounts agreed for what is owed on a sale, within limits the owner sets, with reminders, who is late, and paying the next part in the app |
| [0078](adr/0078-changing-plans.md) | Changing plans: the new one from today at full length, what was paid and not used moved to it and never counted as money taken, and what goes back left to owners and managers |
| [0079](adr/0079-staff-shifts.md) | Staff shifts: a rota made from each person's week, clocking in with a code only the branch's screen shows, late and missed worked out, times put right with a reason, and hours without pay |
| [0080](adr/0080-staff-pay.md) | Staff pay: salaries or hourly rates with sessions on top, amounts suggested from the hours, prepared by the accountant and approved by an owner, optional income tax and pension, advances, and payslips only the person sees |
| [0081](adr/0081-platform-packages.md) | What each platform plan includes: features and limits, new ones at once and lost ones when the paid time ends, finishing what is there, and owners asking for another plan |
| [0082](adr/0082-gym-settings.md) | Gym settings: owners set the gym's own numbers for cancelling, reminders, codes and the door, and switch off the features the gym doesn't use |
| [0083](adr/0083-admin-control.md) | Admin control: extras for one gym and their charge, full and support admins, the admin log, the platform's details, and figures for income, use and health |
| [0084](adr/0084-admin-alerts-and-sms-limits.md) | Alerts to admins when something breaks, trying failed jobs again, and how many SMS each gym may send a month |
| [0085](adr/0085-time-off-requests-and-shift-swaps.md) | Staff ask for time off and swap shifts, a manager approves, annual days left are counted, and unpaid leave is suggested in Staff pay |
| [0086](adr/0086-pay-extras.md) | Pay amounts that repeat every month, bank accounts an owner confirms, and a file for each bank to pay staff with, so nobody is paid twice |
| [0087](adr/0087-late-cancel-fees-and-branch-numbers.md) | Fees for cancelling late and not coming, charged on an invoice raised by itself, and cancel times, fees and door numbers for each branch |
| [0088](adr/0088-flaws-found-before-launch.md) | Flaws found before launch: one gym's error stopping the others' jobs, sign-ins outliving a password, names in the money log, and uploads waiting in public |

Write a new ADR whenever a decision is expensive to reverse. Copy the structure of an existing one: Context, Decision, Consequences.

## Running tests and checks

```bash
make test                                   # all tests
make artisan c="test --filter=Money"        # one group
make check                                  # style + static analysis + tests (what CI runs)
```
