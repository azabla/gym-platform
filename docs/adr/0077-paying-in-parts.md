# ADR 0077: Paying in parts

- **Status:** Accepted
- **Date:** 2026-12-24

## Context

A member can pay part of a membership, training or a class pass at the desk (ADR 0008), but nothing says when the rest is due. So nobody is ever late, no reminder goes out, and the desk chases what is owed from memory. Invoices have had due dates and reminders since ADR 0072; most of the money members owe isn't on invoices.

## Decision

- **An agreement is about one sale.** `PaymentAgreement`, in Billing, is for one membership, training pack or class pass, and has parts (`AgreedPart`): a day and an amount each, up to 12.
  - The parts add up to exactly what is owed when they are agreed, their dates go up, and none is before today. There are at least two, or one once something is paid ("the rest on the 7th").
  - A sale has one running agreement. Agreeing again replaces it for what is still owed; the old one is kept.
  - Owners and managers can end one with a reason. The money is still owed, with no dates.
- **What is paid or late is worked out, never stored,** as balances are (`AgreementStanding`). Payments fill the parts in order, whoever took them and however: at the desk, by a link or in the app. So nothing has to be matched to a part, and voiding a payment opens its part again.
  - A part is late from the day after its date while something is owed on it.
  - **Due now** is everything late or due today or, with neither, the next part. Without an agreement it is everything owed.
  - A cancelled sale owes nothing, so its agreement counts as ended.
- **The desk agrees within limits the owner sets** (`AgreementLimits`, under **Gym setup > Gym settings**): the most parts, and the most days until the last one. Every gym starts at 3 parts within 30 days; 0 parts leaves it to owners and managers.
  - The days count from when parts were first agreed for the sale, and once a part is late only owners and managers can agree new dates. So the desk can't keep pushing a date on.
  - Every agreement, its end and every change of the limits is in the money log. One past the limits is flagged.
- **A late member is let in,** and the desk is told what is late, on the panel and in the staff app's check-in answer. Trainers aren't told, as they see no money, and the door screen doesn't show it, as other members can see that screen.
- **Messages.** The member is told what was agreed, then reminded 3 days before a part is due, on the day and 3 days after, by push, or SMS without the app. They join the hourly running-low job (ADR 0059), once each.
- **Following up.** **Money > Agreed parts** lists every agreement. The dashboard has **Late parts**, the Members list and saved audiences have **Late with a part**, the **Late parts** CSV is a list to call, and Members who owe says what is late and due next.
- **In the members app** a membership, training and a class pass show their parts and what is due now, and the home screen the next part. The member pays what is due now or all of it (`pay`). Choosing the other cancels their own unpaid link and opens a new one; a link staff made stays.

## Consequences

- **The desk knows who is late and by how much**, and most members are reminded before anyone has to call.
- **Selling hasn't changed.** A sale without an agreement works as before: it is owed in full, with no dates, and is never late.
- **Any payment counts towards the first part not paid.** A member can't choose to pay the last part and leave the first late.
- **A member can cancel any unpaid link they opened themselves.** The database allowed that only for a link to buy a plan, so changing an unpaid purchase of training or a class pass failed; that is fixed with it.
- **Left out:** turning a late member away, late fees, charging on the day by itself (Chapa keeps no cards here), buying in parts in the app, where the first payment is the full price, parts on an invoice, which has its own due date, and one agreement for several debts.
