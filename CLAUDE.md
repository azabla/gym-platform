<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.
- After the feature tests pass, ask the user to run the complete suite with `php artisan test --compact`.

</laravel-boost-guidelines>

## Commits

- Commit with the developer's own git identity (`git config user.name` and `user.email`), never as an AI assistant.
- Never add AI co-author lines (such as `Co-Authored-By: Claude …`) or AI session links to commit messages or pull request descriptions.

## How we work

This is how the project has been built so far; keep to it so any session, local or in the cloud, carries on the same way.

### The loop for each piece

1. Ask the developer the open questions first (with choices and a recommended one), then write a plan and wait for approval before changing code.
2. Build it in small steps, one commit per step, each with its tests. Push after each step and keep CI green.
3. Finish each piece with an ADR in `docs/adr/` (next number after the last one), and update `docs/README.md`, `docs/development-setup.md` and, for the members app, `docs/api/members-app.md`.

### Branches and pull requests

- Branch names read as a person would write them: `feature/visit-packs-and-hours`, `docs/how-we-work`.
- One pull request at a time into `main`, never stacked on another branch. Open the next only after the previous one merges.
- Before opening a pull request, merge `main` into the branch (a merge commit, no rebase or force-push), so it shows only its own work.
- Pull request descriptions say what the change does and why, with no AI attribution. If a tool appends a "Generated by Claude Code" footer, remove it.
- Don't open a pull request unless the developer asks for one.

### Checks before every commit

- `php -l` and `vendor/bin/pint --dirty --format agent` on the changed PHP files.
- CI (GitHub Actions) runs Pint, Larastan level 6 and the Pest suite on PHP 8.4 with PostgreSQL 17; it must pass on every push.
- New migrations only; never edit one that has been merged. No new packages without asking.

### Architecture rules that bite

- Gym-owned models use `BelongsToOrganization`: their queries need a current organization. Work outside a request (commands, jobs, listeners) runs inside `CurrentOrganization::run($organization, fn () => ...)`; platform-wide queries use `acrossOrganizations()`.
- Links between gym-owned tables are composite foreign keys on `(organization_id, id)`, so no row can point at another gym.
- Which domains may depend on which is enforced by `tests/Unit/ArchitectureTest.php` (for example, Memberships doesn't depend on Attendance or Billing). When a domain needs another's data, look it up in the HTTP layer or in a listener.
- Domains announce events (dispatched after commit); messages to members live in `App\Notifications`, and listeners in `App\Listeners`, never inside `app/Domains`.
- Store times in UTC (convert before saving an offset time). "Today" is the gym's date, `Organization::today()`, never the server's.
- Message text lives in `lang/en` and `lang/am` under the same keys and placeholders, never in code; `AmharicMessagesTest` checks they match (ADR 0034).
- Staff panel text is English inside `__()`/`trans_choice()` with placeholders, its Amharic in `lang/am.json`; `AmharicPanelTextTest` fails CI on a missing one and `AmharicPagesTest` on English left on a page. All Amharic, panel and messages, uses the words in `docs/amharic-glossary.md`. Dates go through `Dates` (panel) or `ReadableDate`: Ethiopian with the Gregorian beside it in Amharic (ADR 0041). Date fields use `App\Filament\Staff\Support\Forms\DatePicker`, never Filament's: in Amharic it is the Ethiopian picker, its value still Gregorian `Y-m-d` (ADR 0051).
- Money is a `Money` value object, stored as minor units; phone numbers are `PhoneNumber`, stored as E.164.
- Money-taken figures (takings, revenue, reports) use `Payment::moneyTaken()` or `PaymentMethod::moneyTaken()`: brought-in payments, recorded only by a member import, count towards balances but never as money taken; the desk offers `PaymentMethod::forTheDesk()` (ADR 0044).
- There are two panels: staff at `/staff` (the default, tenant = gym) and admin at `/admin` (platform admins, English, no tenant; every gym-owned query there uses `acrossOrganizations()`). Inside a gym Filament also scopes resource models to it, so cross-gym lookups there use `withoutGlobalScopes()` (ADR 0042).
- A paused gym (`Organization::isSuspended()`) refuses staff, the APIs (`403 GYM_PAUSED`) and the door, and sends nothing: new scheduled work loops over `Organization::query()->active()`, and new member or staff messages extend `MemberNotification`/`StaffNotification` or use `HeldWhileTheGymIsPaused` (ADR 0043).
- Expenses (ADR 0047) live in Billing; managers see only their branches'. Profit is money taken less counted expenses, by the day paid; whole-gym expenses (no branch) count only when `Expense::figuresTakeInTheWholeGym()` says so (owners and accountants looking at all their branches), never in a branch's figures.
- A cash count (ADR 0046, 0067, 0070) expects the branch's opening float plus cash taken less cash expenses paid from the recorder's drawer (`from_drawer`) and cash handed over or banked (`CashHandover`, confirmed by the person handed it); receptionists record only such expenses, today, and see only theirs (ADR 0068); work it out only through `CashCount::breakdownFor()`/`expectedFor()`, and a new way cash leaves or enters a drawer must join it there.
- Platform admins sign in with an authenticator app's code (ADR 0048). Their read-only support visit to a gym's panel (`SupportVisit`, `CurrentSupportVisit`) is refused every ability but seeing by a `Gate::before` and runs read-only in the database; a new read-only ability must join `SupportAccess::ABILITIES_TO_SEE`. Resuming a gym announces `GymResumed`, and memberships get the paused days back.
- A closed gym (`isClosed()`, also paused) answers `403 GYM_CLOSED` and isn't billed; `gyms:erase-closed` erases its people 90 days on (ADR 0048). Owners can ask for one member to be erased (`members:erase-due`, 30 days on; ADR 0049). Both forget people through the `ErasesPeople` trait: a new table holding personal data must be erased there too. In Amharic, erasing data is ማጥፋት, never ሰርዝ (cancel).
- Desk shortcuts (Renew, Walk-in) reuse `Membership::sellAt()` and `Payment::receive()` rather than their own sale or payment code, so the money log and messages stay the same (ADR 0050).
- Every action that moves a gym's money calls `Activity::record()` inside its own transaction (the one direct call between domains, so the log is never lost); records staff edit in forms use the `LogsMoneyChanges` trait. A new money action must log itself, and new log actions need a line in `App\Reports\MoneyLogText` (used by the panel, the CSV and the API) and Amharic (ADR 0046, 0069). Owners, accountants and managers (their branches) read the log.
- Phones sign in through `SignIns::start()` with their app (staff or members) and are signed out through `SignIns::end()`, which revokes their QR credentials; never `createToken()` or `$token->delete()` directly (ADR 0046).
- Personal training lives in `Training` (ADR 0052), which knows members and staff, never memberships or payments. A payment pays for a membership, a training pack, a class pass, an invoice (ADR 0071) or a shop sale (ADR 0073), exactly one, and names its member (`payments.member_id`; only a walk-in's shop sale names none): take money through `Payment::receive()`/`refund()` with any of them, and read what it paid for with `paidFor()`/`paidForName()`, never `$payment->membership` alone. A payment link pays for a membership or plan, for training owed or bought (ADR 0053), for a class pass owed or bought (ADR 0057), or for an invoice owed; a member has one open purchase (`purchases()`), plan, training or pass. Staff see training through `seenBy()` (their branches; a trainer only their own, without money). A session's earnings are fixed when it is marked; moments are stored in UTC. Bookings must fit the trainer's hours at the branch and the branch's hours, off time off and closures (`TrainingPack::refusalToBook()`, `freeTimes()`; ADR 0054).
- Group classes live in `Classes` (ADR 0055), which knows members, memberships and gyms; no domain depends on it, and Memberships stays unaware of classes (the plan form sets what a plan includes in the panel layer). A member books a place only through `GroupClass::book()`, whose `refusalToBook()` checks the membership on the class's day; places freed go to the waiting list through `fillPlaces()`. Classes are made two weeks ahead by `classes:make-ahead`.
- Discounts (ADR 0058): promo codes, discount groups and `Pricing` live in Memberships; the `Discount` value object is in Shared. Price anything through `Pricing::bestFor(member, plan or Memberships\Pricing\Sale, today, ?code)`, never by applying a code or group yourself; Training and Classes take a Shared `SalePrice` (`PriceChoice::toSalePrice()`, `SalePrice::typed()`) and record codes and groups by id only. A code says what it covers (plans, training, passes) and a group what it applies to; uses count all three (`PromoCode::USES_SQL`). The desk uses `SaleDiscountFields` (panel) or `SalePricing` (API), the app `AppPricing`.
- Class passes (ADR 0057) live in `Classes`; Billing is the one domain that depends on Classes, to take payments for them. A booking uses the plan first, otherwise `GroupClass::passFor()` (the covering pass ending soonest with a class left); a booked place holds a class (`class_bookings.class_pass_id`), cancelled gives it back, came or no-show uses it, and a waiting place takes one only in `fillPlaces()`. What a pass covers and where follow its type; its classes, days and price are its own.
- A trainer is in one place at a time (ADR 0056): `Organizations\Trainers\TrainerCalendar` gathers their sessions, classes, the timetable's classes not made yet and time off from sources wired in `AppServiceProvider` (`TrainingOnTheCalendar`, `ClassesOnTheCalendar`), so Training and Classes never use each other. Check a trainer's time through the calendar (`clashWith`, `busyBetween`, `isOff`), never one domain's tables; a new thing that books trainers adds a source. Time off announces `TrainerTimeOffAdded`, and a listener takes the trainer off their classes (`GroupClass::takeTheTrainerOff()`).
- A promo code may be for one member (`member_id`, ADR 0061): `PromoCode::refusalFor()` refuses anyone else, so always check a code through it. Give one with `PromoCode::giveTo()`, which announces `PromoCodeGivenToMember` for the message.
- Visits of visit packs are counted by `Memberships\Visits\Visits` from sources wired in `AppServiceProvider` (`CheckInsAsVisits`, `ClassesAsVisits`; ADR 0063): a class marked uses its day, a booked one holds it. Never count check-ins yourself; a new thing that uses visits adds a source.
- One offer to many members (ADR 0062) goes through `PromoCode::giveToEach()` (up to 500, skipping who `mayReceive()` refuses); codes given together share `offer`, and discount figures count them as one.
- An offer for later (ADR 0064) is a `ScheduledOffer`: members fixed when scheduled, changed or cancelled only while scheduled, and given once by `offers:give-due` through `give()`, which claims it and calls `giveToEach()`; never give its codes another way.
- Saved audiences (ADR 0065): an `Audience` (Members) keeps the Members list's filters as `AudienceRules`; who is in it is worked out each time by `App\Audiences\AudienceMembers`, always at the staff member's branches, and the Members list filters use the same pieces, so a new filter joins both. Offers for an audience get their members in `GiveScheduledOffer` and are not given past 500; announcements to one go through `AudienceMembers::ofAnnouncement()`.
- Repeats (ADR 0066): `RepeatingOffer` and `RepeatingAnnouncement` repeat to an audience on a Shared `Repetition`; `repeats:make-due` makes each run a day ahead as an ordinary `ScheduledOffer` or `Announcement`, once, never making up runs missed while paused. Codes keep `scheduled_offer_id`, and a run skips members holding a live code from the same repeat; give codes only through `give()` so the link is kept.
- Repeating invoices (ADR 0072): a `RepeatingInvoice` raises an ordinary invoice through `Invoice::raise()` (keeping `repeating_invoice_id`) at 08:00 on its day, claimed once by `invoices:raise-due`, never making up runs missed while paused; Raise invoice's Repeat raises the first now and starts tomorrow. Invoice reminders (due soon, due today, overdue) go through the running-low job and `sent_pack_reminders`, never their own job.
- The desk shop (ADR 0073) lives in Billing: stock is a ledger (`stock_movements`), a branch's level its sum through `StockMovement::levelOf()`/`levels()`, never stored; a new way stock moves adds a kind there, locking the products first (`lockProducts()`). Sell only through `ShopSale::sell()` (paid at once through `Payment::receive()`) or `sellOnInvoice()` (a member's, raising an ordinary invoice), and undo only with `void()`, which puts the stock back; a sale's payment or invoice is never voided, refunded or cancelled on its own. Products are separate from invoice charges.
- Member progress (ADR 0074) lives in Training: `Measurement` (a fixed set of `Measure`s, BMI worked out, never stored) and `ProgressGoal`. Record only through `Measurement::record()`, which reaches goals in its transaction (`ProgressGoal::reachedBy()`), and set goals through `ProgressGoal::set()`. Only the member, owners, managers (the member's home branch) and the member's trainers see them (`MeasurementPolicy::track`); a new place showing them checks it.
- Leads (ADR 0075) live in Memberships, apart from members: `Lead::add()` keeps one open lead a phone (asking again adds to it), and every change goes through the model, which logs it in `lead_notes`. A trial is a free membership of a plan `for_trials`, given only by `startTrial()`, once a phone; `Plan::onSaleAt()` leaves those plans out, and `validAt()` doesn't. Never mark a lead joined yourself: `Membership` calls `Lead::joinedWith()` when it is sold. The public page (`JoinController`) answers everyone the same, so it never tells who is a member; `NewLead` doesn't name them either. `leads:erase-stale` includes paused gyms.
- Refer a friend (ADR 0076) lives in Memberships as `Referrals`: record who sent whom only through `recordFor()` (or `Lead::add(referredBy:)`), never by setting `referred_by_member_id`; the first one recorded stays, and only someone who never had a real plan can be sent. What each side gets is `ReferralTerms`, given once a friend as promo codes with `referred_member_id` and no staff member: the friend's when recorded, the member's from `reward()` when their first real plan is paid in full. Messages and the sign-up page never name the friend or the member.
- Paying in parts (ADR 0077) lives in Billing: a `PaymentAgreement` with its `AgreedPart`s is about one membership, training pack or class pass, made only through `agree()` (which checks the gym's `AgreementLimits` for receptionists) and ended through `end()`. Which parts are paid or late is never stored: ask `standingsOf()` for many or `standingOn()` for one, the `withStatusOn()` scope in a query, and `dueNowOn()` for what to suggest or charge. Payments aren't tied to a part. A new place taking money for a sale suggests what is due now; late members are let in, and trainers and the door screen aren't shown it.
- Changing plans (ADR 0078) lives in Billing as `PlanChange`: `quote()` says what a change comes to and `make()` makes it, all in one transaction; never call `Membership::changeTo()` yourself. The day of the change is the new plan's. The unused part (`UnusedPart`) comes off what the old membership owes (`charged()`, not `price`), and the credit moves as two `PaymentMethod::PlanChange` payments, which no money-taken figure counts (`moneyTaken()`), nobody records by hand and nobody voids. What may be refunded is `MembershipBalance::leftToRefund`; a change that leaves any needs an owner or manager. A new thing tied to a membership (as links, agreements and booked classes are) must be settled in `make()`, and one that follows members who left or renewed skips memberships with `changed_to_id`.
- Staff shifts (ADR 0079) live in `Shifts`, which knows Organizations only; trainers' hours and time off reach it through `TrainerWeeks` and `TrainerCalendar`. Shifts are made only by `Rota::make()` and changed by hand only through `StaffHour::setFor()`, `Shift::setDay()`, `takeOff()`, `undoChange()` and `StaffTimeOff`; anything that moves someone's hours runs `Rota::make()` again. Late, early, missed and which shift a clock-in was for are never stored: ask `ShiftStandings` (many at once), and hours `StaffHours::between()`. Clock in only through `ClockIn::in()`/`out()` with the code, and put times right only through `record()`, `correct()` or `remove()`, which keep what they were. Changing what counts of days gone by needs `ShiftPolicy::correct` (a manager never for themselves). The code shows only where `ClockInCookie` finds a set-up screen; never give it in the API. Hours only: pay is in `Payroll`. A clock-in is staff's, a check-in a member's.
- Staff pay (ADR 0080) lives in `Payroll`, which knows Organizations and Billing; hours and session earnings reach it through `WorkedHours` and `SessionEarnings`, wired in `AppServiceProvider`. What a month comes to is never added up elsewhere: ask `PaySheets` (many at once), which works it out until `MonthPay::approve()` fixes it. Change a month only through `MonthPay` (`decide()`, `addLine()`, `send()`, `approve()` with the amount the owner saw, `markPaid()`, `undoPayment()`, `sendBack()`), set pay through `PayTerms::setFor()` and give advances through `SalaryAdvance::give()`. Its expenses are made and voided only by them, for the whole gym and naming nobody: managers never see pay, so a new place showing pay asks `PayPolicy` (`seePay`, `seePayOf`), and none of its abilities join `SupportAccess::ABILITIES_TO_SEE`. Messages about pay never say how much. A change in tax bands or pension is a new dated table in `Statutory`, never an edit.
- Pay extras (ADR 0086) live in `Payroll`: amounts that repeat are a `RepeatingAmount`, changed only through `start()`, `changeFrom()`, `stopAfter()`, `leaveOut()` and `putBack()`, and counted by `PaySheets` alone. The account someone is paid to is a `PayAccount`: only an owner's `confirm()` puts one in use, so never set its status, and no message or log has more than `last_four`. Files for a bank are made with `BankFile::makeAll()` and ended with `markPaid()` or `cancel()`; pay in an open one is refused every other way of paying it or sending it back, so a new way asks `MonthPay`. An export with long numbers in it goes through `Excel::download()`, as Excel spoils them in a CSV.
- Packages (ADR 0081): what a gym's platform plan includes lives in `Organizations\Packages`; ask `Packages`, never `PlatformBilling`. Starting anything in a `Feature` needs `require()` (`requireForMembers()` in the members app), one more member, branch or staff member `requireRoomFor()`, and showing it `shows()`; what is there can always be finished. The panel and the staff API get this from `PackageAbilities`: a new model or ability of a feature must join it (a test checks), as must a new scheduled job ask `Packages` for the gym. Members renewing are never refused. A new `Feature` is added to the plans by a migration and to `PackageUse`. Change a gym's plan only through `GymSubscription::change()` or `PlanRequest::accept()`; a plan with gyms on it is given more, never less.
- Gym settings (ADR 0082): the numbers owners set (cancel times, reminder days and hour, how long codes last, the door) are `GymRules::of($gym)`; never write one in code. A new one is a column with its first value in `GymRules` and a case of `GymRule`, which the page, the API and the log use; change them only through `set()`. A feature owners switched off is a `HiddenFeature`, set only through `setTo()`, which `Packages` leaves out by itself: ask `Packages` as always, `inPlan()` only for what is said about the plan itself, and `refusalOf()` for the refusal. What is open in a new feature joins `PackageUse::openIn()`. In Amharic, switching off is መጠቀም ማቆም, never ማጥፋት.
- Admin control (ADR 0083): what one gym gets on top of its plan is a `GymExtra`, changed only through `give()`, `extend()` and `end()`; what a gym may use is still asked of `Packages`. Its price is a `GymInvoiceExtra` line from `linesFor()`, never under the plan's discount. Admins are full or support: a new admin page, widget, resource or action is for full admins (`ForFullAdmins`, `ChecksTheKindOfAdmin`, `AdminAccess::isFull()`) unless `KindsOfAdminTest` lists it. Whatever an admin does calls `PlatformLog::record()` inside its transaction, with a `PlatformAction` and a line in `PlatformLogText`. Make and change admins only through `PlatformAdmins`. The platform's name, TIN and accounts are `PlatformDetails::current()`, never `config('platform')`. Income, use and health come from `App\Dashboards` (`PlatformIncome`, `GymsByMonth`, `GymsUse`, `SystemHealth`), counts only; a scheduled command must exit with a failure when it fails, or Health says it is well.
- Alerts and SMS limits (ADR 0084): what is wrong with the system is found by `SystemProblems` (`health:check`), with its text under `sms.problems`; a new kind joins it, naming no gym or person. Failed jobs are tried again or removed only through `JobsThatFailed`. Every SMS goes through `SmsChannel`, which counts it on the gym (`GymSmsAllowance`, `GymSmsCounts`) and holds it past the plan's `Limit::Sms`; never send one another way. One that must always go implements `SentPastTheLimit`, rarely; one staff type is refused on the screen with `refusalToAdd(Limit::Sms, parts)`. A plan's SMS a month is read with `PlatformPlan::limitOf()`, never the column, as a lower number waits for the 1st.
- Time off and swaps (ADR 0085) live in `Shifts`: staff ask with `LeaveRequest::ask()` and `ShiftSwap::ask()`/`offer()`, and only `approve()` changes the rota. Time off given anywhere has a `LeaveKind`, and its `LeaveDay`s are written by `LeaveDay::follow()` alone; what is left is asked of `LeaveBalances`, never stored. Whether a swap lapsed is worked out: ask `statusOn()` or the `open()` scope, never the column. A new check on who may take a shift joins `ShiftSwap::refusalToSwap()`, and `offeredTo()` with it. Trainers' time off is given through `TrainersTimeOff::give()`. The kind and reason are for the person and who manages them: a new place showing them asks `LeavePolicy::seeLeaveOf` (or `seeReason` for a trainer's). Messages between staff use `NeverByText`.
- Late fees and branch numbers (ADR 0087): a branch may have its own cancel times, fees and door numbers (`BranchRules`), so read those with `GymRules::at($branchId, $gym)`, never `of()` (`GymRule::perBranch()` lists them). A place or session keeps the fees it was booked with (`KeepsItsFees`): ask it `lateCancelFee()`, `noShowFee()` and `feeToCancelAt()`, never the settings. When a member or the desk cancels, go through `MissedFees::cancelAsTheMember()` or `cancelAsStaff()`; calling `cancel()` directly charges nothing and is for the system's own cancels. A no-show is charged by `fees:charge-no-shows` alone, once, and `takeBack()` cancels a fee not owed. An invoice raised or cancelled by itself names no staff member.
- Scheduled commands (ADR 0088) work gym by gym only through `RunsForEachGym` (`forEachGym()`, `runAt()`, ending with `outcome()`), so one gym's error never stops the others (a test checks), and lock with `withoutOverlapping($shortLock)` or `($longLock)` in `routes/console.php`, never without minutes. The money log never names a member: pass `memberId` to `Activity::record()`, and read the name from `detailsWithMember()`. The staff API refuses members app sign-ins. Uploads wait on the `local` disk (`config/livewire.php`). CI fails on a package with a known security problem: update it in a pull request of its own.
- Discount totals (ADR 0060) come from `App\Dashboards\DiscountsGiven` (dashboard, the Discounts insight and the API), counting branches as the Discounts CSV does; a new thing sold at a discount must join its query and the CSV together.
- Running-low reminders (ADR 0059): `notifications:send-pack-reminders` tells members hourly, from 09:00 gym time, when a training pack or class pass is running low, used up or ending, each once (`sent_pack_reminders`). A new kind of thing members use up should join it rather than get its own job.
- The platform bills gyms in `PlatformBilling`, which depends on Organizations only (ADR 0045). `platform-billing:run` is the one scheduled job that includes paused gyms; bill messages to owners extend `GymBillNotification`, which a pause never holds back. A pause for an unpaid bill (`SuspensionCause::UnpaidBill`) reopens on payment; an admin's never does. SQL for "today" uses `GymBills::gymTodaySql()` (the app's clock), never the database's `now()`.

### The staff panel standard (ADR 0033)

- Lists start from `App\Filament\Staff\Support\Tables::standard()`: badges from `Badges`, money via `Tables::money()`, date ranges via `Tables::dateRange()`, toggleable extra columns, an empty state, and a filter for every status, branch (only theirs), date and owner. Keep existing filter keys; links use them.
- Forms come in sections with a description and icon, placeholders, helper text, prefixes or suffixes, and live previews where they help. Action modals get an icon and a summary line.
- Look things up once per page for list columns (`Tables::pageRecords()`), never once per row.

### Larastan lessons

- No nullsafe call on the left of `??`; write it out with a null check.
- Give closures passed to `CurrentOrganization::run()` a return type, and type closure parameters with plain types, not generic `Builder`/`Collection`.
- Cast `pluck()` results before using them as typed values.
- Don't wrap something already a list in `array_values()`.

### Where to look

- `docs/README.md`: where things live, conventions and the glossary.
- `docs/adr/`: why things are the way they are (0001 to 0088 so far).
- `docs/api/members-app.md`: the contract with the members app.
- `/docs/api`: the API docs Scramble generates from the code, for staff signed in to the panel (ADR 0021).
- Not built yet: the next piece is to be agreed. The real server (always on, separate worker and scheduler, Redis, a domain; ADR 0028) waits until a server is bought; until then everything runs on staging.
