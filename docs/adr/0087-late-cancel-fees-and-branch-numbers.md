# ADR 0087: Fees for cancelling late and not coming, and numbers for each branch

- **Status:** Accepted
- **Date:** 2026-12-30

## Context

A member who cancels late or doesn't come keeps a place someone else wanted. The gym couldn't charge for it: past the cancel time the app only refused, so the member called, or just didn't come. And a gym's numbers (ADR 0082) were the same at every branch, though a busy branch and a quiet one need different ones.

## Decision

- **Four fees, zero at first:** cancelling late and not coming, for classes and for training sessions. They are among the gym's numbers, up to 10,000 ETB, and count only at a gym that uses invoices.
- **A fee is an ordinary invoice, raised by itself,** due in 7 days. Messages, reminders, payment links, reports and the money log need nothing new, and an owner or manager forgives a fee by cancelling its invoice.
- **With a fee set, members can cancel late in the app** once they agree to the amount. The app sends back the amount it showed, and a different one is refused, so nobody pays a fee they didn't see. With no fee, a late cancel is refused as before.
- **At the desk, staff are asked whether to charge it,** yes to start with. Leaving it off is written in the money log.
- **A no-show is charged an hour after the mark,** so a mistake can be put right first. If a member is marked as having come later, an unpaid fee is cancelled by itself. One something is paid on is left to staff.
- **Nobody pays more than they were shown.** Each place and session keeps the fees in force when it was booked; if the gym's are lower by then, the lower one counts. Each is charged at most once, which the database makes sure of (`missed_fees`).
- **No fee when it wasn't the member's doing:** a place given from the waiting list after the cancel time, a class moved to another time, or a class or session the gym cancels. If the gym cancels a class someone already cancelled late, their unpaid fee is taken back.
- **Each branch can have its own** cancel times, fees and two door numbers (`BranchRules`). An empty one means the gym's. A class uses its branch's, training its pack's branch, and the door the branch being entered. Only owners change them.

## Consequences

- **The fee comes on top.** A late cancel still gives the class or session back, and a no-show still uses it up.
- **Places booked before the fees were set** never cost one.
- **No-shows more than 7 days old are never charged,** so a gym opened again after a long pause doesn't send a pile of old fees.
- **A training session marked a no-show can't be marked again,** as before, so staff cancel the invoice of a wrong one.
- **When a gym stops using invoices,** no fee is charged and late cancelling is refused again.
- **Left out:** some misses free before the first fee, blocking members who often miss, a fee for one class type or as a percentage, taking the fee from a card or wallet by itself, and other numbers for each branch.
