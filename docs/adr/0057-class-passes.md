# ADR 0057: Class passes and drop-ins

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

Group classes (ADR 0055) were open only to members whose plan included them. Gyms also sell classes on their own: a card of ten classes, or a single class for someone who drops in. Without that, a member who only wanted Yoga needed a whole plan, and the gym had no way to take money for one class.

## Decision

### Pass types

- **What a pass type is.** A class pass type (`ClassPassType`) has a name, a number of classes (1 to 200), the days it is valid (1 to 366), and a price. A drop-in is a pass of one class.
- **What it covers and where it is sold.** It covers every class type or only chosen ones (`class_pass_type_class_type`). It is sold at every branch or only chosen ones (`branch_class_pass_type`), and is used for classes at those branches.
- **Where they are managed.** Owners and managers manage them under **Classes > Class passes**, like training packages. Prices go in the money log (`class_pass_type_priced`), and a type is archived, never deleted.

### Passes

- **What a pass is.** A class pass (`ClassPass`) is a pass type sold to a member at a branch. It runs from the gym's today for the type's days.
  - It keeps the classes and price it was sold with. What it covers and where it is used follow its type.
- **Selling at the desk.** **Sell class pass** on a member's page sells one, and its page takes payment, makes or sends a Chapa link, and refunds.
  - The roles that sell training sell passes; accountants also see them. Trainers don't.
- **Cancelling.** Owners and managers cancel a pass with a reason. It then owes nothing and books no more classes. Places already booked with it stay, and money paid is refunded the usual way.
- **The money log.** Sales and cancellations go in the money log (`class_pass_sold`, `class_pass_cancelled`).
- **Payments.** A payment pays for a membership, a training pack or a class pass, exactly one (`payments.class_pass_id`). `Payment::receive()`, `refund()`, `balanceOf()` and `paidFor()` take a pass, and what members owe includes their passes.
- **Members' passes.** **Classes > Members' passes** lists every pass with classes left, status (active, used up, expired, cancelled) and money.

### Booking with a pass

- **Which pass is used.** When no membership that day includes the class, the booking uses the member's pass that is not cancelled, running on the class's day, covers its class type, is used at its branch and has a class left. If several do, the one ending soonest is used. The plan always comes first.
- **Holding and using a class.**
  - A booked place holds one of the pass's classes (`class_bookings.class_pass_id`).
  - Cancelling within the 2-hour rule gives it back.
  - **Came** or **No-show** uses it. A pass is used up when all its classes are used.
- **The waiting list.**
  - Joining needs a class free on the pass, but holds none.
  - When a place frees up, the class is taken off the pass then.
  - A member with no class left by then is passed over and stays on the list, and the next member waiting gets the place.
- **Refusals.** "No valid membership or class pass that day includes this class at this branch", or "No class is left on the member's class pass".
- **Booking lists.** The class's bookings and **Bookings** show what each place was booked with, and **Bookings** filters it.

### The members app and the staff app

- **Pass types.** `GET class-pass-types` lists the passes on sale, with what each covers and where it is sold.
- **Buying.** `POST class-pass-types/{id}/purchase` (`branch_id`) gives a Chapa link. The pass is created once the payment is confirmed, from that day.
  - A member still has one open purchase at a time: a plan, training or a pass (`payment_links.class_pass_type_id`).
- **The member's passes.** `GET class-passes` lists the member's passes with classes left and money.
  - `POST class-passes/{id}/payment-link` pays what is owed on one (`payment_links.class_pass_id`).
- **The timetable.** Each class says what a booking would use (`books_with`), and each booking what it was booked with (`booked_with`).
- **Messages.** Payment messages open the pass (`class_pass_id`).
- **The staff app.** It sells, lists, cancels and takes money for passes (`class-pass-types`, `class-passes`, `/payments`, `/refunds`, `/payment-link`).

### Figures

- **The dashboard.** It shows class passes sold and money taken for them.
- **The daily closing.** It adds both for the branch.
- **Insights.** Revenue by plan names each pass.
- **Unchanged totals.** Every money total already counts pass payments, since they are payments.

### Dependencies

- **Billing depends on Classes** to take payments for passes, as it does on Training. No other domain depends on Classes.

## Consequences

- **Classes without a plan.** Gyms can sell classes to members whose plan doesn't include them, and take money for a single class.
- **Changes to a type.** Changing which classes or branches a type covers changes passes already sold. Its classes, days and price don't.

### Deferred

- Counting a class as a visit on a visit pack (ADR 0016).
- Discounts on training (ADR 0053) and on class passes.
- Telling a member when their pass is running low.
