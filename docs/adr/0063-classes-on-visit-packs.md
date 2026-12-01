# ADR 0063: Classes on visit packs

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

A visit pack (ADR 0016) counts the days a member is let in at the door. Group classes (ADR 0055) booked through a visit pack's plan used nothing: a member could book every class of the month on "10 Visits", and a trainer marking attendance used no visit when the member came straight to the studio. ADR 0055 left this for later.

Visits were counted in Attendance, from check-ins, and Classes may not depend on Attendance; no domain but Billing may depend on Classes.

## Decision

### The rules

- **A visit is a day** on which the membership was used: an allowed check-in, or a class booked through the plan and marked **came** or **no-show**. A day with both is one visit, as two check-ins always were.
- **Booked classes hold visits.** A class booked through the plan, not over yet, holds its day's visit until it is marked or cancelled. A booked class left unmarked holds nothing once it is over. Cancelled classes, cancelled places and waiting places hold nothing.
- **Booking** a class on a visit pack needs a visit for its day: a day already used, a day another booked class holds, or else a visit free. Without one, a covering class pass is used (ADR 0057); otherwise it's refused: "No visits left on the member's visit pack, counting classes booked." The waiting list gives a place only to a member with a visit free.
- **At the door,** a check-in on a day not used or held needs a visit free, with those held for booked classes kept for them; otherwise `VISITS_USED_UP`. Its text now says the last visits may be kept for booked classes. The offline door list's `visits_left` counts the same way, with one more on a day a booked class holds.
- **Which packs:** every plan with a visit limit; a plan's classes are set as before.

### Where it's counted

- **One place.** `Memberships\Visits\Visits` counts visits from sources the app wires in (`VisitDays`), as the trainer calendar does (ADR 0056):
  - `Attendance\Access\CheckInsAsVisits`, the old check-in counting moved as it was;
  - `Classes\Visits\ClassesAsVisits`, for marked and booked classes.
- **What it gives:** `usedOn()`, `heldOn()`, `freeOn()`, `usedOnDay()`, `heldForDay()` and `heldDaysOn()`.
- **Who uses it:** the door, the door list, the dashboard's members to call, membership pages, both APIs and the members insight. They all count classes from now on.

### Shown and told

- **Staff** see a pack's visits used and held (panel, and `visits_held` in the staff API).
- **The members app's** `visits_remaining` leaves held visits out, and it has `visits_held`.
- **The "one visit left" message** (`visits_running_low`) also goes when marking a class leaves one visit (`ClassPlaceMarked`), once per membership.

## Consequences

- **A visit pack means the same at the door and in the studio,** and can't be overbooked.
- **Domain dependencies are unchanged.** Memberships knows no source by name; Attendance and Classes each give their days.

### Deferred

- A per-plan choice for classes to use no visits.
