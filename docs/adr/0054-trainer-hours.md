# ADR 0054: Trainers' working hours

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

Sessions could be booked at any time (ADR 0052), even when the trainer wasn't in or the branch was closed, and members asking in the app had to guess a time. A trainer often works at more than one branch, on different days.

## Decision

### Hours and time off

- **The week.** A trainer's week (`TrainerHour`) is windows of a weekday at a branch, from and until a time on that day in the gym's time zone, such as Monday 06:00–12:00 at Main.
  - A day can have several windows.
  - Windows can't overlap and must be at branches the trainer works at.
  - Owners and managers set the week (a manager only for trainers at their branches).
  - An empty week means no set hours.
- **Time off** (`TrainerTimeOff`) is a day or days, both included, from today, with an optional reason.
  - A trainer adds and removes their own; owners and managers anyone's.
  - **Adding it cancels the sessions booked or asked for on those days**, and their members are told as when the gym cancels. The form says how many first.
- **Who sees them.** Every staff member sees trainers' hours and time off, so the desk knows who is in.

### Booking

- **New checks.** On top of ADR 0052's rules, a session must:
  - fit inside one of the trainer's windows at the training's branch;
  - not fall on their time off;
  - be within the branch's opening hours and off its closures (ADR 0037).
- **Trainers without hours.** A trainer without set hours can be booked whenever the branch is open. Gyms that don't set hours keep working as before, except that sessions now respect branch hours.
- **Free times.** `TrainingPack::freeTimes()` gives a day's free start times every 30 minutes for a session length:
  - inside the trainer's windows (or the branch's hours), within the branch's hours;
  - not on time off or a closure, not clashing with a session, not past, and inside the training's days.
  - **Book session** in the panel offers them as a list. The members app gets them from `GET training/{id}/free-times` for the member to tap one, and the staff app from `GET training-packs/{id}/free-times`.

### Where

- **The panel.** **Personal training > Trainer hours** shows each trainer's week and time off ahead, with **Set hours**, **Add time off** and **Remove time off**. A trainer sees only themselves, as **My hours**.
- **The staff API.** `GET/PUT trainers/{id}/hours` and `GET/POST/DELETE trainer-time-off`.

## Consequences

- **Members see real times.** They pick from times that work, and the desk can't book a trainer when they aren't in.
- **Time off cleans up.** Sessions on a trainer's time off are cleared, with the members told, rather than left to be missed.
- **Existing gyms.** Gyms with branch hours may find sessions outside those hours now refused, which was already when the door turned members away.

### Deferred

- Windows running past midnight for trainers.
- Moving a cancelled session to another free time in one step.
- Telling a trainer when someone else adds their time off.
