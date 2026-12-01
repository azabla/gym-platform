# ADR 0055: Group classes

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

Besides the floor and personal training, most gyms run group classes such as aerobics, boxing and yoga. They kept the timetable on a wall and the bookings on paper, didn't know who would come, and couldn't tell members when a class moved.

## Decision

### A new domain, Classes

`App\Domains\Classes` holds group classes. It depends on Members, Memberships (to see what a membership allows) and Organizations, and no other domain depends on it. Memberships stays unaware of classes; the plan form reads and writes which classes a plan includes in the panel layer.

### Class types and plans

- **Class types.** A class type (`ClassType`) is a class the gym runs, with a description, under **Classes > Class types**.
- **Plans.** It is in **every plan**, or only in **chosen plans** (`class_type_plan`). This is set on the class type, or from a plan's "Classes included" section.
- **No money.** Members take classes through their plan; there are no class passes or paid drop-ins yet.

### The timetable

- **Weekly slots.** A slot (`ClassSchedule`) repeats weekly: a class type at a branch, on a weekday at a time (the gym's), with a length, places (1 to 200), an optional room and trainer, and a first and optional last day.
- **Classes made ahead.** Each slot's classes (`GroupClass`, the moment in UTC) are made 14 days ahead: when the slot is added, and daily by `classes:make-ahead`.
  - Never on a day the branch is closed, or at a time already past.
- **One class on its own.** A class can be changed (trainer, time, length, places, room) or cancelled on its own, and staff add one-off classes.
- **Taking a slot off** cancels its classes still to come.
- **Who manages it.** Owners and managers manage the timetable, a manager at their branches.

### Booking

- **Who can book.** A member books a place when their membership on the class's day:
  - is active (not frozen or cancelled);
  - is valid at the class's branch;
  - is of a plan the class is in.

  They also need no other class at the same time. The desk books the same way and can't override the rule.
- **Full classes.** When a class is full, the member joins the waiting list.
  - A place given up, or more places, goes to the first person waiting, who is told.
- **Giving up a place.** A member gives up a place up to 2 hours before; staff can until the class starts.
- **Opening and closing.** Booking opens when the class is made and closes when it starts.

### Attendance

- **Marking.** Once a class starts, the desk or its trainer marks each member **Came** or **No-show**, and **Mark the rest no-show** handles everyone else.
- **Bookings list.** **Classes > Bookings** lists every place with who came, and a member's page links to it as **Classes**.
- **Members who don't come.** The members list filters **Missed classes**: two or more no-shows in the last 30 days.
- **Trainers** see only the classes they teach, as **My classes**, and take their attendance.

### The members app and messages

- **The timetable.** `GET classes` gives two weeks with places left, and for each class whether the member can book it and, if not, why.
- **Booking.** `POST classes/{id}/book` and `POST class-bookings/{id}/cancel`, with `GET class-bookings` for the member's history.
- **Messages.** Members hear when a place on the waiting list comes to them, when the gym moves or cancels their class, and about 2 hours before a class they booked (`classes:remind`, every 15 minutes).
  - They come under a new member topic, `classes`. A paused gym sends none.
- **The staff app** has the same features as the panel (see `docs/api/members-app.md`).

## Consequences

- **Gyms run a real timetable.** Members book in the app, and the desk knows who is coming.
- **Plans decide access.** A gym that sells class-only plans makes plans with those classes; class passes would be a later piece.
- **Trainer clashes.** A trainer's classes aren't checked against their personal training sessions or working hours (ADR 0054). The timetable is the gym's to keep straight for now.

### Deferred

- Class passes and paid drop-ins.
- Checking class trainers against their sessions and hours.
- Counting a class as a visit on a visit pack (ADR 0016).
