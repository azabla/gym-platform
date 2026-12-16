# ADR 0073: Desk shop and stock

- **Status:** Accepted
- **Date:** 2026-12-16

## Context

Gyms sell water, supplements, towels and the like at the desk, to members and to people who walk in. That money was either not recorded or squeezed into an invoice (ADR 0071), and nobody knew what was on the shelf, what went missing or what each sale earned. Invoice charges are services typed or picked from a price list; shop products have stock that runs out, a cost price and buyers who often aren't members.

## Decision

- **Products** (Billing, `Product`): a name, price, optional cost price (`cost_minor`, a plain column because the money cast can't be null), a low-stock level and archiving. They are their own list, apart from invoice charges. Owners keep them (Gym setup > Products); owners, managers, receptionists and accountants see them. Price and cost changes are in the money log (`product_priced`, `LogsMoneyChanges`).
- **Stock is a ledger** (`stock_movements`): product, branch, change (+/−), kind (`delivery`, `sale`, `sale_voided`, `count`), staff, the sale it belongs to, note and moment. A branch's level of a product is the sum of its changes, never stored twice (`StockMovement::levelOf()`, `levels()`). Changes lock the product rows in id order first, so two sales can't sell the last one twice.
  - **Receive delivery** (owners, managers, receptionists, at a branch they work at): products and quantities in, up to 9,999 each.
  - **Count** (owners, managers): the number on the shelf. The difference is a `count` change, logged as `stock_counted` and flagged when something is missing.
  - **Running low**: a product at or under its level at any of the branches that stock it, or never stocked at any of them (`StockMovement::runningLow()`), shared by the Stock list's filter and the dashboard.
- **Sales** (`ShopSale`, `ShopSaleLine`): numbered per gym (`SALE-1`), at a branch, by a staff member, to a member or a walk-in (no member), with lines (product, name, quantity, price each, amount, and the cost each then). Each product is taken at its price now, lines for one product merged, and the total fixed. A sale is refused for no lines, an archived product or member, a branch the staff member doesn't work at, or more than the branch has ("Only 2 Protein bar left at Main."). It takes the stock out (`sale` changes) and is logged as `shop_sale_recorded`. It is paid in one of two ways:
  - **Paid at once** (`ShopSale::sell()`): one payment for the total through `Payment::receive()`, by cash, Telebirr, CBE Birr or bank transfer, never Chapa. So the receipt, takings, Daily closing (`shop_sales`, `shop_taken`), the cash count and the money log include it like any payment.
  - **Pay later** (`ShopSale::sellOnInvoice()`, members only): an ordinary invoice (ADR 0071) with the same lines is raised and the sale points at it (`shop_sales.invoice_id`). It is owed, paid, reminded and linked like any invoice, so a line holds at most 99. The sale itself takes no payment.
- **Payments for sales.** A payment may pay for a sale (`payments.shop_sale_id`, the one-of CHECK widened to five). `payments.member_id` may be null, but only for a sale's payment (a CHECK). `paidFor()` and `paidForName()` ("Sale SALE-4") know sales. The member's receipt and `payment_succeeded` go only when a payment names a member, so a walk-in's sale messages nobody. A sale's payment can't be refunded, or voided on its own: void the sale.
- **Voiding a sale** (owners and managers, with a reason, logged as `shop_sale_voided` and flagged) voids its payment, or cancels its invoice while nothing is paid on it, and puts the stock back (`sale_voided`). An invoice of a sale can't be cancelled on its own, so the stock always comes back with it.
- **In the panel**, Money > **Shop sales** lists sales at the staff member's branches (filters: status, how paid, walk-ins, member, branch, sold by, days), and a sale's page has its products, payments, history and **Void sale**. **Sell products** is on that list and on a member's page: branch, products with what is left there, the member or a walk-in, and how it is paid, with a running total. Money > **Stock** shows each product's level at each of the staff member's branches, with **Receive delivery**, **Count** and the running-low filter; **Stock changes** lists the ledger. The dashboard shows **Taken at the shop** (`shop_net`: paid at once, since pay-later sales are paid on invoices and count there) and **Running low** (`products_running_low`).
- **Reports.** **Shop sales** (one row a line, with the price, and the cost and margin where a cost price was set) and **Stock** (each product and branch over the period: at the start, received, sold, back from voided sales, counted difference, at the end and worth at cost), for the roles that see money, in the panel and as `GET reports/shop-sales` and `GET reports/stock`.
- **APIs.** Staff: `GET products` (the cost for staff who see money), `GET stock` (`?branch_id=`), `POST stock/deliveries`, `POST stock/counts`, `GET/POST shop-sales`, `GET shop-sales/{id}` and `POST shop-sales/{id}/void`. Members' payments name the sale they paid for (`shop_sale`); a pay-later sale is an ordinary invoice in the app.

## Consequences

- **The desk knows what is on the shelf** and what went missing, and the owner sees what the shop takes and earns.
- **Shop money goes through payments**, so every figure built on payments (takings, Daily closing, the cash count, the money log) includes it without its own code, and a walk-in's payment simply names no member.
- **Members can run a tab** on an invoice without a new kind of debt: what they owe, reminders and paying by link already work.
- **A mistake is undone by voiding the whole sale** and selling again; there are no refunds of one item. Suppliers, purchase orders and selling in the members app are not part of this.
- **Prices and costs are fixed on each line**, so changing a product's price or cost never changes a past sale or its margin.
