# ADR 0059: Reminders when training or a class pass runs low

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

Members are reminded before a membership ends (ADR 0012), and a visit pack tells them when one visit is left (ADR 0016). Training packs (ADR 0052) and class passes (ADR 0057) said nothing. A member found out at the desk, or when the app refused a booking, that nothing was left, and unused sessions or classes were lost when a pack or pass ended without warning.

## Decision

### What members are told

Six messages, three for training packs (topic Training) and three for class passes (topic Classes). A member who turns a topic off still finds them in the inbox.

| Type | When |
|---|---|
| `training_running_low`, `class_pass_running_low` | one session (or class) or fewer is left to book, and some are still unused; never for a pack or pass of one, such as a drop-in, which would be "nearly used up" as soon as it is sold |
| `training_used_up`, `class_pass_used_up` | the last one has been used (done, attended or no-show) |
| `training_ending`, `class_pass_ending` | 3 days and 1 day before it ends, while some are left to book; they say how many |

- **Message data.** Each names the pack (`training_pack_id`, `training_package_id`) or the pass (`class_pass_id`, `class_pass_type_id`), so the app can open "buy again".
- **The text** is in `lang/en` and `lang/am` (`notifications.php`).

### How they are sent

- **One hourly job.** `notifications:send-pack-reminders` runs hourly, like the membership reminders. It goes through the active gyms only, so a paused gym sends nothing, and sends from 09:00 gym time, using the gym's today.
- **Why a job, not events.** A pack or pass changes in many places: booking, cancelling, marking, the waiting list, staff changes. Marking attendance announces nothing. An hourly check sees all of them, and a message is at most an hour late.
- **Each message goes once.** `sent_pack_reminders` keeps one row for each pack or pass, type and days before the end. A session cancelled and booked again doesn't send "running low" twice.
- **When a member isn't told:**
  - "Running low" and "used up" aren't sent to a member who has another pack (or pass) with something left to book.
  - Nothing is sent about a cancelled pack or pass, or about a member who has left.
  - "Used up" is sent only when the last one was marked in the last two days, so packs used up long ago aren't messaged when this goes live.

### What staff see

The **Members' training** and **Members' passes** lists have a **Running low or ending soon** filter (`running_low`): active, with one or fewer left to book, or ending within 7 days, for the desk to follow up. It is worked out in SQL, not row by row. Staff get no messages.

## Consequences

- **Repeat sales.** Members hear in time to buy again, in the app or at the desk, and to book what they would otherwise lose.
- **Domains are unchanged.** The job lives in `app/Console` and the messages in `App\Notifications`; Training and Classes don't know about them.

### Deferred

- A number of sessions or classes left that each gym chooses.
- Staff messages, or a place in the morning list for these members.
