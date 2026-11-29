# ADR 0048: Admin safety and fair pauses

- **Status:** Accepted
- **Date:** 2026-11-28

## Context

The admin panel (ADR 0042) can pause any gym and sees every gym's figures, but it was guarded by a password alone. ADR 0042 deferred three things the platform now needs before more gyms join:

- **Two-factor sign-in.** Admins signed in with a password only.
- **Support access.** When a gym calls for help, an admin had no way to see what its staff see. The only way was to ask for screenshots or a password, which nobody should share.
- **Closing a gym.** There was no way to close a gym for good, and nothing said what happens to its members' data when it leaves.

Pauses also had a fairness problem (deferred in ADR 0043): members lost the days their gym was paused, though they had paid for them.

## Decision

### Two-factor sign-in for admins

- **How it works.** The admin panel uses Filament's own authenticator-app codes, with no new packages: `pragmarx/google2fa` was already installed. A code is required for every admin. One without an app is sent to set it up before anything else, and gets 8 one-time recovery codes.
- **Storage.** The secret and recovery codes are stored encrypted on `users` and hidden from every serialisation.
- **Managing it.** An admin manages their app and codes on their own page (`/admin/profile`), which has no email field, as admins sign in with their phone.
- **A lost phone.** `php artisan platform:admins reset-2fa --phone=…` forgets an admin's app; they set up a new one on their next sign-in.

### Support access

- **Opening it.** **Open support access** on a gym's admin page asks why, starts a `SupportVisit` for 1 hour and opens the gym's staff panel. An admin already visiting the gym carries on with that visit. It works on a paused or closed gym too, as that is often when a gym needs help, but not on an erased one.
- **What the admin sees.** The staff panel as an owner would see it. The admin acts as an owner record that is never saved, and no staff record is created.
- **Read-only, twice over:**
  - a `Gate::before` refuses every ability except `viewAny`, `view`, `export`, `seeEveryones` and `see-insight`;
  - `ReadOnlyDuringSupport` runs each request of the visit in a read-only database transaction that is rolled back. A write that slips past a policy fails instead of saving.
- **On the page.** A banner on every page says until when, with **End support access**. Ending it, or the hour running out, signs the admin out of the staff panel and sends them back to the gym in the admin panel.
- **Always through the code.** Password sign-in to the staff panel still needs a real staff record, so a visit always goes through the admin's two-factor code.
- **Owners are told.** They hear at once by inbox, push and SMS, day or night and even while paused, with the admin's name, the reason and until when. This is the new `PlatformSupport` topic, which owners don't choose. They see every visit under **Gym setup > Support visits**, and the admin's gym page lists them too.
- **What changes.** This replaces ADR 0042's "being an admin gives no way into a gym's panel": there is now one way in, and it is logged, read-only and limited in time.

### Fair pauses

- **The event.** Resuming a paused gym announces `GymResumed`, with the gym's first and last paused days: from the day it was paused through yesterday. A gym resumed the day it was paused announces nothing.
- **The extension.** A listener extends every membership the pause fell within by the paused days it had (`Membership::extendForPause()`). Each member's memberships are taken oldest first, so one queued after another moves once and is then out of the pause.
- **What gets it.** Cancelled memberships are left alone. Memberships that ended during the pause get their days back.
- **Logged and told.** Each extension is logged in the money log (ADR 0046) with no staff member named, and the member is told the new end date in their language.
- **Every kind of pause.** This applies to admin pauses, unpaid-bill pauses and reopened closures.
- **Before resuming.** The **Resume** form says how many days the gym was shut and how many memberships will be extended.

### Closing a gym

- **Closing.** **Close gym** asks why, and for the gym's address typed to confirm. The gym gets a pause with the new cause `SuspensionCause::Closed`, so everything a pause stops is stopped. On top of that:
  - the APIs answer `403 GYM_CLOSED`, and `/me` marks the gym `closed`;
  - the platform no longer bills it.
- **Closing a paused gym.** The pause becomes the closing, from the day the gym was paused.
- **The 90 days.** `erase_on` is 90 days on. Until then:
  - the owners can still sign in, to a page that downloads the gym's members, memberships, payments and expenses as CSV, since it opened (`/closed-gym/{gym}/{file}`), while other staff are refused;
  - an admin can **Reopen gym**: nothing was erased, and memberships get their days back as for any pause.
- **Owners are told** by every way when the gym closes, and again a week before the erase date.

### Erasing

`gyms:erase-closed` runs daily at 02:30. On a closed gym's erase date, in its own today, it does the following:

- **Marks it erased first.** It can't be reopened after this. The money log's trigger now lets an erased gym's entries go, and only those: they name people.
- **Members.** Their names, phones, emails, birthdays, emergency contacts and photos are erased, and they are archived. Imported CSV rows are deleted, QR credentials revoked, and their inbox messages deleted.
- **What staff wrote.** Expense payees, references, notes and receipts go, and cash count notes too. Staff records end.
- **Accounts.** Staff and members who belong to no other gym, and aren't admins, have their accounts anonymised and every sign-in ended.
- **What stays.** Memberships, payments, expenses, plans and the gym itself stay, as amounts, dates and plans with no one named, for the platform's records and figures. The gym shows as **Erased**.

## Consequences

- **A stolen admin password isn't enough.** It needs the admin's phone too, and a lost phone takes a shell command to recover.
- **Admins can help a gym without its password.** They can't change anything, and its owners always know.
- **Members don't lose days to a pause,** whatever its cause. The extension is logged and told.
- **A gym can leave cleanly.** It gets 90 days to change its mind or take its data. After that its people are forgotten, but not the money.
- **Erasure is in one place.** Its table updates live in one command rather than in each domain. A new table holding personal data must be added there, and to this ADR.

### Deferred

- Support access that can make changes, with each change logged.
- Erasing one member on request (the next piece: member data and cleanup).
- Telling a paused gym's members by SMS, and a pause's own reason shown to staff.
- Two-factor sign-in for gym owners.
