# ADR 0080: Staff pay

- **Status:** Accepted
- **Date:** 2026-12-25

## Context

Gyms record who worked and for how long (ADR 0079) and what trainers earned for sessions (ADR 0052). They still worked out salaries on paper and typed each one as an expense, and nothing told a staff member what their pay was made of.

## Decision

- **A domain of its own, `Payroll`,** which knows gyms, staff and Billing, where the expense is recorded. No other domain depends on it. Hours and session earnings reach it through `WorkedHours` and `SessionEarnings`, wired in `AppServiceProvider`, so Payroll, Shifts and Training never use each other.
- **What someone is paid** (`PayTerms`) is a monthly salary, an hourly rate or their sessions only, kept from the month it starts. A change starts on the 1st; someone's first pay may start any day. Session earnings come on top of either. A salary for part of a month is in proportion to its calendar days.
- **A month's pay is worked out until it is approved, then fixed** (`MonthPay`, `PaySheets`). Before that only what people typed or decided is kept.
  - Counted by itself: the salary, or hours at the rate, and sessions.
  - **Suggested, and counted only once a person accepts or changes it:** shifts missed and minutes late or gone early (an hour of a salary is worth its share of the hours on that month's rota), extra hours (at 150% to start with; owners change it), and what is due of an advance. If the hours change after a decision, it is suggested again.
  - Typed, with a reason: additions, taxed or not, and deductions.
  - What changes in a month after its approval, such as a session marked late or a time corrected, is suggested in the next one. So nothing is lost, and a month can be paid before its last day.
- **The accountant prepares, an owner approves.** Accountants set and prepare pay for anyone but owners and themselves; one of some branches does so only for people whose branches are all theirs. An owner approves the amount they were shown: if it changed since, nothing is approved. They can send it back until it is paid. Taking more than a third of the pay off needs a tick that the person agreed in writing, and pay never goes below zero.
- **Income tax and pension are optional,** off to start, for the gym and then per person. The rates are in the code by the month they start (`IncomeTax`, `Pension`), so a change in the law is one new table for every gym and past months keep theirs.
  - Tax: 0% up to 2,000 ETB, then 15, 20, 25, 30 and 35% above 4,000, 7,000, 10,000 and 14,000, on the pay before pension.
  - Pension: 7% from the person and 11% from the gym, on pay for normal hours: not on sessions, extra hours or additions.
  - **An accountant must confirm the pension before a gym turns it on.** Our sources are summaries, not the proclamation's own text, and differ on what it is worked out on and whether it has a ceiling. The setting says so.
- **Advances** (`SalaryAdvance`) are given by an owner and taken back over 1 to 12 months. What is left is worked out, never stored, and suggested in full in the month someone leaves.
- **Paying records one expense, once,** of the Salaries category, the day the money left. An advance is its own expense that day, so the month's records only what is paid out. Income tax and pension are Taxes expenses when they are recorded as paid over.
  - **The expense is the whole gym's and names nobody.** Managers see their branches' expenses, and would read a colleague's salary there.
  - Undoing a payment, by an owner with a reason, voids the expense; it can't be voided, changed or recorded any other way.
- **Trainer pay (ADR 0052) stays for rates and earnings.** Its **Record pay** is refused for a trainer from the month their staff pay starts, so sessions aren't paid twice.
- **Who sees what.** Owners everyone's, accountants that of the people above, and everyone their own months once paid, in **My pay**, with a payslip to print. Managers never see pay, and a platform support visit neither: its abilities have names of their own, left out of `SupportAccess::ABILITIES_TO_SEE`. Managers no longer see the whole gym's spending in the money log either, which used to give it away.
- **Messages,** a topic staff can turn off (**Pay**): the owners when the first pay of a month waits for them, not for each person, and someone when they are paid or given an advance. They never say how much, as they can show on a locked phone.

## Consequences

- **The month's figures follow the rota.** With no rota nothing can be suggested for missed or extra hours, and a salary is paid whole.
- **A branch's profit leaves salaries out,** as it does other whole-gym costs (ADR 0047). The gym's own profit has them.
- **A gym that already records salaries as expenses would count them twice.** The page warns of a repeating Salaries expense, and of one that names the person in the month; it stops neither.
- **When the tax bands or pension change, the code needs a new table** before the first month they apply to is approved.
- **Left out:** bank files and paying through Chapa; bank account and tax numbers; allowances that repeat by themselves; severance and leave pay; other rates for nights, rest days and holidays; and months of the Ethiopian calendar. Preparing pay and giving advances aren't in the staff API.

## Sources

Read in December 2026: the [income tax bands](https://taxsummaries.pwc.com/ethiopia/individual/taxes-on-personal-income) and [deductions](https://taxsummaries.pwc.com/ethiopia/individual/deductions) as PwC gives them, a [summary of the private pension](https://www.2merkato.com/articles/labour-law/455-private-organization-employees-pension-in-ethiopia), and one of the [third of the pay that may be taken off](https://dmethiolawyers.com/?p=298) under Labour Proclamation 1156/2019.
