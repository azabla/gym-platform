# ADR 0079: Staff shifts

- **Status:** Accepted
- **Date:** 2026-12-24

## Context

Gyms couldn't record who should be at a branch, who came, or how long they worked. Only trainers had working hours (ADR 0054), used for booking their sessions. Owners kept the rota and the hours for salaries on paper.

## Decision

- **A domain of its own, `Shifts`,** which knows gyms, branches and staff. No other domain depends on it. Trainers' hours and time off reach it through `TrainerCalendar` and `TrainerWeeks`, wired in `AppServiceProvider`, so Training and Shifts never use each other (ADR 0056).
- **A week, and shifts made from it.** Owners and managers set the hours someone usually works (`StaffHour`), and their shifts (`Shift`) are made four weeks ahead, daily and whenever something moves them (`Rota::make()`). Shifts gone by keep the hours they had when the week changes later.
  - One day can be changed on its own, and stays as it was left until the change is undone.
  - Time off takes the shifts off the rota, and a day the branch is closed has none.
  - Hours that end earlier than they start run into the next morning.
  - **A trainer's shifts are their Trainer hours,** and their days off their time off there. Nothing is entered twice, and the rota doesn't change them.
- **Staff clock in with a code shown at the branch,** under their own sign-in, in the panel or the staff app. It is 4 digits, changes every minute, and the one before still works. Five wrong codes and the person waits 10 minutes. Clocking out needs the code too.
  - **Only a screen an owner or manager set up shows it.** Anyone on the staff can open the door screen from home, which would give the code away. So an owner or manager presses **Show the clock-in code here** once on the branch's tablet or computer, and that browser alone keeps a token in a cookie no script reads. They see these screens and remove them.
- **What happened is worked out, never stored** (`ShiftStandings`): late, left early, missed, in now.
  - A clock-in doesn't record which shift it was for. It is worked out from the times, so the rota can still be put right after someone came.
  - Late and early count after the minutes the owners set, 10 to start with.
  - Nobody is late or missing for a shift that started while no screen at the branch showed a code, or while the gym was paused. A gym that only keeps a rota is never told anyone is late.
  - Time worked for no shift counts, marked as extra.
- **Times are put right by hand, and never lost.** Owners and managers record, correct or remove a time with a reason. What it was before is kept, with who changed it (`ClockInChange`). A manager can't do it for themselves, nor excuse their own days gone by.
- **A clock-out forgotten** is closed two hours after the shift, at the shift's end, and marked **To check**. One for no shift is closed after 16 hours with no hours at all, until a manager sets them.
- **Who sees what.** Owners see every branch and managers theirs; accountants look and change nothing. Everyone sees their own shifts and hours, and who is in now at their branches, but not who is late. The reason for time off is for owners and managers.
- **Messages,** a topic staff can turn off (**Shifts**): someone is told when another person changes their week or their days, and the branch's owners and managers once when someone is late.
- **Hours only.** A month page, a CSV and the API give hours planned, worked and extra, times late or left early, shifts missed and clock-outs to check. Pay stays outside.

## Consequences

- **The month's hours are ready for salaries,** with the ones to check marked, and each correction explains itself.
- **The code shows someone was at the branch, not who.** A person could give a colleague their phone or password. Staff each signing in as themselves, and a manager seeing who is in, is what guards against it.
- **Clocking in needs the internet,** as the code can't be checked later. When it is down, a manager records the time afterwards.
- **Changing the minutes for late, or a shift gone by, changes past figures too,** since they are worked out each time. A gym that has paid from a month keeps its CSV.
- **Left out:** pay, rates and deductions; staff swapping shifts or asking for time off; breaks set by a rule; checking location or fingerprints; and changing a trainer's hours for one day only.
