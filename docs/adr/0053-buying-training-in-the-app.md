# ADR 0053: Buying training in the app

- **Status:** Accepted
- **Date:** 2026-11-30

## Context

Members could see their personal training in the app (ADR 0052) but had to come to the desk to buy it or pay what they owed. Plans and memberships could already be bought and paid in the app through each gym's Chapa account (ADRs 0009, 0010 and 0013).

## Decision

### Buying a package

- **What the app lists.** `GET training-packages` lists the packages with the branches each is sold at and the trainers there.
- **Opening the purchase.** The member picks a branch and a trainer, and `POST training-packages/{id}/purchase` opens a Chapa link for the package's price.
- **Created when paid.** As with a plan, nothing is created until Chapa confirms the payment.
  - The training is then sold from the gym's today, with that trainer and branch.
  - It has no staff seller and is marked `sold_in_app`, as memberships bought in the app are.
  - It is logged with no staff member.
- **When it can't be sold any more.** If the member left, or the trainer no longer trains at the branch by then, the link is marked **refund needed**, as for a plan.
  - An archived package still sells, because the member paid for it.
- **One purchase at a time.** A member has one open purchase, plan or training (the `purchases()` scope and a unique index); starting another cancels the unpaid one.
- **Price.** The list price only: no discounts or promo codes on training yet.
- **Who is told.** The trainer gets **New client** (`staff_new_client`, the Training topic). The desk gets the usual online payment message, and the member the usual payment message.

### Paying what's owed

- **In the app.** `POST training/{id}/payment-link` pays the training's open link, or opens one for everything still due, as a membership's does.
- **At the desk.** Staff create a link from the training's page (**Create payment link**), text it (**Send by SMS**), or open one with `POST training-packs/{id}/payment-link`.
- **One open link** for each training.

### One payment links table

- **Five kinds of link.** A payment link pays what is owed on a membership or training, or buys a plan or a training package (with `trainer_staff_id`).
  - A check constraint keeps each link to the membership side or the training side.
  - A link buying training, once paid, names the training it created (`training_pack_id`).
- **What keeps working.** `settle()`, refunds needed, texting and checking work the same for every kind.
- **What Chapa shows.** Its page names a link as "10 sessions training" or "Monthly membership" (`PaymentLink::description()`).
- **In the panel.** The Payment links list names and filters every kind, and the training list filters what was sold in the app.

## Consequences

- **Selling without the desk.** Gyms sell training with nothing for the desk to do: the trainer hears of the new client and books the first session.
- **Changes since the purchase.** A trainer who leaves or moves branch between a member's checkout and Chapa's confirmation means a refund, which staff see as for a plan.

### Deferred

- Discounts, discount groups and promo codes on training.
- Choosing a first day later than today.
