# ADR 0066: Repeating offers and announcements

- **Status:** Accepted
- **Date:** 2026-12-15

## Context

Saved audiences (ADR 0065) let an offer or announcement go once to whoever is in an audience when it goes. Gyms run the same campaign again and again: 25% off to To win back on the 1st of each month, a "We miss you" note every Monday. Scheduling each one by hand is easy to forget. ADR 0065 deferred repeating them.

## Decision

### When something repeats

- **`Repetition`** (Shared, a plain value object) is every month on a day from 1 to 28 (so it comes every month, as repeating expenses do), or every week on a weekday (1 is Monday), at a time in the gym's time zone, from a first day until an optional last. `nextAfter()` gives the next time in UTC.

### Repeating offers and announcements

- **`RepeatingOffer`** (Memberships) keeps an audience, the offer's terms, how many days each run's codes last (`valid_days`, 14 unless chosen) and when it repeats. **`RepeatingAnnouncement`** (Announcements) keeps an audience, a title and a message, and when it repeats. Both are always for a saved audience.
- **Each run is an ordinary scheduled offer or announcement** (`repeating_offer_id`, `repeating_announcement_id`), made a day ahead by `repeats:make-due` (every 15 minutes, gyms not paused). Staff see the next run under Scheduled offers or Announcements and can change or cancel it alone, and a run is given or sent exactly as ADR 0064 and 0065 say: once, worked out when it goes, an offer not given past 500 members.
- **Made once.** Making a run moves `next_run_at` on in the same transaction, guarded by its old value, so running the command twice makes one run.
- **No making up.** A run whose time passed while the gym was paused is skipped for the next one; members don't get a burst of old offers on resuming.
- **Changing** a repeat changes its next runs; a run already made keeps its own terms unless changed itself. **Stopping** it cancels the run already made, if not yet given or sent. An archived audience stops it, and whoever made it is told (`staff_repeat_stopped`, Offers topic).

### Nobody holds two codes from one repeat

- Each code remembers the scheduled offer that gave it (`promo_codes.scheduled_offer_id`). When a run of a repeating offer is given, members who still hold a code from an earlier run that is unused and not past its last day are skipped, and counted with the skipped. Once that code is used or ends, the next run gives them a new one.

### Who

- Owners and managers, as for offers and audiences; owners see and change every repeat, managers their own (`RepeatingOfferPolicy`, `RepeatingAnnouncementPolicy`).

### In the panel and the API

- **Gym setup > Repeating offers** and **Front desk > Repeating announcements**: start, change and stop, with the pattern in words, the next run and the recent runs. A run under Scheduled offers links to its repeating offer.
- `GET/POST repeating-offers`, `GET/PATCH repeating-offers/{id}`, `POST repeating-offers/{id}/stop`, and the same for `repeating-announcements`; each shows its pattern, `next_run_at`, `stopped` and its last 10 runs. Scheduled offers show `repeating_offer_id`, announcements `repeating_announcement_id`.

## Consequences

- **Campaigns run themselves** and follow the audience as it changes.
- **Each run can still be stopped alone** the day before, because it exists as an ordinary scheduled offer or announcement.
- **Codes from a repeat don't pile up** on members who stay in an audience for weeks.

### Deferred

- Repeating more often than weekly, or on several days.
- Repeating offers for members chosen rather than an audience.
