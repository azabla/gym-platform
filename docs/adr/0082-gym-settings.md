# ADR 0082: Gym settings: a gym's own numbers, and hiding what it doesn't use

- **Status:** Accepted
- **Date:** 2026-12-29

## Context

Many rules were fixed in the code: a class cancelled up to 2 hours before, renewal reminders 5, 3 and 1 days before, codes that last 30 days. Every gym had the same ones, whatever it told its members. And every gym saw everything its platform plan includes (ADR 0081), so a gym with no shop still had one in its menu.

## Decision

- **Owners set sixteen numbers for the whole gym.** They are logged with what they were, and every gym starts with the ones it had, so nothing changed for anyone.

| Setting | At first | Allowed |
|---|---|---|
| Members cancel a class; a training session | 2; 12 hours before | 0 to 72 hours |
| Reminder of a class; of a session | 2 hours before | 1 to 48 hours, or off |
| Reminders that a membership ends | 5, 3 and 1 days before, SMS at 3 | up to three days, 1 to 30, or off; the SMS with one of them, or none |
| Message the day after a membership ended | on | on or off |
| Reminders that training or a class pass ends | 3 and 1 days before, no SMS | as for a membership |
| Reminders of what is due: invoices and agreed parts | 3 days before, on the day, 3 days after | up to three, from 14 before to 30 after, or off |
| The hour the day's reminders go out | 09:00 | 07:00 to 20:00 |
| A member's promo code; a friend's; the one for sending them | 30; 30; 90 days | 1 to 365 days |
| The same member can check in again after | 5 minutes | 0 to 240 minutes |
| Counted as inside for | 90 minutes | 15 to 480 minutes |

- **Security, how long personal data is kept, tax and pension stay fixed.** They aren't the gym's to choose.
- **A change counts from now on, also for what is booked.** Cancel times apply at once to places already booked. Codes already given keep their last day. A reminder goes once for a day, whatever changes.
- **A reminder says the day when it isn't today,** since one can now go out two days before.
- **Someone who books inside a long reminder time is reminded 2 hours before instead,** not minutes after booking.
- **Owners switch off features they don't use,** any of the eleven a plan may leave out. It works as a feature the plan lost: nothing new starts, what is open is finished, nothing is deleted, and it can be switched on again. Two things differ:
  - it stays in view only while something in it is **open** (an invoice to be paid, a pass in use), not because old records exist, since the owner asked not to see it. Before switching one off, the owner is shown what is open;
  - staff who try to start something are told the gym switched it off, not to ask for a bigger plan. The code is still `NOT_IN_PACKAGE`, so the apps need no change.
- **The price of the platform plan stays the same,** and the page says so. Platform plan and the admin's page of the gym say which are switched off by the gym.
- **Where it is.** `GymRules` (Organizations, one row a gym) keeps the numbers, `GymRule` says what each is and may be, for the page, the API and the log. `HiddenFeature` keeps what is switched off, and `Packages::of()` leaves it out, so the panel, the APIs and the jobs follow. `Packages::inPlan()` is what the plan gives either way.
- **Gym settings has a section for each,** every one with its own **Change**. All staff see the numbers; only owners change them.
- **The APIs.** `GET` and `PATCH settings` have `rules` and `hidden_features`. The members app gets `cancel_until` on classes and sessions, and the door list `check_in_again_minutes`, so neither app keeps a number of its own.

## Consequences

- **A new number is a column and a case of `GymRule`,** with its first value in `GymRules`. Ask `GymRules::of($gym)`, which remembers it for the request or job; never write the number again elsewhere.
- **A new feature that can be left open must say what is open in it** (`PackageUse::openIn()`), or it disappears the moment it is switched off.
- **Phones with an older door list** use the number they downloaded until they refresh.
- **Welcome and reward code days are here,** not with the amounts in refer a friend, so all numbers are in one place.
- **Left out:** numbers for one branch or one class, the wording of messages, fees for cancelling late or not coming, and an extra feature or higher limit for one gym (admin control, next).
