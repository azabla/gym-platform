# ADR 0061: Promo codes for one member

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

Promo codes (ADR 0030) are shared: anyone who knows NEWYEAR can use it. Gyms also want to make a personal offer, such as winning back a member who lapsed or apologising for a broken shower, without the code spreading on Telegram. Typing a discount at the desk (ADR 0007) works only at the desk, and the member has to be told separately.

## Decision

### The rule

- **Whose code it is.** `promo_codes.member_id` names the member a code was given to, with a composite foreign key so it can't name another gym's member. `note` keeps why it was given, for staff.
- **The check.** `PromoCode::refusalFor()` refuses anyone else: "This promo code is for another member." Every way of using a code goes through it: the desk, the staff API and the app. Otherwise it is a code like any other: dates, uses, what it covers, and the price from `Pricing::bestFor()`.
- **Giving one.** `PromoCode::giveTo()` gives a code that:
  - is used once, from today;
  - ends in 30 days unless another day is given;
  - covers plans, all training and all class passes unless told not to.

  Chosen plans or packages are set afterwards on the Promo codes form.
- **The code's text** is made up, such as `GIFT-7K2QXM`, without 0/O or 1/I, so it never carries the member's name and erasing a member leaves nothing personal in it.
- **Who may give one.** Owners and managers who work at the member's home branch (`PromoCodePolicy::giveTo`). The same roles change and archive the code.

### Telling the member

- **The event.** Giving a code announces `PromoCodeGivenToMember`, and `TellTheMember` sends `promo_code_given` (topic Announcements) with the code, the discount and the last day.
- **SMS.** It goes by SMS too when no phone is signed in to the members app as the member, since they'd otherwise never see it.
- **Paused gyms.** A paused gym sends nothing, as with every member message.

### Where it's done

- **Panel.**
  - The member's page has **Give a promo code**: the discount with a preview, the last day, what it covers, and a note.
  - **Promo codes** shows who a code is for, with the note, and has a **Who can use it** filter (`for_one_member`). The form shows the member.
- **Staff API.** `POST members/{member}/promo-codes` takes `discount`, `ends_on`, `covers_plans`, `covers_training`, `covers_class_passes` and `note`. Promo codes give `member` and `note`, and the list filters with `?for_member=`.
- **Members app.** `GET me/gyms/{gym}/promo-codes` lists the member's own codes they can still use, with what each covers. They are typed as `promo_code` like any other.

## Consequences

- **Personal offers that stay personal,** priced and logged like any code, and counted in the discount totals (ADR 0060) under promo codes.
- **Domains are unchanged.** Memberships announces the event; the message lives in `App\Notifications`.

### Deferred

- Giving the same offer to many members at once, such as everyone who lapsed last month.
- Chosen plans or packages from the member's page.
