# ADR 0085: Asking for time off, days of leave left, and swapping shifts

- **Status:** Accepted
- **Date:** 2026-12-30

## Context

Only owners and managers could record time off or change a shift (ADR 0079). Staff asked by phone or in person, nobody saw how many days of leave someone had left, and swaps were agreed outside the system, so the rota was wrong. A trainer could add their own time off, which cancelled members' sessions at once with nobody asked.

## Decision

- **Time off has a kind:** annual, sick, unpaid or other. Each day off that the person would have worked is kept as a day of leave (`LeaveDay`), with the minutes of the shifts it took. It is fixed when the time off is given, so changing someone's week later doesn't change the past.
  - Days with no shift, and days the branch is closed, don't count. Someone with no week set counts every day but Sunday.
  - Time off from before this has no kind and takes no days.
- **What is left is worked out, never stored** (`LeaveBalances`). Owners set the annual days for everyone, starting at 16, and when the leave year starts: 1 January, Ethiopian New Year or 1 Hamle. Owners and managers may give one person another number, or extra days for one year, but managers not themselves.
- **Staff ask for time off, and nothing changes until it is approved** (`LeaveRequest`). Owners answer for everyone, and managers for the staff they manage. Before answering they see the working days and hours it takes, the annual days left, who else is off, and a trainer's sessions and classes. More than is left is allowed, with a warning, since the manager decides.
- **Trainers ask too.** They no longer add or remove their own time off, unless the gym doesn't use shifts, as nobody would answer there. Approving goes through `TrainersTimeOff`, which Training answers, so the two domains still don't use each other.
- **Swaps are between colleagues with the same role at the branch** (`ShiftSwap`). Staff ask one colleague to take a shift, exchange it for one of theirs, or offer it to everyone who could take it, when the first to agree gets it. The colleague agrees first, then someone who manages both approves, and only then does the rota change.
  - What the rota allows is checked when asked, agreed and approved: neither is off, works then already, or left the branch.
  - One whose shift started, moved or went has ended. That is worked out, never stored. A shift is in one open swap at a time.
  - Both days count as changed by hand, so making the rota again leaves them. The rota says who swapped with whom.
- **Staff pay suggests taking unpaid leave off a salary,** on its own line, to accept or leave. Leave booked ahead now counts in the month's rota; before, those shifts vanished from it, which made each hour of a salary worth slightly too much. Months already approved don't change.
- **The kind and the reason are private.** The person, owners and the managers who manage them see them. Colleagues see only that someone is off. A message about a request never says the kind.
- **Messages go to the inbox and by push, never by SMS,** so asking and answering doesn't use up a gym's texts (ADR 0084).

## Consequences

- **16 days is a starting number, not legal advice.** The labour law gives more for longer service, so each gym should check its own.
- **Hours, lateness and pay follow whoever works the shift** with nothing more to do, because a swap makes ordinary shifts.
- **Undoing a swap** is changing each person's day, as for any other change by hand.
- **Trainers can't cancel members' sessions alone any more.** One who is ill asks, and a manager approves from their phone.
- **A closed gym's reasons, kinds and notes are erased** (ADR 0048). Trainers' reasons weren't before, and are now.
- **Left out:** half days, days earned month by month or carried over by themselves, public holidays as leave, paying out unused days, rules for sick pay, swaps between roles, and swapping trainers' hours.
