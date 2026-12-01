# ADR 0058: Discounts on training and class passes

- **Status:** Accepted
- **Date:** 2026-12-01

## Context

Promo codes (ADR 0030), discount groups (ADR 0032) and discounts typed at the desk (ADR 0007) all worked only on memberships. Personal training (ADR 0052, 0053) and class passes (ADR 0057) were always sold at list price, so a gym couldn't run a training offer, give students a cheaper class card, or knock something off for a loyal member.

Codes, groups and pricing live in Memberships, and Training and Classes may not depend on Memberships.

## Decision

### The domain rules

- **The `Discount` value object moves to the Shared kernel.** `Shared\Discount\Discount` is plain PHP, so any domain can apply one.
- **`Sale` describes what is being sold.** A `Memberships\Pricing\Sale` gives the kind (`SaleKind`: plan, training, class pass), the id among that kind, a name and the list price. The desk and the app build one for a training package or a pass type, so Memberships prices them without knowing Training or Classes.
- **One place still decides the price.** `Pricing::bestFor(member, plan or sale, today, ?code)` gives the lowest of:
  - the list price;
  - the member's group price, when the group applies to that kind;
  - the code's price.

  Discounts are never combined, and a tie goes to the group.
- **What a sale records.** `SalePrice` (Shared) is the list price, the price paid, and when that is less, the reason and the code or group id. `PriceChoice::toSalePrice()` gives it from a choice, and `SalePrice::typed()` from a typed discount.
- **Packs and passes.** `TrainingPack::sell()`/`buyInApp()` and `ClassPass::sell()`/`buyInApp()` take a `SalePrice`.
  - Training packs and class passes now keep `list_price_minor`, `discount_reason`, `promo_code_id` and `discount_group_id`, with the same checks as memberships: price at most the list price, and a reason exactly when it is less.
  - They reference codes and groups by id only, with database foreign keys but no model relations.

### What a code covers

- **Plans.** As before, all plans or chosen ones, and now also none (`covers_plans`).
- **Training packages and class passes.** Each is none, all or chosen (`training_cover`, `class_passes_cover`, `promo_code_training_package`, `class_pass_type_promo_code`).
- **Existing codes** stay plans-only.
- **Uses.** A code's uses, and once-per-member, count memberships, training and passes sold with it (`PromoCode::USES_SQL`, `withUsesCount()`).
- **Where it's set.** On the **Promo codes** form under **What it covers**, and in the staff API: `covers_plans`, `training_cover`, `training_package_ids`, `class_passes_cover`, `class_pass_type_ids`.

### What a group applies to

- **The settings.** A discount group applies to memberships (on by default), training and class passes, as ticked (`applies_to_memberships`, `applies_to_training`, `applies_to_class_passes`).
- **Existing groups** stay memberships only.
- **Where it's set.** On the **Discount groups** form, and in the staff API.

### At the desk

- **The form.** **Sell training** and **Sell class pass** get the membership sale's fields (`SaleDiscountFields`):
  - a promo code, which anyone who sells may use;
  - a discount with a reason, for owners and managers only, never with a code;
  - a hint showing the price the member will pay.
- **The staff API.** `POST training-packs` and `POST class-passes` take `promo_code`, or `discount` and `discount_reason` (`SalePricing`), with the same rules.
- **What the answer and log show.** Answers add `list_price` and `discount_reason`. The money log adds "(list price …; reason)".

### In the members app

- **Prices.** `GET training-packages` and `GET class-pass-types` give `price_with_code` (with `?promo_code=`), `your_price` and `your_discount`, as plans do.
- **Buying.**
  - Purchases take `promo_code` and charge the member's price.
  - The Chapa link keeps the list price and the code or group, so the training or pass records them once paid.
  - A discount that makes it free is a `422` on `promo_code`, to be sorted out at the desk.

### The discounts report

The **Discounts** CSV now also lists training and class passes sold below list price at the branches. It has a **Sold** column (membership, training, class pass) and a **Name** column (plan, package or pass).

## Consequences

- **Offers on everything a gym sells,** from one set of codes and groups, priced in one place.
- **Domain dependencies are unchanged.** Training and Classes still don't know Memberships; they record a price and ids.

### Deferred

- A code for one member only.
- Discount totals on the dashboard.
- Counting a class as a visit on a visit pack (ADR 0016).
