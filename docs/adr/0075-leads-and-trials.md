# ADR 0075: Leads and trials

- **Status:** Accepted
- **Date:** 2026-12-24

## Context

People who ask about joining, at the desk, by phone or on social media, are written on paper or not at all. Nobody knows who was called back, who asked twice or which of them joined. Gyms let people try a day free, but that day is in no system, so the door turns them away and the same person can try again and again. And there is no way to ask about joining without calling or coming in.

## Decision

- **A lead isn't a member.** `Lead` and its history, `LeadNote`, live in Memberships, apart from members, so member counts, messages and reports are untouched. A lead has a name and phone, an optional email and branch, a source (`LeadSource`), what they want, who follows them up and on which day, and a status: new, contacted, trial, joined or lost.
- **One open lead a phone in a gym** (a partial unique index). Asking again adds to the open lead's history, and a lost lead who asks again is reopened. Someone with a membership today is refused.
- **Following up is by hand.** Staff log calls, visits and notes, and set the next day; nothing is sent to a lead by itself. A **Text** staff type goes by SMS and is kept in the history. Leads due today or before are on the dashboard and counted in the menu.
- **Trials are free memberships.** A plan marked for trials (`plans.for_trials`) is free and not sold to walk-ins (a CHECK), and is never on sale at the desk or in the app. `Lead::startTrial()` registers the lead as a member and gives them that plan from today, so the desk, the door and the members app work as for anyone. One trial a phone, ever, counted over leads and memberships.
- **Joining is noticed, not typed.** When a member, by link or phone, gets a membership that isn't a trial, however it was sold, `Membership` marks their lead joined in its own transaction (`Lead::joinedWith()`). A membership brought in by an import doesn't.
- **Who works with leads** (`LeadPolicy`): owners, and managers and receptionists for leads at their branches and those who named none. Trainers and accountants don't. Owners and managers download the CSV; only owners erase a lead at once.
- **A public sign-up page** for each gym, `/join/{gym}`, in the gym's language or the other one: name, phone, branch when there are several, what they want, and a box to agree to be contacted. Its link is in **Gym setup > Gym settings**.
  - A sign-up is a lead to follow up today, and the staff who work with leads at that branch get `staff_new_lead` (the Leads topic). The message doesn't name the person, so no inbox keeps the name of a lead that is erased.
  - Everyone gets the same answer in the same time, members too, so the page doesn't tell who is a member.
  - Five sign-ups an hour from one IP address, and a field people don't see that catches programs. A paused or closed gym's page says sign-up is closed.
- **Figures.** New leads, trials, joined and the share of the period's new leads who joined, on the dashboard and in its API, and a Leads CSV with the days each took to join.
- **Staff API:** `leads` (list, add, one, change), its `notes`, `trial`, `lost` and `reopen`, and `reports/leads`. Refusals (`LeadRefused`) are 422s on the field.
- **Erasure.** `leads:erase-stale` erases leads that never joined 12 months after anything last happened to them, every day, for paused gyms too: keeping someone's details doesn't wait for the gym. A joined lead is erased with its member, and a closed gym's leads with the gym (`ErasesPeople`).

## Consequences

- **The desk sees who to call each day**, and owners see which sources bring people who join.
- **A trial member is a real member**, so someone who tried and never joined stays in the members list with an ended membership, and is erased as members are.
- **People on one shared address**, such as the gym's own Wi-Fi, share the five sign-ups an hour; the desk adds the others.
- **The page's link has no QR image**, as no package draws one; a gym can make one from the link.
