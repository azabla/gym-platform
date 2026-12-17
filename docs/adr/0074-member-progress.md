# ADR 0074: Member progress

- **Status:** Accepted
- **Date:** 2026-12-17

## Context

Trainers weigh and measure their members on paper or in their own phones, and members keep their numbers in other apps. Nobody at the gym can see how a member is doing over the weeks of their training, members can't see what their trainer recorded, and nothing tells a member when they reach what they were working towards.

## Decision

- **Measurements** (Training, `Measurement`): one row a day measured for a member, with any of a fixed set of measures (`Measure`): weight (kg), height (cm), body fat (%), muscle mass (kg), waist, chest, hips, arm and thigh (cm), and resting heart rate (bpm). Each measure has limits (weight 20 to 400 kg, heart rate 25 to 220, and so on) checked by the domain and by CHECKs on the table, and values are kept to the tenth (whole beats). There is a note, and who recorded it (`recorded_by_staff_id`, null when the member did). A measurement is refused with nothing measured, a value out of its limits, a day after the gym's today, or an archived member (`ProgressRefused`, with the field). A fixed set rather than measures a gym defines keeps charts, goals and the apps simple; a new measure is a new column.
- **BMI** is worked out, never stored: from the latest weight and the latest height on or before that day (`Measurement::bmiFrom()`, `bmi()`).
- **Goals** (`ProgressGoal`): a target for one measure, starting from its latest value, with an optional day to reach it by. One open goal a measure (a partial unique index). Recording a measurement at or past the target, in the goal's direction, marks the goal reached in the same transaction (`ProgressGoal::reachedBy()`), and announces `ProgressGoalReached`; the member is told by push (`progress_goal_reached`, under the training preference). A goal whose day passes is missed, but a later measurement can still reach it. Goals can be stopped; reached and stopped goals stay in the history. A goal is refused with nothing measured to start from, a target out of limits or already where the member is, a day already passed, or one already open for the measure.
- **Who sees and records them** (`MeasurementPolicy::track`): the member, in the app; owners; managers for members whose home branch is theirs; and trainers with a training pack (not cancelled) with the member. Receptionists and accountants don't: these are health figures, not desk or money ones. Staff delete an entry only if they recorded it, or as an owner or manager; members delete only their own entries.
- **In the panel**, a member's page has a **Progress** section for those staff: the latest of each measure with the change since the first, the BMI, the goals with how far there, and the recent entries, with a chart of each measure over time (an open goal's target drawn on it). The **Progress** actions record measurements, set and stop goals, and delete an entry. A training's page links to it.
- **APIs.** Members app: `GET progress`, `GET/POST measurements` (`?measure=` gives one measure's days, oldest first, for a chart), `DELETE measurements/{id}`, `GET/POST goals` and `POST goals/{id}/stop`. Staff: the same under `members/{member}/…`, with `DELETE measurements/{id}` and `POST progress-goals/{id}/stop`. Refusals are 422s on the field.
- **A member's data** (ADR 0049) includes `measurements.csv` and `goals.csv`, and erasing a member erases both (`ErasesPeople`).
- Photos are not part of this.

## Consequences

- **Trainers, members and owners look at the same numbers**, and a member hears when a goal is reached without anyone remembering to tell them.
- **Progress stays in Training** and knows only members and staff, so memberships, classes and money are untouched; a trainer sees a member's progress only while training them.
- **Health figures are kept to the few who need them**, and leave with the member's data or are erased with it.
- **The measures are fixed.** A gym that wants another one needs a migration, and progress photos would need their own storage and erasure.
