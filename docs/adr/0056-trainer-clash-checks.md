# ADR 0056: Trainer clash checks

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

Group classes (ADR 0055) gave trainers classes, but nothing stopped a trainer from being put on a class at the same time as one of their personal training sessions (ADR 0052), on another class at the same time, or on a day they had taken off (ADR 0054). Members could also be offered a session time while their trainer was teaching a class.

Classes and Training may not depend on each other (ADR 0055, ADR 0052), so neither could look at the other's bookings.

## Decision

### A trainer calendar in Organizations

- **The calendar.** `Organizations\Trainers\TrainerCalendar` answers when a trainer is taken between two moments (`busyBetween`, `clashWith`) and which days they are off (`daysOffBetween`, `isOff`).
  - It asks each source (`TrainerBusyTimes`) and knows none of them by name.
- **The sources.** `AppServiceProvider` wires in two:
  - Training's `TrainingOnTheCalendar`: sessions booked or asked for, and time off.
  - Classes' `ClassesOnTheCalendar`: classes not cancelled, and the weekly timetable's classes on days beyond the two weeks already made, so nothing is booked over them in the meantime.
- **What a busy time names.** Each `BusyTime` names what it is (`session:12`, `class:7`, `slot:3`), so a check can leave out the thing being changed.

### Clashes are refused

- **Sessions.**
  - Booking, or a member asking for, a session over the trainer's class or a weekly slot's time is refused ("The trainer is teaching a class then.").
  - The free times offered leave those times out.
  - Working hours still apply to sessions only; a class may fall outside them.
- **One class.** Adding a one-off class, or changing a class's trainer, time or length, is refused when the trainer then has a session, another class, or is off that day. The message says when. Changing only the room or places isn't checked again.
- **Weekly slots.**
  - **Adding a slot.** A slot with a trainer is refused when, on any of its days in the coming year, the trainer has a session or another class then, or is off. The message lists the days (the first five, then how many more).
  - **Classes made ahead.** `classes:make-ahead` makes a class without its trainer when the trainer is off that day, or has a session from before these checks.
- **Refusals in the API.** They come back as `422` on `trainer_staff_id` (on `starts_at` for sessions).

### Time off over classes

- **The event.** Adding time off still cancels the trainer's sessions, and now also announces `TrainerTimeOffAdded`.
- **Taking the trainer off.** `App\Listeners\TakeTheTrainerOffTheirClasses` calls `GroupClass::takeTheTrainerOff()`, which removes the trainer from their classes still to come on those days.
  - The classes still run, and their members aren't told.
- **Telling managers.** Classes announce `GroupClassesNeedATrainer`, also when `classes:make-ahead` makes a class without its trainer.
  - `TellTheStaff` sends each branch's owners and managers one message, `staff_classes_need_a_trainer` ("Classes need a trainer"), under a new staff topic, `classes`.
  - The message opens the first class.

### The panel

- **The trainer field.** In the class forms, trainers taken at the chosen day and time show as "(taken then)". The weekly form says a trainer taken on any of its days is refused, with the days named.
- **The classes list.** The trainer filter has **No trainer**.

## Consequences

- **No double booking.** A trainer is in one place at a time across classes and personal training.
- **Changes stay local.** Adding another thing that books trainers means writing a new source and wiring it into the calendar. Neither existing domain changes.
- **The checks only cover the coming year.** Slots without an end are checked for that year. After it, sessions are still refused over the slot's time, because the calendar counts its classes not yet made.
- **Older clashes aren't removed.** Clashes made before these checks stay until someone changes the class or session. Editing a class's room or places still works.

### Deferred

- Class passes and paid drop-ins (ADR 0055).
- Counting a class as a visit on a visit pack.
- Discounts on training (ADR 0053).
