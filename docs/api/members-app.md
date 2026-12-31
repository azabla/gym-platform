# Members app API

The contract between the backend and the members app (Volt). Where this file and the Volt doc disagree, this file wins. Decisions behind it: ADR 0010 (sign-in, memberships, paying), ADR 0011 (check-ins and QR codes), ADR 0012 (notifications), ADR 0013 (buying a membership) and ADR 0014 (the home screen).

Every endpoint's fields and answers are also in the generated API docs at `/docs/api`, for staff signed in to the panel (ADR 0021). This file covers what code can't show: the QR format, reason codes at the door, push data and how the pieces fit together.

## Conventions

- **Base URL:** `/api/v1`. Send `Accept: application/json` on every request, and `Authorization: Bearer <token>` once signed in.
- **The gym is in the path,** by its slug: `/me/gyms/{gym}/…`, for example `/me/gyms/demo-gym/memberships`. There is no gym header.
- **IDs are numbers,** except a QR credential's `credential_id`, which is a ULID because GQ1 puts it in the code.
- **Responses** wrap their body in `data`. Lists are paginated, 25 a page, with Laravel's `links` and `meta` (`?page=2`).
- **Money** is an object: `{"amount_minor": 150000, "currency": "ETB", "formatted": "1,500.00 ETB"}`. Show `formatted`, compute with `amount_minor`.
- **Dates** are `YYYY-MM-DD`, in the gym's time zone. **Times** are ISO 8601 with an offset.
- **Phone numbers** can be typed any common Ethiopian way (`0922 34 56 78`, `+251922345678`); they come back as `+251922345678`.
- **Errors:**
  - `401` not signed in, or the token was revoked;
  - `404` for anything the member can't see: an unknown gym, a gym where they aren't a member, or another member's record. The app can't tell these apart, on purpose;
  - `403` with `"code": "GYM_PAUSED"` on a gym's routes when the platform has paused that gym: show its `message` ("ask at the gym") instead of the gym's screens. The gym stays in `GET /me/gyms`, with `paused: true` (ADR 0043);
  - `403` with `"code": "GYM_CLOSED"` when the gym has left the platform for good: say it is no longer in the app. It is marked `closed: true` (and `paused: true`) in `GET /me/gyms` (ADR 0048);
  - `403` with `"code": "NOT_IN_PACKAGE"` when the gym no longer offers something in the app, such as buying a class pass: show its `message` ("ask at the gym") and refresh `GET /me/gyms`, whose `features` say what to show (ADR 0081);
  - `422` with `message` and `errors` per field;
  - `429` too many requests, with `Retry-After`.

## Signing in

| Request | Answer |
|---|---|
| `POST /auth/sms-codes` `{"phone": "0922 34 56 78"}` | `202` `{"message": "If this number is registered at a gym, a code is on its way by SMS."}`, the same for every number |
| `POST /auth/sms-tokens` `{"phone": "0922 34 56 78", "code": "123456", "device_name": "Tigist's Pixel 7"}` | `201` `{"data": {"token": "…", "user": {"id", "name", "email", "phone"}}}`; `422` on `code` if wrong or expired |
| `DELETE /auth/tokens/current` | `204`. Signs out this phone and revokes its QR credential. |
| `GET /me/devices` | `200` `{"data": [{"id", "name", "app": "members" or "staff", "last_used_at", "signed_in_at", "current": true/false}]}`: every phone signed in as this person, the most recently used first (ADR 0046) |
| `DELETE /me/devices/{id}` | `204`. Signs that phone out and revokes its QR credential, say when it was lost; `404` for another person's |

- A code is 6 digits, works for 10 minutes and 5 tries, and only the newest one works.
- Send `Accept-Language` (`am` or `en`) with `POST /auth/sms-codes`: the code's SMS is written in it, English otherwise.
- Limits: a code a minute and five an hour for each number; five sign-in tries a minute.
- There is no self-registration: staff register members at the gym, and the member signs in with that phone number.
- One token per phone. Keep it in secure storage.
- **A token unused for 90 days expires** (30 days for the staff app): the next request gets `401` and the member signs in again with a new code. Every request moves the time on, so a member who opens the app now and then stays signed in (ADR 0046).

## Home screen

`GET /me/gyms/{gym}/dashboard` gives everything the home screen shows, in one call:

- `membership`: the membership at a glance, as in a membership (below), with `frozen_until` when a freeze covers today, or `null`;
- `next_membership`: the one already bought or sold to follow it, or `null`;
- `recent_check_ins`: the last 5 visits, as in `GET check-ins`;
- `balance_due`: what the member owes at the gym;
- `next_part`: the first part still to pay of what they agreed to pay in parts (ADR 0077), or `null`: `for` (such as "Monthly"), `membership_id`, `training_pack_id` or `class_pass_id` (the others `null`), `due_on`, `owed`, `status` (`late`, `due_today` or `upcoming`) and `due_now`, what to pay on it today;
- `open_payment_link`: an open link to pay or to buy, or `null`;
- `unread_notifications`: the inbox's unread count.

The membership has `visits_remaining` for a visit pack (ADR 0016). Volt's `grace_ends_on` isn't there: grace periods don't exist yet.

## Gyms and memberships

| Request | Answer |
|---|---|
| `GET /me/gyms` | Every gym where the phone number is a member: `slug`, `name`, `paused` (the platform paused the gym: its routes answer `403 GYM_PAUSED`), `closed` (it left the platform for good: `403 GYM_CLOSED`), `member` (`id`, `full_name`, `photo_url`, `home_branch`), `membership` at a glance (`id`, `plan`, `status`, `starts_on`, `ends_on`) or `null`, `balance_due` there, and `features`: which of `classes`, `training`, `progress`, `invoices`, `online_payments` and `offers` to show at this gym (ADR 0081). Hide the tabs and buttons of the others. One is listed while the member may still use what they have, even when nothing new is sold |
| `GET /me/gyms/{gym}/memberships` | The member's memberships, newest first |
| `GET /me/gyms/{gym}/memberships/{id}` | One membership |
| `POST /me/gyms/{gym}/memberships/{id}/freezes` | Freeze it: `starts_on` (optional, today when left out, never in the past), `ends_on` and an optional `reason`. `201` with the membership as it is now (new `ends_on`, `freeze_days_left`, `freezes`). `422` on `starts_on` or `ends_on` with the reason, for example "A freeze can start today at the earliest." or "This membership can be frozen for 4 more days."; a plan without freeze days answers "This membership has no freeze days left." (ADR 0026) |
| `POST /me/gyms/{gym}/memberships/{id}/freezes/{freeze}/end` | End a freeze going on or still to come, early. `200` with the membership as it is now. `422` on `freeze` when it has already ended. |
| `GET /me/gyms/{gym}/branches` | The gym's branches, by name, each with its `opening_hours` and `closures` |
| `GET /me/gyms/{gym}/payments` | Receipts, newest first |
| `GET /me/gyms/{gym}/payments/{id}` | One receipt |

**A membership:** `id`, `plan` (`id`, `name`), `status` (`upcoming`, `active`, `frozen`, `expired` or `cancelled`), `starts_on`, `ends_on` (both included), `price`, `amount_paid`, `balance_due`, `due_now` and `parts` (see Paying in parts), `valid_at_all_branches`, `branches`, `visits_remaining` (visits free on a visit pack, those held by booked classes taken away, or `null` when there is no limit), `visits_held` (visits held by classes booked through the plan; ADR 0063), `freeze_days_allowed`, `freeze_days_used`, `freeze_days_left`, `freezes` (`id`, `starts_on`, `ends_on`, `days`, `frozen_in_app`), `cancelled_at`, `open_payment_link`, and for a change of plan (below) `changed_to`, `changed_from`, `unused_value` and `left_to_refund`. Offer **Freeze** when `freeze_days_left` is above 0 and the membership isn't cancelled or expired, and **End freeze** on a freeze whose `ends_on` is today or later.

**A change of plan** (ADR 0078) is made at the desk only. The old membership ends the day before, or is `cancelled` when it had no day before the change, and the new one starts for its full length. `changed_to` on the old one and `changed_from` on the new one give the other (`id`, `plan`, `starts_on`, `ends_on`), otherwise `null`. On the old one `unused_value` is what the part not used was worth (`null` unless it was changed), taken off what they owe for it, and `left_to_refund` is money the gym still has to give back, nothing for most. Show the old one as "Changed to 3 Months", not as expired or cancelled.

**A receipt:** `id`, `receipt_number`, `type` (`payment` or `refund`), `amount`, `method` (`cash`, `telebirr`, `cbe_birr`, `bank_transfer`, `chapa`, or `brought_in` for money paid before the gym joined the platform, recorded when it imported its members: show it as "Paid before", or `plan_change` for money moved between plans when the plan changed (ADR 0078): a `refund` on the old membership and a `payment` on the new one, no new money: show it as "Moved from your last plan"), `reference`, `paid_on`, `branch`, `membership` (`id`, `plan`) or `null`, `training_pack` (`id`, `package` with `id` and `name`) or `null` (a payment is for one of the two, ADR 0052), `voided`.

**A branch:** `id`, `code`, `name`, `address`, and in the branch list `opening_hours`: a list of `weekday` (1 is Monday, 7 is Sunday), `opens_at` and `closes_at` (`"06:00"`, in the gym's time zone). An empty list means always open; once a branch has hours, a weekday not listed is closed. A `closes_at` earlier than `opens_at` means after midnight: Friday `18:00`–`02:00` is open until 02:00 on Saturday, so show it as "18:00–02:00 (next day)".

**A branch's `closures`** are the days, from today to 60 days ahead, when it is closed or keeps other hours (ADR 0037): a list of `id`, `branch_id`, `starts_on`, `ends_on` (both included), `reason` (such as "Timket"), `opens_at`, `closes_at`, `repeats_yearly` (it comes back every year on the same Ethiopian date) and `ethiopian_date` (the Ethiopian day and month it starts on, such as "Tir 11"). When `opens_at` and `closes_at` are `null` the branch is closed all day; otherwise it is open only those hours on those days, whatever its weekly hours say. Show them with the branch, soonest first.

### My photo

| Request | Answer |
|---|---|
| `PUT /me/photo` (multipart, the file as `photo`) | `204`. The photo is kept at every gym where the phone is registered. JPEG, PNG or WebP, up to 5 MB, at least 200 px wide and high; otherwise a `422` on `photo`. |
| `DELETE /me/photo` | `204`. The photo is taken away at every gym. |

- **What is kept.** The server keeps a 512 px square cut from the centre, upright, without the photo's location. Send the picture as taken; there is no need to crop it.
- **`photo_url`** (on `member` in `GET /me/gyms`) is a link that works for **10 minutes**, or `null`. Load it when showing the screen; never store it.
- **The desk can also take or replace the photo** (ADR 0036).

**A visit pack** allows a number of visits within its dates. A visit is a day, where the gym is, with a check-in that let the member in: coming back the same day, at any branch, uses nothing.

## Paying

| Request | Answer |
|---|---|
| `POST /me/gyms/{gym}/memberships/{id}/payment-link` | The open link for what is due: `200` if staff already opened one, `201` if created. Optional body `{"pay": "due_now"}` or `{"pay": "all"}` (see Paying in parts). `id`, `status`, `amount`, `checkout_url`, `membership_id`, `created_at`, `settled_at`, `payment`. `422` when the gym doesn't take online payments yet, nothing is due, or the open link asks for more than is now due (the member is told to ask the gym). |
| `GET /me/gyms/{gym}/payment-links/{id}` | The link as it stands |
| `POST /me/gyms/{gym}/payment-links/{id}/check` | Asks Chapa now, after the member comes back from Chapa's page. Ten a minute. |

Open `checkout_url` in a browser tab or web view. A link's `status` is `pending`, `paid`, `cancelled`, `refund_needed` (paid when nothing was due any more; the gym gives the money back) or `refunded` (the gym has given it back, ADR 0031); once `paid`, `payment` has the receipt number.

While a link is `pending` it also has `return_url`: Chapa sends the member there after paying, to a page that points back to the app. Close the checkout when it is reached, then `POST payment-links/{id}/check`; reaching it proves nothing about the payment (ADR 0022).

### Paying in parts

A member and the desk can agree to pay what is owed on a membership, training or a class pass in parts (ADR 0077). It is agreed at the desk only. All three have:

- `parts`: in order, `[]` when none are agreed. Each has `number`, `due_on`, `amount`, `owed` (what is still to pay of it) and `status`: `paid`, `late`, `due_today` or `upcoming`. Payments fill the parts in order, however they are made.
- `due_now`: what to pay today: everything late or due today or, with neither, the next part. With no parts it is all of `balance_due`.

When `parts` isn't empty and `due_now` is less than `balance_due`, offer both: **Pay what is due now** and **Pay all of it**. The three `payment-link` requests (`memberships`, `training` and `class-passes`) take the choice as `pay`:

- `due_now` or `all` gives a link for that amount (`201`), or the open one when it already asks for it (`200`). When the member's own open link asks for another amount, it is cancelled and a new one opened, so show the amount of the link in the answer.
- A link staff made is always given as it is (`200`), whatever `pay` says.
- Without `pay`, nothing has changed: the open link as it is, or a new one for everything due.
- Anything else is a `422` on `pay`.

## Buying a membership

| Request | Answer |
|---|---|
| `GET /me/gyms/{gym}/plans` | The plans the member can buy: those on sale at their home branch, cheapest first. `id`, `name`, `description`, `price`, `price_with_code`, `your_price`, `your_discount`, `duration` (`count`, `unit`), `freeze_days_allowed`, `valid_at_all_branches`, and `starts_on` and `ends_on` if bought now. With `?promo_code=NEWYEAR`, `price_with_code` is the plan's price with the code, or null where the code doesn't apply; without a code it is null. `422` on `promo_code` when the code doesn't exist, hasn't started, has ended, is used up or the member has used it, with the reason to show. |
| `POST /me/gyms/{gym}/plans/{plan}/purchase` | Optional body `{"promo_code": "NEWYEAR"}`. `201` with a payment link (`id`, `status`, `amount`, `list_amount`, `promo_code`, `checkout_url`, `plan`, `membership_id: null`); with a code, `amount` is the price with it and `list_amount` the plan's price, otherwise `list_amount` and `promo_code` are null. `200` with the same link if asked again for the same plan and code. `422` on `chapa_account` when the gym doesn't take online payments, on `plan` when the plan isn't sold at the member's branch, or on `promo_code` when the code can't be used for this plan, including one that would make it free ("Show it at the desk"). |

- Open `checkout_url`. When the member comes back, `POST payment-links/{id}/check`. Once `status` is `paid`, `membership_id` is the new membership and `payment` has the receipt.
- **Nothing is created until it's paid.** The new membership starts the day after the member's last one ends, or today if it has ended, at the price shown when they started buying.
- **One purchase at a time:** choosing another plan, or another code or none, or buying training, cancels the unpaid link and opens a new one.
- **Payment links for training** (ADR 0053) also have `training_pack_id`, `training_package` (`id`, `name`) and `trainer` (`id`, `name`), each `null` when not for training.
- **Payment links for class passes** (ADR 0057) also have `class_pass_id` and `class_pass_type` (`id`, `name`), each `null` when not for a pass.
- **Payment links for invoices** (ADR 0071) have `invoice_id`, `null` when not for an invoice.
- **Promo codes (ADR 0030):** let the member type a code on the plans screen, show `price_with_code` beside `price`, and send the same code when buying. Codes ignore capitals and spaces. A code that ends while the member is paying is still honoured.
- **Codes for one member (ADR 0061):** `GET /me/gyms/{gym}/promo-codes` lists the codes the gym gave this member that they can still use, soonest ending first: `id`, `code`, `discount`, `starts_on`, `ends_on`, `covers_plans`, `training_cover`, `class_passes_cover`. Offer them on the buying screens; they are sent as `promo_code` like any code. Anyone else typing one gets a `422` on `promo_code`: "This promo code is for another member."
- **Refer a friend (ADR 0076):** `GET /me/gyms/{gym}/referrals` gives `on`, the member's `code` and `link` to share, `you_get` and `friend_gets` (each `{"discount": "300" or "10%", "days"}`, or `null` for nothing), with `link` `null` where the gym has no sign-up page (share the code alone), and `friends` (`sent`, `joined`, `rewarded`: counts, no names). Offer it only while `on` is true: show what each side gets and a share button with the link. The friend signs up on the gym's page or says the code at the desk. The member's code comes when the friend has paid for a first plan in full, with the `referral_rewarded` push; both sides' codes are in `GET /me/gyms/{gym}/promo-codes`.
- **Discount groups (ADR 0032):** a member the gym puts in a group (such as Student) pays less. Show `your_price` beside `price` when it isn't null, with `your_discount.name` ("Student", or the code); `your_discount.source` is `discount_group` or `promo_code`. With a code, `your_price` is the better of the code and the group, never both. Buying charges `your_price`. A plan the group makes free is a `422` on `plan` ("Get it at the desk").
- A membership bought this way has `sold_in_app: true`.

## The QR code

### The credential

| Request | Answer |
|---|---|
| `POST /me/gyms/{gym}/access-credential` | `201` `{"data": {"credential_id": "01K7Z3M6Q8V2N4R5T9W1X0Y2AB", "algorithm": "GQ1", "status": "active", "revoked_reason": null, "issued_at": "…", "secret": "<base64 of 32 bytes>"}}`. Ten a minute. |
| `GET /me/gyms/{gym}/access-credential` | This phone's latest credential for the gym, without `secret`: `status` `active`, or `revoked` with `revoked_reason` (`replaced` or `signed_out`). `404` when this phone has none. |

- **The secret is shown once.** Keep it in secure storage, for each gym. If it's lost, issue a new credential.
- **One phone per member:** issuing a credential revokes the member's previous one, on any phone (`replaced`). The app should call `GET` when it opens, and issue a new one when it finds its credential revoked.
- **Signing out** revokes the credential issued under that sign-in (`signed_out`).
- An expired membership doesn't revoke the credential; the scan is denied with a reason instead.

### GQ1

```
step    = floor(unix_seconds / 30)
day_key = HMAC-SHA256(secret, "GQ1-DAY|" + floor(step / 2880))
code    = uppercase hex of the first 8 bytes of HMAC-SHA256(day_key, "GQ1|" + credential_id + "|" + step)
payload = "GQ1:" + credential_id + ":" + step + ":" + code
```

- `secret` is the 32 decoded bytes, not the base64 text. `credential_id` is the uppercase ULID, as given. Numbers are decimal, with no padding.
- Show `payload` as the QR code, and make a new one every 30 seconds.
- The test vectors in the Volt doc pass against the backend (`tests/Unit/Domains/Attendance/Credentials/Gq1Test.php`).
- The server accepts the step before and after its own, so a phone clock may be off by about 30 seconds. If the phone's clock is far off, use the server's time from the `Date` header of any response.

## Visits

`GET /me/gyms/{gym}/my-data` gives a ZIP of everything the gym holds about the member (details, memberships, payments, visits, messages and photo), at most 3 an hour, for them to save or share; the gym's money log notes each one (ADR 0049).

`GET /me/gyms/{gym}/check-ins` lists the member's visits, newest first: `id`, `decision` (`allow` or `deny`), `reason_code` (below, or `null` when let in), `method` (`qr` or `desk`), `checked_in_at` and `branch`.

## Personal training

A member's training with a trainer (ADR 0052).

| Request | Answer |
|---|---|
| `GET /me/gyms/{gym}/training` | The member's training, newest first |
| `GET /me/gyms/{gym}/training/{id}` | One, with `session_list`: its sessions, newest first |
| `GET /me/gyms/{gym}/training/{id}/free-times?date=&minutes=` | The trainer's free start times that day for a session so long (ADR 0054), each with the gym's offset, every 30 minutes: within their working hours (or the branch's), not on their time off or a closure, not clashing with a session, not past. Offer them to tap, and send the one chosen as `starts_at`. An empty list means no free time that day. |
| `POST /me/gyms/{gym}/training/{id}/sessions` | Ask for a session: `starts_at` with the offset (`2026-12-03T18:00:00+03:00`) and `minutes` from `session_lengths`. `201` with the session, `status` `requested`: the trainer confirms or declines it, and the member is told. `422` on `starts_at` (a time passed, outside the training's days, the trainer busy), `minutes` or `training_pack` (cancelled, ended, used up, nothing left to book). At most 20 a minute. |
| `POST /me/gyms/{gym}/training/{id}/payment-link` | Pay what is owed on the training (ADR 0053): its open link, which staff may have made, or a new one for everything due, at its branch. Takes `pay` (see Paying in parts). `201` (or `200` for the open link) with the payment link; open its `checkout_url`, then check it as for a membership. `422` on `chapa_account` or `training_pack` ("Nothing is due on this training."). |
| `GET /me/gyms/{gym}/training-packages` | What the gym sells, cheapest first: `id`, `name`, `description`, `sessions_count`, `valid_days`, `price`, `price_per_session`, and `branches` where it is sold, each with its `trainers` (`id`, `name`); `can_buy` is false while the gym doesn't take online payments or no longer sells training (the list is then empty) |
| `POST /me/gyms/{gym}/training-packages/{id}/purchase` | Buy it: `branch_id` and `trainer_staff_id` from the list. `201` with a payment link (`training_package`, `trainer`, `checkout_url`); the same choice again gives the same open link (`200`), anything else cancels the unpaid purchase, plan or training. Once paid, the link's `training_pack_id` is the new training, from that day. `422` on `chapa_account`, `branch_id` or `trainer_staff_id`. At most 10 a minute. |
| `POST /me/gyms/{gym}/training-sessions/{id}/cancel` | Cancel a session asked for, or a booked one until its `cancel_until`, or later for its `cancel_fee_now` (**Fees**, below). `200` with the session; `422` on `training_session` when too late ("Call the gym.") or not booked. |

**Training:** `id`, `package` (`id`, `name`), `trainer` (`id`, `name`), `branch`, `status` (`upcoming`, `active`, `used_up`, `expired` or `cancelled`), `starts_on`, `ends_on` (both included; sessions not used by then are lost), `sessions` (`count`, `used`, `booked`, `left_to_book`), `session_lengths` (minutes), `price`, `amount_paid`, `balance_due`, `due_now` and `parts` (see Paying in parts). Offer **Ask for a session** when `status` is `upcoming` or `active` and `left_to_book` is above 0, and **Pay** when `balance_due` is above 0.

**A session:** `id`, `training_pack_id`, `starts_at` (with the gym's offset), `minutes`, `status` (`requested` waiting for the trainer, `booked`, `done`, `no_show`, `cancelled` or `declined`), `asked_for_in_the_app`, `can_cancel` (offer **Cancel** only when true) and `cancel_until`, the last moment a booked one can be cancelled in the app, with the gym's offset. Each gym sets how long before (12 hours unless changed, ADR 0082), so show the time given, never a fixed number; one still `requested` can be cancelled at any time. It also has `late_cancel_fee`, `no_show_fee` and `cancel_fee_now`, and a training pack has `late_cancel_fee` and `no_show_fee`, what a session asked for now would keep.

## Group classes

Classes the member's plan includes (ADR 0055).

| Request | Answer |
|---|---|
| `GET /me/gyms/{gym}/classes` | The classes from today for two weeks (or `?from=&to=`, at most two weeks; `?branch_id=`), soonest first, cancelled ones left out |
| `POST /me/gyms/{gym}/classes/{id}/book` | Book a place. `201` with the booking: `status` `booked`, or `waiting` when the class is full. `422` on `member_id` (already in it, no membership that includes it, another class then) or `group_class` (cancelled or started). At most 20 a minute. |
| `POST /me/gyms/{gym}/class-bookings/{id}/cancel` | Give up a place until the class's `cancel_until`, or later for its `cancel_fee_now` (**Fees**, below), or leave the waiting list at any time before it starts. `200` with the booking; `422` on `class_booking` when too late ("Call the gym."). A freed place goes to the first member waiting. |
| `GET /me/gyms/{gym}/class-bookings` | The member's bookings, newest first, 25 a page |

**A class:** `id`, `class_type` (`id`, `name`, `description`), `branch` (`id`, `name`), `trainer` (a name or `null`), `starts_at` and `cancel_until` (both with the gym's offset; the last moment to give up a booked place in the app, which each gym sets, ADR 0082: show it before booking too), `minutes`, `room`, `capacity`, `cancelled`, and on the timetable `places_left`, `waiting`, `my_booking` (`id`, `status`, `booked_with`) or `null`, `can_book` and `why_not` (the reason to show when it can't be booked), and `books_with` when it can. `late_cancel_fee` and `no_show_fee` are what booking now would keep. Offer **Book** when `can_book`, as **Join the waiting list** when `places_left` is 0.

**What a place uses** (ADR 0057): `books_with` and `booked_with` are `{"kind": "plan", "class_pass": null}` or `{"kind": "class_pass", "class_pass": {"id", "name"}}`. Show "Uses your 10 classes pass" before booking with a pass. A booking in `GET class-bookings` also has `booked_with`.

## Class passes

Classes bought without a plan that includes them (ADR 0057). A pass of one class is a drop-in.

| Request | Answer |
|---|---|
| `GET /me/gyms/{gym}/class-pass-types` | `can_buy` (false while the gym doesn't take online payments or no longer sells passes; the list is then empty) and the passes on sale, cheapest first: `id`, `name`, `description`, `classes_count`, `valid_days`, `price`, `price_per_class`, `covers_every_class`, `class_types` (`id`, `name`, when not every class), `branches` (`id`, `name`) where it is sold and used |
| `POST /me/gyms/{gym}/class-pass-types/{id}/purchase` | Buy it: `branch_id` from the list. `201` with a payment link (`class_pass_type`, `checkout_url`); the same choice again gives the same open link (`200`), anything else cancels the unpaid purchase, plan, training or pass. Once paid, the link's `class_pass_id` is the new pass, from that day. `422` on `chapa_account` or `branch_id`. At most 10 a minute. |
| `GET /me/gyms/{gym}/class-passes` | The member's passes, newest first: `id`, `name`, `status` (`active`, `used_up`, `expired`, `cancelled`), `classes_count`, `classes_left`, `classes_booked` (held by places still to come), `starts_on`, `ends_on`, `covers_every_class`, `class_types`, `branch`, `price`, `amount_paid`, `balance_due`, `due_now` and `parts` (see Paying in parts) |
| `POST /me/gyms/{gym}/class-passes/{id}/payment-link` | Pay what is owed on a pass sold at the desk: the open link (`200`) or a new one (`201`). Takes `pay` (see Paying in parts). `422` on `chapa_account` or `class_pass` (nothing due, or an open link for more than is due). |

## Invoices

What the gym charges the member for besides plans, training and passes: a locker, a towel, a lost key (ADR 0071). Staff raise them; the member is told (`invoice_raised`) and pays at the desk or here.

| Request | Answer |
|---|---|
| `GET /me/gyms/{gym}/invoices` | The member's invoices, newest first: `id`, `number` (`INV-7`), `status` (`open`, `part_paid`, `paid`, `cancelled`), `issued_on`, `due_on` (or `null`), `overdue`, `branch`, `lines` (`description`, `quantity`, `unit_price`, `amount`), `note`, `total`, `amount_paid`, `balance_due`, `cancelled`, `repeating` (raised by a monthly or weekly repeat, ADR 0072) |
| `GET /me/gyms/{gym}/invoices/{id}` | One of them; another member's is a `404` |
| `POST /me/gyms/{gym}/invoices/{id}/payment-link` | Pay what is owed on it: the open link (`200`) or a new one (`201`), with `invoice_id`. `422` on `chapa_account` or `invoice` (cancelled, nothing due, or an open link for more than is due). |

Payments in `GET /me/gyms/{gym}/payments` have `invoice` (`id`, `number`) when they pay one, and the member's `balance_due` counts what is owed on invoices.

The desk shop (ADR 0073): payments in `GET /me/gyms/{gym}/payments` have `shop_sale` (`id`, `number`, such as `SALE-4`) when they paid for products bought at the desk, otherwise `null`. Something taken to pay later is an ordinary invoice, listed above.

**Discounts** (ADR 0058): `GET class-pass-types` and `GET training-packages` also give `price_with_code` (with `?promo_code=`), `your_price` and `your_discount` as plans do, and both purchases take `promo_code` and charge `your_price`; the payment link has `list_amount` when discounted. A code the member can't use is a `422` on `promo_code`, as is one that makes it free ("Get it at the desk").

Booking a class uses the plan first, otherwise the pass ending soonest that covers it; a booked place holds one of its classes, given back when cancelled in time and used by came or no-show. A place on the waiting list takes a class only when it is given the place.

**A booking:** `id`, `status` (`booked`, `waiting`, `cancelled`, `attended` or `no_show`), `can_cancel`, `late_cancel_fee`, `no_show_fee`, `cancel_fee_now`, `class`.

**Fees for cancelling late and not coming** (ADR 0087), for classes and training sessions. Each fee is money (`amount_minor`, `currency`, `formatted`) or `null` for none; most gyms have none.

- Show `late_cancel_fee` and `no_show_fee` **before booking**, beside `cancel_until`. A booking keeps those it was made with, or lower ones if the gym lowers them.
- `can_cancel` is true while cancelling is free. When it is false and `cancel_fee_now` isn't `null`, offer **Cancel** with the amount ("It is too late to cancel free. Cancelling now costs 100.00 ETB."), and once the member agrees send it: `POST …/cancel` `{"fee": "100.00"}`. When both say no, there is nothing to offer.
- Without `fee`, or with another amount than it costs now, the answer is `422` on `fee` with the amount. Load the booking again and ask again.
- The fee comes as an ordinary invoice due in 7 days, with the usual `invoice` message, and is paid like any other. For not coming it is raised about an hour after the gym marks it, and cancelled by itself if the gym then marks that the member came.

## Progress

The member's body measurements and goals (ADR 0074). The member records their own here; their trainers, owners and managers record them at the gym, seen here too. Only they and the member see them.

Measures (`measure` keys): `weight` (kg), `height` (cm), `body_fat` (%), `muscle_mass` (kg), `waist`, `chest`, `hips`, `arm`, `thigh` (cm) and `resting_heart_rate` (bpm, whole). Each has limits, given in `GET progress`; values are kept to the tenth.

| Request | Answer |
|---|---|
| `GET /me/gyms/{gym}/progress` | Where the member stands: `measures` (`key`, `label`, `unit`, `least`, `most`, `decimals`), `latest` keyed by measure (`value`, `taken_on`, `first_value`, `first_taken_on`, `change`; only measures measured), `bmi` (from the latest weight and height, or `null`), the open `goals`, and `can_record`: when false, show what is there without the buttons to record or set a goal (ADR 0081) |
| `GET /me/gyms/{gym}/measurements` | The measurements, newest first, 50 a page: `id`, `taken_on`, `values` (keyed by measure, only those measured), `bmi`, `note`, `recorded_by` (`id`, `name`, or `null` when the member recorded it). With `?measure=weight` only the days it was measured, oldest first, for a chart |
| `POST /me/gyms/{gym}/measurements` | Record a day: `taken_on` (`Y-m-d`, not after today), any of the measures, and `note`. `201` with the measurement. `422` on `measures` (nothing measured), on the measure (out of its limits), on `taken_on` (in the future). A goal it reaches is marked and the member pushed `progress_goal_reached` |
| `DELETE /me/gyms/{gym}/measurements/{id}` | Delete one the member recorded (`204`); one recorded by staff is a `403` |
| `GET /me/gyms/{gym}/goals` | The goals, open first: `id`, `measure`, `unit`, `start_value`, `target`, `latest_value`, `progress` (0 to 1), `by_on` (or `null`), `status` (`active`, `reached`, `missed` once `by_on` passed, `stopped`), `set_by` (`null` when the member set it), `set_at`, `reached_at`, `stopped_at` |
| `POST /me/gyms/{gym}/goals` | Set a goal: `measure`, `target` and an optional `by_on`, starting from the measure's latest value. `201`. `422` on `measure` (nothing measured yet, or an open goal for it already), `target` (out of limits, or already there) or `by_on` (passed). One open goal a measure |
| `POST /me/gyms/{gym}/goals/{id}/stop` | Stop following an open goal, whoever set it; `422` on `goal` once reached or stopped |

## Notifications

### Push token

| Request | Answer |
|---|---|
| `PUT /me/push-token` `{"provider": "fcm", "token": "…", "locale": "am"}` | `204`. Keeps this phone's FCM token and language. `provider` is optional and must be `fcm`; `locale` is optional, like `am` or `en-US`. |
| `DELETE /me/push-token` | `204`. This phone gets no more pushes. |

- Send it after signing in, whenever FCM replaces the token, and when the member changes language.
- Signing out (`DELETE /auth/tokens/current`) deletes it too.

### Language

| Request | Answer |
|---|---|
| `PUT /me/language` `{"language": "am"}` | `204`. Texts to the member come in this language at every gym. `language` is `am` or `en`; anything else gets a `422`. |

- Call it when the member changes the app's language, together with `PUT /me/push-token` and its new `locale`.
- The gym's desk can also set a member's language. Until either does, texts come in the gym's own message language (ADR 0034).
- Pushes follow the push token's `locale`, and the inbox follows `Accept-Language`, so the app shows its own language whatever the texts use.

### Pushes

A push has a `title` and `body`, safe for a lock screen, and `data`, every value a string:

| `type` | When | Other `data` | Open |
|---|---|---|---|
| `membership_expiring` | 5, 3 and 1 days before a membership ends | `membership_id` | that membership |
| `membership_expired` | the day after it ends | `membership_id` | that membership |
| `membership_frozen` | the gym freezes it (not when the member freezes it in the app) | `membership_id` | that membership |
| `membership_extended_for_pause` | the gym was paused, and the membership got the paused days back (ADR 0048) | `membership_id` | that membership |
| `plan_changed` | the desk changed their plan (ADR 0078); also by SMS when no phone has the app | `membership_id` (the new one) | that membership |
| `plan_changed_with_refund` | the same, when it leaves money for the gym to give back | `membership_id` (the new one) | that membership |
| `member_erasure_scheduled` | an owner asked for the member's data to be erased, on `erase_on`; also by SMS (ADR 0049) | none | the inbox |
| `payment_succeeded` | a payment is recorded | `payment_id`, and `membership_id`, `training_pack_id`, `class_pass_id`, `invoice_id` or `shop_sale_id` | that receipt |
| `invoice_raised` | the gym raised an invoice to the member (ADR 0071); also by SMS when no phone has the app | `invoice_id` | that invoice, offering to pay it |
| `invoice_due_soon` | 3 days before an invoice still owed on is due (ADR 0072); also by SMS when no phone has the app | `invoice_id` | that invoice, offering to pay it |
| `invoice_due_today` | on the day an invoice still owed on is due | `invoice_id` | that invoice, offering to pay it |
| `invoice_overdue` | 3 days after an invoice still owed on was due | `invoice_id` | that invoice, offering to pay it |
| `parts_agreed` | the member and the desk agreed to pay a sale in parts (ADR 0077), under the payments preference like the next three; also by SMS when no phone has the app | `agreement_id`, and `membership_id`, `training_pack_id` or `class_pass_id` | what is paid in parts |
| `part_due_soon` | 3 days before a part still owed on is due; also by SMS when no phone has the app | the same | the same, offering to pay it |
| `part_due_today` | on the day a part still owed on is due | the same | the same, offering to pay it |
| `part_late` | 3 days after a part still owed on was due | the same | the same, offering to pay it |
| `progress_goal_reached` | a measurement reaches one of the member's goals (ADR 0074), under the training preference | `goal_id`, `measure` | progress |
| `visit_denied` | a check-in is turned away | `check_in_id`, `reason_code` | visits |
| `visits_running_low` | a visit pack has one visit left | `membership_id` | that membership |
| `branch_closed` | the member's home branch will be closed all day: when a closure within 14 days is added, and at 09:00 the day before | `branch_id` | the branches, with its closures |
| `branch_hours_changed` | the member's home branch will open other hours, at the same times | `branch_id` | the branches, with its closures |
| `branch_reopened` | a closure the member was told about was taken back before it ended | `branch_id` | the branches |
| `announcement` | the gym sends an announcement | `announcement_id` | that announcement |
| `class_place_given` | a place in a full class came to the member, first on the waiting list (ADR 0055) | `group_class_id` | the timetable |
| `class_cancelled` | the gym cancelled a class the member booked or was waiting for | `group_class_id` | the timetable |
| `class_changed` | the gym moved a class the member booked, or changed its trainer | `group_class_id` | the timetable |
| `class_reminder` | before a class the member booked, about two hours unless the gym chose another time or none (ADR 0082) | `group_class_id` | the timetable |
| `training_session_booked` | staff booked a session, or confirmed one the member asked for (ADR 0052) | `training_pack_id`, `training_session_id` | that training |
| `training_session_declined` | the trainer can't take a session the member asked for | `training_pack_id`, `training_session_id` | that training |
| `training_session_cancelled` | the gym cancelled the member's session | `training_pack_id`, `training_session_id` | that training |
| `training_session_reminder` | before a booked session, about two hours unless the gym chose another time or none | `training_pack_id`, `training_session_id` | that training |
| `promo_code_given` | the gym gave the member a code of their own (ADR 0061); also by SMS when no phone has the app | `promo_code_id`, `code` | the member's codes |
| `referral_rewarded` | a friend the member sent has paid for their first plan (ADR 0076), under the announcements preference; also by SMS when no phone has the app; it doesn't name the friend | `promo_code_id`, `code` | the member's codes |
| `training_running_low` | one session or fewer is left to book on a training pack (ADR 0059) | `training_pack_id`, `training_package_id` | that training, offering to buy the package again |
| `training_used_up` | the pack's last session was used | `training_pack_id`, `training_package_id` | the same |
| `training_ending` | 3 and 1 days before the pack ends, with sessions left to book | `training_pack_id`, `training_package_id` | the same |
| `class_pass_running_low` | one class or fewer is left to book on a class pass (ADR 0059) | `class_pass_id`, `class_pass_type_id` | that pass, offering to buy the pass type again |
| `class_pass_used_up` | the pass's last class was used | `class_pass_id`, `class_pass_type_id` | the same |
| `class_pass_ending` | 3 and 1 days before the pass ends, with classes left to book | `class_pass_id`, `class_pass_type_id` | the same |

Every push also has `notification_id` (mark it read when tapped), and `gym`, the gym's slug, to switch to the right gym first (ADR 0022). `organization_id`, the gym's number, is there too.

### Inbox

| Request | Answer |
|---|---|
| `GET /me/gyms/{gym}/notifications` | Newest first, 25 a page: `id`, `type`, `title`, `body`, `data` (as in the push), `read_at`, `created_at`, and `meta.unread_count` across every page |
| `POST /me/gyms/{gym}/notifications/{id}/read` | `204`, safe to repeat |
| `POST /me/gyms/{gym}/notifications/read-all` | `204`, this gym's only |

`title` and `body` are written in the request's `Accept-Language` (`am` or `en`; anything else gets English), so send it. An announcement's are the gym's own words, the same in every language. Dates in them are written out: "27 November 2026" in English, and in Amharic the Ethiopian date with the Gregorian beside it, "ኅዳር 18 ቀን 2019 ዓ.ም. (ኖቬምበር 27, 2026)". Show them as they come.

### Preferences

`GET /me/gyms/{gym}/notification-preferences` returns `{"data": {"membership": true, "payments": true, "visits": true, "announcements": true, "training": true, "classes": true}}`. `PATCH` with any of those keys, each `true` or `false`, returns them all. An unknown key or another value gets a `422`. They decide pushes only: the inbox gets everything.

### Announcements

`GET /me/gyms/{gym}/announcements/{id}` returns an announcement the member received: `id`, `title`, `body` and `sent_at`. Any other answers `404`. Open it from an inbox entry or push of type `announcement`; the push shows only the start of a long body.

## At the door (staff app)

These routes take a staff app sign-in only (`POST /auth/tokens`, with a password). A members app sign-in, made with an SMS code, gets `401` here even when the person works at the gym, and a staff sign-in ends when their password changes: on `401`, ask them to sign in again (ADR 0088).

The scanner is the staff app, signed in as staff (ADR 0004), under `/organizations/{gym}/`:

| Request | Answer |
|---|---|
| `POST check-ins/scan` `{"payload": "GQ1:…", "branch_id": 1}` | Always `200` when the request is valid: `id`, `decision`, `reason_code`, `method`, `checked_in_at`, `branch`, `member` (`id`, `full_name`, `phone`, `photo_url`) or `null`, `membership` (`id`, `plan`, `starts_on`, `ends_on`, `balance_due`) or `null`, `late` (what the member is late with of parts agreed, ADR 0077: `for`, `amount`, `due_on`, `agreement_id` and the sale's id; `[]` for nothing, `null` for trainers): they are let in all the same, so the desk can talk to them, `checked_in_by` (`id`, `name`) |
| `POST members/{id}/check-ins` `{"branch_id": 1}` | A desk check-in, for a member without their phone. The same answer and rules. |
| `GET members/{id}/data` | A ZIP of everything the gym holds about the member, to hand them, for owners and managers at the member's branch; noted in the money log (ADR 0049). |
| `GET check-ins` | The gym's check-ins, newest first, each also with `offline`, `server_disagrees` and `server_reason_code`. Filters: `?on=YYYY-MM-DD`, `?branch_id=`, `?result=allowed` or `denied`, `?member_id=`, `?offline=1`, `?needs_review=1` |

- `branch_id` can be left out by staff who work at only one branch.
- A gym the platform paused answers every staff route, scans, the door list and offline uploads included, with `403` and `"code": "GYM_PAUSED"`. Show its `message` (contact the platform), keep offline scans stored, and upload them once the gym is back. `GET /me` marks each of the staff member's gyms with `organization.paused` (ADR 0043). A gym closed for good answers `403` with `"code": "GYM_CLOSED"` instead, is marked `organization.closed`, and its offline scans can be dropped: its owners download its data from the staff panel (ADR 0048).
- What the gym's platform plan doesn't include answers `403` with `"code": "NOT_IN_PACKAGE"`, and adding a member, branch or staff member past its limit `403` with `"code": "PACKAGE_LIMIT"`; show the `message`. `GET settings` has `package`, to hide what isn't there: `plan`, `features` (each of `classes`, `training`, `progress`, `shifts`, `staff_pay`, `shop`, `invoices`, `online_payments`, `offers`, `leads` and `insights` as `included`, `finishing` or `not_included`) and `limits` (`members`, `branches` and `staff`, each `{"most", "now"}`, `most` `null` for no limit). While a feature is `finishing`, show what is there without the buttons that start something new (ADR 0081). A feature the gym's owners switched off (ADR 0082) reads the same, `finishing` or `not_included`.
- **The gym's own numbers and what it doesn't use** (ADR 0082), in `GET settings`; owners change them with `PATCH settings`:
  - `rules`, those sent changed and the rest left, a `422` on `rules.<name>` saying what is allowed: `class_cancel_hours` and `session_cancel_hours` (0–72), `class_reminder_hours` and `session_reminder_hours` (1–48), `promo_code_days`, `welcome_code_days` and `reward_code_days` (1–365), `check_in_again_minutes` (0–240), `inside_minutes` (15–480), `reminders_from_hour` (7–20) and `membership_ended_message` (true or false). `membership_reminder_days` and `pack_reminder_days` are up to three days before (1–30), `due_reminder_days` up to three from 14 before to 30 after, the ones after below zero, such as `[3, 0, -3]`; an empty list turns them off. `membership_sms_day` and `pack_sms_day` are one of those days. `null` turns off the two reminder hours and the two SMS days;
  - `class_late_cancel_fee`, `class_no_show_fee`, `session_late_cancel_fee` and `session_no_show_fee` (ADR 0087), among the `rules`, are amounts as text from "0.00", for none, to "10000.00". They need invoices;
  - `hidden_features`, every feature the gym doesn't use, by the names in `package`, an empty list for none. What is open in one can be finished; one the plan doesn't include is a `403 NOT_IN_PACKAGE`, as are the rules of a feature the gym doesn't have.
- **A branch's own numbers** (ADR 0087): `GET branches/{id}/rules` gives `own` (`null` for each one that is the gym's) and `in_force`. Owners change them with `PATCH branches/{id}/rules`, sending those changed, `null` to use the gym's again: the two cancel times, the four fees, `check_in_again_minutes` and `inside_minutes`.
- **Cancelling late for a member** (ADR 0087): a booking in `GET group-classes/{id}` and a training session have `cancel_fee_now`, or `null`. `POST class-bookings/{id}/cancel` and `POST training-sessions/{id}/cancel` charge it unless sent `{"charge_fee": false}`, which is written in the money log. An invoice raised by itself has `issued_by` `null`.
- Send an `Idempotency-Key` header (any text up to 100 characters, new for each scan) so a retry after a lost answer gets the first answer back, instead of `CODE_ALREADY_USED`.
- Money owed doesn't stop entry: show `membership.balance_due` so the desk can ask for it.
- Show `member.photo_url` large on the scan result, so the desk sees that the person is the member. It works for 10 minutes, or is `null` without a photo. Staff take photos with `PUT members/{id}/photo` (multipart `photo`) and remove them with `DELETE members/{id}/photo` (ADR 0036).

### Offline scanning

When the internet drops, the staff app keeps letting members in from a **door list** it downloaded, and sends the scans once it is back (ADR 0038).

**The door list.** `GET door-list` (optionally `?branch_id=`) answers `{"data": {"list": "<JSON text>", "signature": "<base64>", "key_id": "…"}}`.
- **Signature.** Check the Ed25519 `signature` on the exact bytes of `list` with the gym platform's public key before using it. Refuse a list that fails.
- **The public key** is at `GET door-list/public-key` (`algorithm`, `public_key`, `key_id`). Keep it in the app, and fetch it again only when `key_id` changes.
- **Refreshing.** Download a new list whenever online, every 15 minutes or so, and after a sale or freeze at the desk.
- **Lifetime.** A list is good until `valid_until`, the end of tomorrow in UTC.
- **Not set up.** `503` means the server has no signing key yet.

**Inside `list`:**
- `gym`, `generated_at`, `valid_until`, `utc_days` (the two UTC day numbers it holds keys for), `check_in_again_minutes` (rule 7 below, set by the gym, ADR 0082), and `dates` (the gym's own dates it covers).
- `branches`: `id`, `name`, and `hours`, by date: `opens_at` and `closes_at`, or `null` when closed that day. `"00:00"`–`"24:00"` is open all day, and closing earlier than opening runs past midnight into the next date.
- `credentials`, one per active QR credential:
  - `id` (as in the code) and `last_used_step`;
  - `day_keys` by UTC day (base64);
  - `member` (`id`, `full_name`, `photo_url`; save the photo, since its link expires);
  - `days` by date: `allowed`, `reason_code` (`MEMBERSHIP_NONE`, `MEMBERSHIP_EXPIRED` or `MEMBERSHIP_FROZEN` when not allowed), `membership` (`id`, `plan`), `branch_ids` (`null` for every branch), `visits_left` (`null` without a limit).

**Checking a scan offline**, in the order of the reason codes below:
1. The text reads as `GQ1:<id>:<step>:<code>`, and `id` is in `credentials`; otherwise `CREDENTIAL_INVALID`.
2. `step` is within one of the scanner's own step (`floor(unix time / 30)`); otherwise `CODE_EXPIRED`.
3. `code` equals the first 8 bytes, uppercase hex, of `HMAC-SHA256(day_keys[floor(step / 2880)], "GQ1|" + id + "|" + step)`; otherwise `CREDENTIAL_INVALID`.
4. `step` is above `last_used_step` (raise it after); otherwise `CODE_ALREADY_USED`.
5. The branch's hours cover the time, counting the previous date's hours past midnight; otherwise `OUTSIDE_HOURS`.
6. The date's `days` entry allows it, the branch is in `branch_ids`, and `visits_left` is above 0 (or the member already came in that date); otherwise its reason, `BRANCH_NOT_ALLOWED` or `VISITS_USED_UP`. Count a visit down on the first allowed scan of a date.
7. No allowed scan of the member in the last `check_in_again_minutes` of the list (5 unless the gym changed it); otherwise `ALREADY_CHECKED_IN`.

**Sending the scans.** `POST check-ins/offline` `{"scans": [{"id": "<uuid>", "payload": "GQ1:…", "branch_id": 1, "scanned_at": "2026-10-24T08:30:00+03:00", "decision": "allow"|"deny", "reason_code": "…"}]}`:
- **Batches.** Up to 200 scans a request, each with an `id` the app made. Keep scans until the server answers for them, and send the same `id`s again after a lost answer.
- **The answer** is `200`, one row per scan, in order: `id`, `status`, `check_in_id`, `server_disagrees`, `server_reason_code` and `message`.
- **`status`:**
  - `recorded`: kept at `scanned_at` with the door's decision;
  - `already_recorded`: a retry;
  - `refused`: not kept, with why. That happens when the code doesn't match its time or isn't this gym's, or the scan is dated in the future, is over 3 days old, or is at a branch the staff member doesn't work at.
- **`server_disagrees`** means the server, deciding again for that moment, would have answered `server_reason_code` (or let them in). Examples: the membership changed after the list was downloaded, or two scanners let the same code in. Staff review these in the panel; the member stays checked in as the door decided.
- **Messages.** A recorded scan may still push "one visit left" to the member, but never "check-in refused".

### Staff messages and pushes

The staff app registers its push token like the members app, with `"app": "staff"`: `PUT /me/push-token` `{"token": "…", "locale": "am", "app": "staff"}`. Only then does it get staff pushes; it never gets members' pushes. See ADR 0035.

| `type` | When | Other `data` | Open |
|---|---|---|---|
| `staff_online_payment` | a member paid online | `payment_id`, and `membership_id`, `training_pack_id`, `class_pass_id` or `invoice_id` | that payment |
| `staff_refund_needed` | Chapa took money that isn't due | `payment_link_id`, `member_id` | that payment link |
| `staff_member_froze` | a member froze in the app | `membership_id` | that membership |
| `staff_member_ended_freeze` | a member ended a freeze early in the app | `membership_id` | that membership |
| `staff_members_to_call` | each morning from 08:00 | none | the members to call |
| `staff_turned_away` | a member was turned away at the door of the branch, for owners and managers there, at most once an hour per member (ADR 0050) | `member_id` | that member |
| `staff_session_asked` | a member asked for a session in the app, to their trainer (ADR 0052) | `training_pack_id`, `training_session_id` | sessions to answer |
| `staff_new_client` | a member bought training with the trainer in the app (ADR 0053) | `training_pack_id` | that training |
| `staff_session_cancelled` | a member cancelled a session in the app, to their trainer | `training_pack_id`, `training_session_id` | that training |
| `staff_classes_need_a_trainer` | classes at the branch were left without their trainer, who is off, for owners and managers there (ADR 0056) | `group_class_id` (the first) | that class |
| `staff_new_lead` | someone signed up on the gym's public page, for owners, and managers and receptionists at the branch they want (ADR 0075); it doesn't name them | `lead_id` | that lead |
| `staff_week_changed` | someone else changed the staff member's weekly shifts (ADR 0079) | `shifts_from`, a date | their own shifts from that day |
| `staff_day_changed`, `staff_days_changed` | someone else changed their shifts on one day, or on several in a row, by hand or with time off | `shifts_from`, the first of the days | their own shifts from that day |
| `staff_late` | someone hasn't clocked in for a shift that started longer ago than the gym lets pass, for owners and managers of the branch, once a shift | `shift_id` | that shift on the rota |
| `staff_time_off_asked` | someone asks for time off, for the owners and managers who can answer (ADR 0085); it never says the kind | `leave_request_id` | that request |
| `staff_time_off_approved`, `staff_time_off_refused` | the time off the staff member asked for was answered | `leave_request_id` | that request |
| `staff_swap_asked`, `staff_exchange_asked`, `staff_shift_offered` | a colleague asks them to take a shift, to exchange one, or offers one to everyone who could take it | `shift_swap_id` | that swap, to agree or not |
| `staff_swap_accepted`, `staff_swap_declined` | the colleague agreed or didn't, for whoever asked | `shift_swap_id` | that swap |
| `staff_swap_to_approve` | two people agreed on a swap, for the owners and managers who manage both | `shift_swap_id` | that swap, to approve or refuse |
| `staff_swap_approved`, `staff_exchange_approved`, `staff_swap_refused`, `staff_swap_withdrawn` | how the swap ended, for both; taken back, for the colleague who had agreed | `shift_swap_id` | that swap |
| `staff_pay_to_approve` | staff pay for a month was sent for approval, for owners, once until nothing of the month waits (ADR 0080) | `pay_to_approve`, a month such as `2026-11` | that month of staff pay |
| `staff_paid` | the staff member's month of pay was marked paid; it never says how much | `month_pay_id` | their own pay |
| `staff_payment_undone` | the staff member's month of pay is no longer marked paid; it says neither how much nor why | `month_pay_id` | their own pay |
| `staff_advance_given` | the staff member was given an advance on their salary; it never says how much | `salary_advance_id` | their own pay |
| `staff_pay_account_to_confirm` | someone entered a bank account for their pay, for owners (ADR 0086); it never has the number | `pay_account_to_confirm`, the staff member's id | the accounts waiting |
| `staff_pay_account_entered`, `staff_pay_account_set`, `staff_pay_account_confirmed`, `staff_pay_account_refused`, `staff_pay_account_removed` | someone else entered (`entered` waits for an owner, `set` is in use at once), confirmed, refused or removed the staff member's bank account; at most the last 4 digits | `my_pay_account` | their own bank account |
| `staff_bill_issued`, `staff_bill_due_today`, `staff_bill_overdue`, `staff_bill_pauses_tomorrow`, `staff_bill_paused`, `staff_bill_paid`, `staff_bill_paid_reopened` | the platform's invoice to the gym, for owners only (ADR 0045) | `gym_invoice_id` | the platform bill |
| `staff_plan_changed`, `staff_plan_changed_same_features`, `staff_plan_declined`, `staff_trial_ending` | the gym's platform plan, for owners only: it changed, their request for another was declined, or the free trial ends in three days and the plan lacks some of it (ADR 0081) | `platform_plan_id` | the platform plan, in the staff panel |
| `staff_sms_nearly_out`, `staff_sms_out` | the gym has sent 80% of the SMS its platform plan allows this month, or all of them, for owners only, once each a month (ADR 0084) | nothing | the platform plan, in the staff panel |

- **Every push** also has `notification_id` (mark it read with `POST notifications/{id}/read`) and `gym`, the gym's slug. Its title and body are in the staff member's message language.
- **The Inbox** is `GET notifications`, as in the panel.
- **Choices.** `GET notification-preferences` returns, for this gym, `{"data": {"online_payments": {"push": true, "sms": false}, "refunds": {…}, "app_freezes": {…}, "members_to_call": {…}, "turned_away": {…}, "training": {…}, "classes": {…}, "offers": {…}, "cash": {…}, "leads": {…}, "shifts": {…}}}` (`classes` for owners and managers; `leads` for them and receptionists; `shifts` for everyone).
  - `PATCH` with any of those topics, each with `push`, `sms` or both as `true` or `false`, returns them all.
  - An unknown topic or another value gets a `422`.
- **Defaults.** Push is on and SMS off until changed. No SMS goes out between 21:00 and 07:00 gym time.
- **Cash counts** in the staff app (ADR 0046):
  - `GET cash-counts/expected` gives the cash the staff member should have at each of their branches since their last count;
  - `POST cash-counts` `{"branch_id", "counted": "3,450", "note"}` closes their count, with a `422` on `note` when it is off without one, or on `counted` when there is nothing to count;
  - `GET cash-counts` lists counts, their own, or everyone's at their branches for owners, managers and accountants; filters `?branch_id=`, `?staff_id=`, `?checked=0|1`;
  - `POST cash-counts/{id}/check` `{"note"}` marks one checked, for owners and managers.

  Amounts are Money objects (`amount_minor`, `currency`, `formatted`); `difference` is negative when short.
- **Expenses** in the staff app (ADR 0047), for owners and accountants (every one) and managers (their branches'); others get `403`:
  - `GET expense-categories` lists the categories to choose from, named in the staff member's language;
  - `GET expenses` lists expenses newest first with `totals.spent` (voided ones left out); filters `?from=`, `?to=`, `?branch_id=` (or `gym` for the whole gym's), `?expense_category_id=`, `?method=`, `?voided=0|1`;
  - `POST expenses` (multipart when a receipt is sent) `{"expense_category_id", "amount": "4,000", "method", "paid_on", "branch_id", "payee", "reference", "note", "receipt"}` records one; no `branch_id` means the whole gym (owners and accountants only), and `paid_on` is today unless given and never later. Refusals are a `422` on their field;
  - `GET expenses/{id}`; its `receipt_url` works for 10 minutes;
  - `POST expenses/{id}/receipt` (multipart `receipt`, a photo or PDF up to 5 MB) attaches or replaces the receipt;
  - `POST expenses/{id}/void` `{"reason"}` voids one recorded by mistake;
  - `GET repeating-expenses` (`?stopped=0|1`), `POST repeating-expenses` `{"expense_category_id", "amount", "method", "branch_id", "day_of_month": 1-28, "starts_on", "ends_on", "payee", "note"}` and `POST repeating-expenses/{id}/stop`; each gives `next_on`, the next day it records itself;
  - `GET insights/profit?months=3|6|12` gives taken, spent and profit each month with `by_category`, and `whole_gym_expenses` saying whether the whole gym's expenses are in; `GET reports/insights/profit` is the same as CSV.
- **Desk, door and reports** in the staff app (ADR 0050):
  - `GET dashboard` also gives `inside_now`: `total` and `branches` (`branch_id`, `name`, `inside`), about how many members are in now (let in during the last `rules.inside_minutes`, 90 unless the gym changed it);
  - CSV reports, for a branch (`?branch_id=`) or all of the staff member's branches: `reports/takings-by-staff?from=&to=` (owners, managers, accountants), `reports/members-who-owe` (the same), `reports/lapsed-members` (owners and managers) and `reports/daily-closing?branch_id=&date=` (owners, managers, accountants; the branch is required, the day is today unless given).
- **Holidays** (ADR 0051): `GET holidays?from=&to=` (both `YYYY-MM-DD`, today to a year on unless given, a year at most) lists Ethiopia's public holidays by date: `holiday` (such as `timket`), `name` in the staff member's language, `date` and `ethiopian_date`.
- **Personal training** in the staff app (ADR 0052), limited as in the panel (staff to the training sold at their branches, a trainer to their own, without its money):
  - `GET training-packages` (`?branch_id=`) lists the packages on sale, with `price_per_session`;
  - `GET training-packs` (`?member_id=`, `?trainer_id=`, `?status=`), `GET training-packs/{id}`, `POST training-packs` `{"member_id", "training_package_id", "trainer_staff_id", "branch_id", "starts_on"}` (today unless given) and `POST training-packs/{id}/cancel` `{"reason"}` (owners and managers);
  - `POST training-packs/{id}/payments`, `/refunds` and `/payment-link` take the same fields as a membership's (ADR 0053);
  - `GET training-sessions` (`?from=`, `?to=` days where the gym is, `?trainer_id=`, `?member_id=`, `?status=`), `POST training-packs/{id}/sessions` `{"starts_at", "minutes", "note"}`, and `POST training-sessions/{id}/done`, `/no-show` (once started), `/confirm`, `/decline` and `/cancel`; a session has `can_mark`, `can_answer` and `earned` (for the roles that see money and the trainer);
  - **Trainer hours** (ADR 0054): `GET trainers/{id}/hours` (anyone) and `PUT trainers/{id}/hours` `{"hours": [{"weekday": 1-7, "branch_id", "starts_at": "07:00", "ends_at": "10:00"}]}` (owners and managers; `422` on `hours` when out of order, at another branch or overlapping); `GET trainer-time-off` (`?trainer_id=`; a trainer sees their own), `POST trainer-time-off` `{"trainer_staff_id", "starts_on", "ends_on", "reason"}` (the trainer or owners and managers; answers `cancelled_sessions`) and `DELETE trainer-time-off/{id}`; `GET training-packs/{id}/free-times?date=&minutes=` for booking;
  - `GET trainer-pay?month=YYYY-MM` (owners, managers, accountants) gives each trainer's `rate`, `completed`, `no_shows` and `earned`; `GET trainer-pay/mine` the signed-in trainer's.
- **Group classes** in the staff app (ADR 0055), limited as in the panel (staff to their branches' classes, a trainer to those they teach): `GET class-types`; `GET class-schedules` (`?stopped=1`), `POST class-schedules` `{"class_type_id", "branch_id", "trainer_staff_id", "weekday", "starts_at": "18:00", "minutes", "capacity", "room", "starts_on", "ends_on"}` and `POST class-schedules/{id}/stop` (owners and managers); `GET group-classes` (`?from=&to=&branch_id=&class_type_id=&trainer_id=&cancelled=`), `GET/PATCH group-classes/{id}`, `POST group-classes` (a one-off), `POST group-classes/{id}/cancel` `{"reason"}`; `POST group-classes/{id}/bookings` `{"member_id"}`, `POST class-bookings/{id}/cancel`, `POST class-bookings/{id}/mark` `{"status": "attended"|"no_show"}` and `POST group-classes/{id}/mark-rest-no-show`. A class answers with its `booked`, `waiting` and `bookings`. A trainer taken then (a session, another class, time off; ADR 0056) gets a `422` on `trainer_staff_id`; a weekly slot's names the days.
- **Class passes** in the staff app (ADR 0057), for those who sell at their branches (not trainers): `GET class-pass-types` (`?branch_id=`); `GET class-passes` (`?member_id=&status=`), `POST class-passes` `{"member_id", "class_pass_type_id", "branch_id"}` (from today), `GET class-passes/{id}`, `POST class-passes/{id}/cancel` `{"reason"}` (owners and managers); money as for training: `POST class-passes/{id}/payments`, `/refunds` and `/payment-link`. A pass answers with `pass_type`, `covers_every_class`, `class_types`, `branch`, `status`, `starts_on`, `ends_on`, `classes` (`count`, `used`, `booked`, `left_to_book`), `sold_in_app`, `price`, `amount_paid`, `balance_due`, `cancelled`. Payments and payment links have `class_pass` (`id`, `name`) when they pay for one, and the dashboard's money has `class_passes_net` and its members `class_passes_sold`.
- **Discounts on training and passes** (ADR 0058): `POST training-packs` and `POST class-passes` take `promo_code`, or `discount` and `discount_reason` (owners and managers), never both; otherwise the member's group price applies where the group covers it. Both answer with `price`, `list_price` and `discount_reason`. Promo codes take and give `covers_plans`, `training_cover` and `class_passes_cover` (`none`, `all`, `chosen`) with `training_package_ids` and `class_pass_type_ids`; discount groups `applies_to_memberships`, `applies_to_training` and `applies_to_class_passes`. The discounts report adds training and passes, with `Sold` and `Name` columns.
- **Discount totals** (ADR 0060), for the roles that see money: the dashboard's `money` has `discounts` (`amount`, `sales`, `by_source` with `promo_code`, `discount_group` and `typed`, `by_kind` with `membership`, `training` and `class_pass`), what came off list prices in the period. `GET insights/discounts?months=3|6|12` gives the same for each month under `months`, and under `top` the five codes or groups that gave the most (`source`, `name`, `amount`, `sales`); `GET reports/insights/discounts` is its CSV.
- **Codes for one member** (ADR 0061), for owners and managers at the member's home branch: `POST members/{member}/promo-codes` `{"discount", "ends_on"?, "covers_plans"?, "covers_training"?, "covers_class_passes"?, "note"?}` gives a code used once, by them only, ending in 30 days unless `ends_on` says otherwise, covering everything unless told not to; `201` with the code. Promo codes have `member` (`id`, `name`, or `null`) and `note`, and `GET promo-codes?for_member=` lists a member's.
- **One offer to many members** (ADR 0062), for owners and managers: `POST promo-code-offers` `{"member_ids": [...], "offer", "discount", ...}` (the same terms, up to 500 members) gives each their own code under the offer's name; `201` with `given`, `skipped` (archived, being erased, at another branch or another gym's) and the codes. Promo codes have `offer`, `GET promo-codes?offer=` lists an offer's, and a single code takes `offer` too. In the discounts insight's `top`, an offer's codes count as one, with `source` `offer`.
- **Classes on visit packs** (ADR 0063): memberships have `visits_held` beside `visits_used`. A class booked through a visit pack's plan holds its day's visit and uses it once marked; booking without a visit free, and no class pass to fall back on, is a `422` on `member_id`: "No visits left on the member's visit pack, counting classes booked…". The door list's `visits_left` leaves held visits out, with one more on a day a booked class holds.
- **Invoices** (ADR 0071): `GET charges` gives the price list (`id`, `name`, `price`) to anyone who raises invoices or takes their payments. Owners, managers and receptionists raise them: `POST invoices` `{"member_id", "branch_id", "lines": [{"charge_id"?, "description"?, "quantity"?, "unit_price"?}], "due_on"?, "note"?}`, a line from the price list taking the charge's name and price unless given, a typed one needing `description` and `unit_price`, quantity 1 to 99 (1 when left out), up to 20 lines. `GET invoices` (`?member_id=&status=open|part_paid|paid|cancelled&overdue=1`, 50 a page) and `GET invoices/{id}` for them and accountants, at their branches; `POST invoices/{id}/cancel` `{"reason"}` for owners and managers, a `422` on `invoice` once something is paid on it (void the payment first); its open link is cancelled with it. Money as for a pass: `POST invoices/{id}/payments` and `/payment-link`. An invoice answers with `number`, `member`, `branch`, `status`, `issued_on`, `due_on`, `overdue`, `lines` (`charge_id`, `description`, `quantity`, `unit_price`, `amount`), `total`, `amount_paid`, `balance_due`, `note`, `issued_by`, `cancelled`. Payments and payment links have `invoice` (`id`, `number`) when they pay one; members' balances, Members who owe and the "Owes money" filter count invoices; the dashboard's money has `invoices_net`.
- **Repeating invoices and overdue** (ADR 0072): for those who raise invoices (accountants see them): `GET repeating-invoices` (`?member_id=&status=running|stopped`, the next to run first, 50 a page), `POST repeating-invoices` `{"member_id", "branch_id", "lines" (as for an invoice), "frequency": "monthly"|"weekly", "day" (1–28, or 1 Monday to 7 Sunday), "due_after_days"? (0–60, 7), "note"?, "raise_now"? (true)}` raises the first invoice now and repeats from tomorrow (or, with `raise_now` false, raises the first on its day), `GET repeating-invoices/{id}`, `PATCH repeating-invoices/{id}` (any of `lines`, `frequency` with `day`, `due_after_days`, `note`; from the next invoice) and `POST repeating-invoices/{id}/stop` `{"reason"?}`. One answers with `member`, `branch`, `lines` (`charge_id`, `description`, `quantity`, `unit_price`), `total`, `due_after_days`, `note`, `frequency`, `day`, `time` (`08:00`), `starts_on`, `next_run_at`, `stopped`, `stopped_at`, `stop_reason`, `created_by` and its last 10 `invoices` (`id`, `number`, `issued_on`, `due_on`, `cancelled`). Invoices have `repeating` (`id`) or `null`. For the roles that see money, the dashboard's `money` has `overdue_invoices` (`count`, `amount` still owed) at their branches, and `GET reports/overdue-invoices` (`?branch_id=`) is a CSV of each, the longest overdue first.
- **Desk shop and stock** (ADR 0073): `GET products` (`id`, `name`, `price`, `low_stock_at`, and `cost` for the roles that see money) for those who see stock: owners, managers, receptionists and accountants. `GET stock` (`?branch_id=`) gives each product (`product`) with `branches` (`id`, `name`, `in_stock`) at the staff member's branches and `running_low`. `POST stock/deliveries` `{"branch_id", "lines": [{"product_id", "quantity" (1–9999)}], "note"?}` for owners, managers and receptionists answers each product's `received` and `in_stock`; `POST stock/counts` `{"branch_id", "product_id", "counted", "note"?}` for owners and managers answers the `difference`, logged and flagged when short. `GET shop-sales` (`?member_id=&branch_id=&walk_in=1&voided=0|1`, newest first, 50 a page), `GET shop-sales/{id}`, and for owners, managers and receptionists `POST shop-sales` `{"branch_id", "member_id"? (none for a walk-in), "lines": [{"product_id", "quantity"}] (up to 30), "how": "cash"|"telebirr"|"cbe_birr"|"bank_transfer"|"invoice", "reference"? (required for all but cash, refused for cash and invoice), "due_on"? (invoice only)}`; `invoice` puts a member's sale on an invoice to pay later and is a `422` on `member_id` for a walk-in. Too few in stock, an archived product or member are `422`s in the stock rules' words ("Only 3 Protein bar left at Main."). `POST shop-sales/{id}/void` `{"reason"}` for owners and managers voids its payment, or cancels its invoice while nothing is paid on it (a `422` on `sale` otherwise), and puts the stock back. A sale answers with `number`, `member` (or `null`), `branch`, `sold_on`, `lines` (`product_id`, `description`, `quantity`, `unit_price`, `amount`), `total`, `invoice` (`id`, `number`) or `null`, `payments` (`id`, `receipt_number`, `method`, `amount`, `voided`), `sold_by` and `voided`. Payments have `shop_sale` (`id`, `number`) and a `null` member for a walk-in; paying a sale on its own, refunding or voiding a sale's payment are refused (void the sale). The dashboard's `money` has `shop_net` (paid at once at the shop) and `products_running_low`; `GET reports/shop-sales` (one row a line, with cost and margin) and `GET reports/stock` (each product and branch over the period) are CSVs for the roles that see money.
- **Leads** (ADR 0075), for owners, managers and receptionists, those at their branches and those who named none:
  - `GET leads` (`?status=new|contacted|trial|joined|lost`, `?open=1`, `?due=1` to follow up today or before, `?branch_id=`, `?assigned_staff_id=`, `?search=` a name or phone; 50 a page) and `GET leads/{id}`, with its `history`, newest first;
  - `POST leads` `{"full_name", "phone", "source": "desk"|"phone_call"|"social_media"|"referral"|"other", "email"?, "interest"?, "branch_id"?, "next_follow_up_on"?, "assigned_staff_id"?}` answers `201`, or `200` with the lead the phone already had, now with this in its history;
  - `PATCH leads/{id}` changes any of those but the phone; `null` for `assigned_staff_id` or `next_follow_up_on` clears it;
  - `POST leads/{id}/notes` `{"kind": "call"|"visit"|"note", "body", "next_follow_up_on"?}`, `POST leads/{id}/lost` `{"reason"}` and `POST leads/{id}/reopen`;
  - `POST leads/{id}/trial` `{"branch_id", "plan_id"}` with a plan whose `for_trials` is true in `GET plans` registers them as a member (`member_id`) with a free membership from today, once a phone;
  - `GET reports/leads` is the CSV, for owners and managers, and `GET dashboard` has `leads` (`new`, `trials`, `joined`, `share_joined` in percent, `null` with none new) for those who work with them.

  What the rules refuse is a `422` on the field.
- **Refer a friend** (ADR 0076):
  - `POST leads`, `POST members` and `PATCH members/{id}` take who sent them as `referral_code` (however it is typed) or `referred_by_member_id`, never both; on a member it can be recorded until their first plan. The first one recorded stays. A `422` on the field sent says why not: nobody's code, themselves, someone who already had a plan, or another member sent them first;
  - leads have `referred_by` (`id`, `name`, or `null`), and members `referral_code` and `referred_by` (with `recorded_at`), with `friends` (`sent`, `joined`, `rewarded`) on a single member;
  - `GET settings` has `refer_a_friend` (`on`, `reward`, `welcome`), and owners change it with `PATCH settings` `{"refer_a_friend": {"reward"?: "300", "welcome"?: "10%"}}`, `null` for nothing;
  - `GET reports/referrals` (`?from=&to=&branch_id=`) is the CSV, for owners and managers, and an audience's `rules` take `sent_by_a_member`.
- **Paying in parts** (ADR 0077), for owners, managers and receptionists; accountants see it, and trainers get `null`:
  - memberships, training packs and class passes have `due_now`, `parts` (`number`, `due_on`, `amount`, `owed`, `status`) and `agreement` (`id`, `status` `on_time`, `late` or `paid`, `late` (how much), `agreed_on`, `agreed_by`, `note`), or `null` when no parts are agreed;
  - `POST memberships/{id}/agreement` `{"parts": [{"due_on": "2026-12-24", "amount": "500"}, …], "note"?}` agrees them, replacing any before, and answers `201` with the membership; the same under `training-packs/{id}` and `class-passes/{id}`. The parts add up to what is owed, in the order of their dates, from today on; two to 12, or one once something is paid. What the rules or the gym's limits refuse is a `422` on `parts`, with the reason to show;
  - `POST memberships/{id}/agreement/end` `{"reason"}` (and the other two) ends it, for owners and managers; the money is still owed, with no dates;
  - `GET settings` has `pay_in_parts` (`most_parts`, `most_days`), what receptionists may agree, and owners change it with `PATCH settings` `{"pay_in_parts": {"most_parts"?: 0–12, "most_days"?: 1–366}}`, 0 parts leaving it to owners and managers;
  - for the roles that see money, the dashboard's `money` has `late_parts` (`count` of sales, `amount` late) at their branches, `GET reports/late-parts` (`?branch_id=`) is a CSV of each, the longest late first, and an audience's `rules` take `late_with_a_part`.
- **Changing plans** (ADR 0078), for owners, managers and receptionists:
  - `GET memberships/{id}/plan-change` (`?plan_id=`, and `promo_code`, or `discount` with `discount_reason`, as for a sale) says what changing to the plan today comes to, and changes nothing: `plan`, `starts_on`, `ends_on`, `list_price`, `price`, `unused` (`days`, `days_left`, `visits`, `visits_left`, `value`), `credit` (paid already, off the new price), `to_pay`, `left_to_refund`, `still_owed` (on the old plan, for the part used), `memberships_moved` (how many queued ones move to follow it), `places_cancelled` (`class_id`, `class_type`, `branch`, `starts_at` of booked classes the new plan doesn't include) and `can_make`: `false` for a receptionist when it leaves money to give back;
  - `POST memberships/{id}/plan-change` takes the same, with an optional `"payment": {"amount", "method", "reference"?, "branch_id"?}` towards `to_pay` (a desk method, today, the reference for all but cash, `branch_id` for those who work at more than one). `201` with the new membership. Everything is made together or not at all; what the rules refuse is a `422` on `membership`, `plan_id`, `promo_code`, `discount` or the payment's field, such as `payment.amount`;
  - money left to give back is refunded on the old membership with `POST memberships/{id}/refunds`, up to its `left_to_refund`, by owners, managers and accountants;
  - memberships have `changed_to`, `changed_from`, `unused_value` and `left_to_refund`, as in the members app. Payments have the method `plan_change` for money moved, which is in no total of money taken, can't be recorded by hand and can't be voided.
- **Shifts and clocking in** (ADR 0079). Moments come with the gym's offset; what the rules refuse is a `422` on the field:
  - everyone: `GET my-shifts` (`?from=&to=`, today to four weeks ahead unless given, up to 62 days back) lists their own shifts: `day`, `starts_at`, `ends_at`, `minutes`, `branch`, `state` (`to_come`, `late`, `in`, `out`, `worked`, `missed`, `not_checked` when no screen at the branch showed a code), `came_at`, `went_at`, `minutes_late`, `minutes_early`, `changed` (by hand) and `note`. `GET staff-hours/mine` (`?month=YYYY-MM`) is their month;
  - **clocking in** needs the 4 digits the screen at the branch shows. `GET clock-in` gives `clocked_in` (or `null`), the `branches` with a screen, and the `shift` going on or starting within two hours; show the button only when `branches` isn't empty or they are in. `POST clock-in` `{"branch_id", "code"}` (`201`) and `POST clock-out` `{"code"}`. A wrong code is a `422` on `code`, and after five the person waits 10 minutes. The code changes every minute and the one before still works, so don't keep it or send it later: clocking in needs the internet;
  - `GET staff-in-now` (`?branch_id=`) lists who is in at their branches (`staff`, `branch`, `clocked_in_at`); `late`, who hasn't come for a shift going on, is `null` for receptionists and trainers;
  - owners, managers (their branches) and accountants: `GET rota` (`?day=YYYY-MM-DD` any day of the week, `?branch_id=`) gives `starts_on`, `ends_on`, `last_day` (how far shifts are made) and each person's `shifts` (those taken off the rota in the state `off`), `minutes` and `time_off`, its `reason` for owners and managers only. `GET staff-hours` (`?month=&branch_id=`) gives each person's `shifts`, `planned_minutes`, `worked_minutes`, `extra_minutes` (for no shift), `times_late`, `late_minutes`, `times_left_early`, `early_minutes`, `missed` and `to_check`, and `GET reports/staff-hours` (`?from=&to=&branch_id=`) the CSV;
  - owners and managers set the rota: `GET/PUT staff/{id}/week` `{"hours": [{"weekday": 1-7, "branch_id", "starts_at": "06:00", "ends_at": "14:00"}]}`; `PUT staff/{id}/shifts` `{"day", "shifts": [{"branch_id", "starts_at", "ends_at"}], "note"?}` for one day alone, empty when they don't work; `POST shifts/{id}/take-off` `{"note"?}`; `POST shifts/{id}/undo` (`204`; a day to come follows the week again, so its shifts may have new ids); `POST staff/{id}/time-off` `{"starts_on", "ends_on", "reason"?}` and `DELETE staff-time-off/{id}`. An end earlier than its start is the next morning. A trainer's week and time off are their Trainer hours (above), and a `422` here;
  - `GET clock-ins` (`?staff_id=&branch_id=&from=&to=&status=to_check|in|by_hand|removed`, 50 a page) lists times, with the `shift` each was for (`null` for extra time), `to_check` when closed for someone who forgot to clock out, and its `changes`. Owners and managers `POST clock-ins` `{"staff_id", "branch_id", "clocked_in_at": "2026-12-07T06:00:00+03:00", "clocked_out_at"?, "reason"}`, `PATCH clock-ins/{id}` `{"clocked_in_at", "clocked_out_at"?, "reason"}` (left out means still in) and `POST clock-ins/{id}/remove` `{"reason"}`, up to 62 days back; a manager can't change their own (`403`);
  - `GET settings` has `shifts` (`late_after_minutes`), and owners change it with `PATCH settings` `{"shifts": {"late_after_minutes": 0–120}}`. The screens that show the code are set up in the panel.
- **Time off and swaps** (ADR 0085), in the inbox and by push only. What the rules refuse is a `422` on the field:
  - **asking for time off**, everyone but owners: `POST leave-requests` `{"kind": "annual|sick|unpaid|other", "starts_on", "ends_on", "reason"?}`, up to 31 days back, or from today for a trainer; `POST leave-requests/{id}/withdraw` while it waits. A trainer's own `POST trainer-time-off` and `DELETE trainer-time-off/{id}` answer `403` with a message to ask instead, unless the gym doesn't use shifts;
  - `GET leave-requests` (`?status=waiting|approved|refused|withdrawn`, 50 a page) lists their own and, for owners and managers, those of the staff they manage, with `can_answer` and `can_withdraw`: show the buttons by them. `GET leave-requests/{id}` adds the working `days` and `minutes` it takes, `left_after` (annual days left by the end of each leave year, below zero when over), a trainer's `sessions` and `classes` on those days, and `others_off` (names) for who answers;
  - **answering:** `POST leave-requests/{id}/approve`, or `/refuse` with `{"note"?}`, which the person sees. Approving a trainer's cancels their sessions on those days and tells the members;
  - **days left:** `GET leave/mine`, and `GET leave` for owners and managers; `PUT staff/{id}/leave` sets one person's days;
  - **swapping**, all but owners and trainers: `GET shifts/{id}/colleagues`, for one of their own shifts, lists who it can be swapped with, `can_take` and the `exchanges`, the colleague's shifts it could be exchanged for. `POST shift-swaps` `{"shift_id", "colleague_staff_id", "back_shift_id"?, "note"?}`, or `{"shift_id", "for_everyone": true, "note"?}`;
  - `GET shift-swaps` (`?waiting=1` for those waiting for them) gives `status` (`asked`, `accepted`, `approved`, `declined`, `refused`, `withdrawn`, or `lapsed` when the shift started or changed), `shift`, `in_return`, and `can_accept`, `can_decline`, `can_withdraw` and `can_approve`. `POST shift-swaps/{id}/accept`, `/decline`, `/withdraw`, `/approve` and `/refuse` `{"note"?}`. Two may agree to an offer at once: the second gets a `422`, so load the list again;
  - shifts have `swapped_with`, a name or `null`. `POST staff/{id}/time-off` and `POST trainer-time-off` take an optional `kind`, `other` when left out.
- **Staff pay** (ADR 0080). Managers never see it, receptionists and trainers only their own; what the rules refuse is a `422` on the field:
  - everyone: `GET my-pay` gives the months they were paid for, newest first, each as on its payslip (`month`, `basis`, `rate`, `earned`, `taken_off`, `net`, `paid_on`, `method`, `reference`, `lines`), and `advance_left`, what is left to give back of their advances. A month shows only once it is paid; `method` is `null` when an advance took it all;
  - owners and accountants: `GET staff-pay` (`?month=YYYY-MM&status=preparing|waiting|approved|paid&branch_id=`) gives each person's `status`, `basis` (`monthly`, `hourly`, `sessions`), `rate`, `earned`, `taken_off`, `net` and what to look at first: `to_decide` (suggestions that don't count yet), `clock_outs_to_check`, `needs_agreement_in_writing` and `salary_expenses` (what Salaries expenses already name them for, or `null`). With them come the `totals` of those listed and `not_set`, who works here with no pay set. An accountant of some branches gets those whose branches are all theirs;
  - `GET staff-pay/{staff id}` (`?month=`) adds the `lines` (`kind`, `amount`, below zero when taken off, `note`, and `details`, the figures it comes from), the `suggestions` (`amount`, `decided`, or `null` while nobody has) and who sent, approved and paid it;
  - line kinds are `salary`, `hours`, `sessions`, `extra_hours`, `carried` (changes to the month before), `addition`, `missed`, `late`, `unpaid`, `deduction`, `advance`, `income_tax` and `pension`, and `allowance` and `repeating_deduction`, which repeat every month and have their name in `note`; show a word for each, and ignore `details` you don't know;
  - owners `POST staff-pay/{staff id}/approve` `{"month": "2026-11", "net": "7350.00", "agreed_in_writing"?: true}`, `net` being the amount they were shown: a `422` on `net` means it changed since, so load it again and show it. A `422` on `agreed_in_writing` means the gym takes more than a third off, which needs the person's written agreement;
  - owners and accountants `POST staff-pay/{staff id}/mark-paid` `{"month", "method", "paid_on": "2026-12-01", "reference"?}` once it is approved, which adds the expense and tells the person. `method` and `paid_on` are left out only when `net` is zero. A `422` on `month` means the pay is in a bank file, which is marked paid or cancelled in the panel (ADR 0086);
  - everyone: `GET my-pay/account` gives the bank account their pay goes to (ADR 0086): `in_use`, `waiting` for an owner and the last one `refused` with its `refuse_reason`, each or `null`, and the `banks` to choose from (`value`, `name`). `PUT my-pay/account` `{"bank", "other_bank"?, "holder_name", "number", "number_confirmation"}` enters one, `other_bank` being the name when `bank` is `other`; it waits for an owner, and the one in use stays until then. `DELETE my-pay/account` removes the one in use, or else the one waiting;
  - owners: `GET pay-accounts` lists those waiting, each with the `staff` member and what is `in_use` now. `POST pay-accounts/{id}/confirm`, or `/refuse` `{"reason"}`, which they read; a `404` or `422` means it changed since, so load the list again;
  - setting what people are paid, preparing a month, sending it back, giving advances, amounts that repeat, bank files, and tax and pension are in the panel only.
- **The platform's bill** isn't a topic staff choose: its messages always reach owners by inbox, push and SMS, waiting for 07:00 when sent at night, and they come even while the gym is paused.

### Reason codes

Checked in this order; the first that applies is the answer.

| Code | Meaning |
|---|---|
| `CREDENTIAL_INVALID` | Not a GQ1 code, an unknown credential or one of another gym, or a code that doesn't match. No member is shown. |
| `CREDENTIAL_REVOKED` | The credential was replaced by another phone, or its phone signed out |
| `CODE_EXPIRED` | The code is more than one 30-second step away from the server's time |
| `CODE_ALREADY_USED` | This code, or a later one, was already scanned |
| `OUTSIDE_HOURS` | The branch is closed now, by its opening hours or a closure such as a holiday |
| `MEMBERSHIP_NONE` | No membership today: none, not started yet, or cancelled |
| `MEMBERSHIP_EXPIRED` | The membership ended |
| `MEMBERSHIP_FROZEN` | The membership is frozen today |
| `BRANCH_NOT_ALLOWED` | The membership isn't valid at this branch |
| `VISITS_USED_UP` | Every visit of the pack is used or held for booked classes, and the member hasn't come in today, or booked a class today |
| `ALREADY_CHECKED_IN` | The member was let in a few minutes ago (`rules.check_in_again_minutes`, 5 unless the gym changed it) |

## Not built yet

- The member's photo on the members app's QR screen.
