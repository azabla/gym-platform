# ADR 0076: Refer a friend

- **Status:** Accepted
- **Date:** 2026-12-24

## Context

Most people who join a gym here come because a friend trains there. The desk hears "Hana told me about you" and has nowhere to write it, so nobody knows which members bring people, and gyms that promise something for it keep the promise from memory, or don't. Leads and the public sign-up page (ADR 0075) and codes for one member (ADR 0061) already hold most of what is needed.

## Decision

- **Who sent whom is kept on the friend.** `members.referred_by_member_id` with `referred_at`, and `leads.referred_by_member_id` for someone still asking. `Referrals`, in Memberships, is the only thing that records it.
  - The first member recorded stays, from lead to member; naming another is refused with the first one's name.
  - A friend is someone new: a phone that already had a real plan at the gym can't be sent, nor can anyone send themselves. Trials, free plans and plans sold to walk-ins aren't real plans.
- **Every member has an invite code**, six letters and digits without the ones people mix up, unique in the gym, and a link with it: `/join/{gym}?ref=CODE`. The desk can also name the member (**Sent by**, by code, name or phone) on a lead, when registering a member, and on a member's page until their first plan.
- **Each side gets a promo code of their own**, so prices, uses, discount figures and the members app work as they already do. Owners set both under **Gym setup > Gym settings**; with neither, refer a friend is off. They are kept in `referral_terms`, one row a gym, so a change is in the money log.
  - The friend's welcome code comes when they are registered as sent by someone: for a membership, for 30 days.
  - The member's reward comes when the friend's **first real plan is paid in full**: for memberships, training and class passes, for 90 days. A listener on `PaymentRecorded` gives it.
  - One code a side a friend, by a unique index, however many payments or plans follow.
  - Nobody at the desk gives these codes, so they have no staff member (`promo_codes.created_by_staff_id` may be empty) and name the friend instead (`referred_member_id`).
- **Messages.** The friend gets the ordinary message for a code of their own. The member gets `referral_rewarded`, by push, or SMS without the app; it says a friend joined, never which.
- **The sign-up page** says a member invited them, never which, and what they get. A wrong code, or one that can't be used, never stops a sign-up and isn't mentioned, so the page still tells nothing about who is a member.
- **Seeing it.** A member's page shows who sent them, their code and link, how many friends they sent and who joined, and the codes earned. The Members list and saved audiences have **Sent by a member**; owners and managers download **Friends sent by members** as a CSV, and the Leads CSV says who sent each.
- **The members app** gets `GET /me/gyms/{gym}/referrals`: the code, the link, what each side gets and counts, without names. The staff API takes `referral_code` or `referred_by_member_id` on leads and members, has the terms in the gym's settings, and `reports/referrals`.
- **Erasure.** Erasing a member clears their code and who sent them, and takes them off the friends and leads they sent.

## Consequences

- **Owners see who brings people**, and the reward is given by the system on the day it is earned.
- **A reward given stays given.** Voiding the friend's payment or cancelling their membership afterwards doesn't take the code back; staff can archive it under Promo codes.
- **A gym that turns it on later owes nothing for the past:** only a payment that completes a first plan while it is on gives a reward. Links shared while it is off still record who sent whom.
- **Made-up friends earn nothing:** the member's code needs a new phone number with a plan paid in full each time. Owners should still set a reward worth less than their cheapest plan, as free plans don't count but short ones do.
- **Left out:** rewards other than a promo code, such as free days, a limit on friends or a leaderboard, and sending invitations for the member.
