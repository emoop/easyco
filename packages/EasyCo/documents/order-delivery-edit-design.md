# Order delivery edit — design (COUR-2c)

Status: stages 1 (§0.1) and 2 (§F) are built; stage 3 (the dialog and computed price, pending payments only) is built; stage 4a (the manual price, pending payments only; marked in `orders.shipping_price_is_manual`; for the same method and kind the «computed» price is the stored one) is built; stage 4b (settled payments, the balance `App\Orders\OrderDeliveryBalance`, «Преизчисли цената») is built. All of COUR-2c is built. Base of the design: `main` at `33ec5bb`. Line numbers are of that commit.

Changing an order's delivery in the admin: delivery kind (address / office / locker), method and courier, office or locker, street address, delivery price.

## 0. What the code does today

| Fact | Where |
|---|---|
| An order is edited only in `placed` / `confirmed`, never when anonymised | `app/Services/OrderEditor.php:182,197`; `Order::assertEditable()` `packages/EasyCo/Order/src/Order.php:1014-1023` |
| Any settled payment refuses the whole edit; an unreconciled bank receipt refuses it too | `OrderEditor.php:208-216` |
| A live voucher blocks the edit, but only in `confirmed` / `shipped` | `app/Shipments/OrderEditGuard.php:20,24-27`; `OrderEditor.php:203` |
| Live = `requesting`, `created`, `unknown`, `cancel_requested` | `packages/EasyCo/Shipments/src/Enums/ShipmentState.php:21-24` |
| Shipping amount, method name and code, courier, delivery type and service code are `readonly`; an edit never re-prices shipping | `Order.php:94-96,128-130,1037-1045`; `shipping-domain-design.md` §7.1 |
| The delivery snapshot is replaced by `reviseDelivery()`; `OrderDeliveryChange` carries no point name or kind | `Order.php:1057-1128`; `app/Services/OrderDeliveryChange.php` |
| The edit dialog's delivery section has a free-text courier, a read-only point reference and no picker | `app/Filament/Resources/OrderResource.php:2460-2508` |
| A changed pending payment is voided and reissued | `OrderEditor.php:308-314`; `app/Services/PendingPaymentReissuer.php:82-108` |
| Checkout prices delivery by zone, method rules, free set per kind and the `shipping.quotes` filter; the quote needs a live Cart | `app/Services/ShippingQuoteService.php:235-348,452-477`; `CheckoutShippingResolver.php:68-140` |
| A chosen point is judged by our id only and copied to `order_pickup_points` (one row per order) | `app/Http/Controllers/Api/CheckoutController.php:221-240`; `app/Couriers/PickupPointChoice.php:47-111` |
| `orders.carrier_code` = the integration code, else the courier name, else the method name; empty for a street order | `resources/js/storefront-checkout.js:1751,1991` |
| The voucher takes the locker from `order_pickup_points`, the COD amount from the pending COD payment | `app/Shipments/ShipmentRequestAssembler.php:42-45,89-107` |
| No invoice is ever issued. `order_invoice_details` is only the customer's request: no number, no status | `database/migrations/2026_10_18_000002_create_order_invoice_details_table.php:11-20` |
| One settled payment per order, enforced by the database | `packages/EasyCo/Payment/database/migrations/2026_09_28_000003_…:62-64` |

### 0.1 Two defects found while reading (both FIXED in stage 1)

As built: the editor removes the `order_pickup_points` row when the delivery it described changes, and every reader trusts a row only while it matches (`App\Couriers\PickupPointMatch`: the order is delivered to a pick-up point, its `carrier_code` is the row's and its `pickup_point_reference` is the row's `external_ref`). `openAttempt()` locks the order row and refuses `order_changed` when `edit_revision` moved, and (stage 2) `order_not_confirmed` when the order is no longer confirmed. The text below describes the code before the fix.

1. **A parcel can go to the old locker.** The current edit dialog never touches `order_pickup_points`. Change a BOX NOW locker order to a street address: `carrier_code` stays (the field is always visible), the point row stays, and the assembler does not look at the order's delivery type (`ShipmentRequestAssembler.php:42-45`; the settlement falls back to the row's, `:55`). A voucher can then be created for the old locker. The «office closed» attention also reads the stale row (`app/Orders/OrderAttention.php:77-78`).
2. **An edit and a voucher creation can cross.** `ShipmentService::create()` reads the order and builds the draft outside any transaction (`app/Shipments/ShipmentService.php:99,116`); `openAttempt()` inserts the row without locking the order (`:143-160`). An edit committed in between passes the live-voucher check, and the voucher is sent with the old destination or COD amount.

Stage 1 fixed both.

## A. UX

**Where.** A header action «Промени доставката» on the card «Доставка» of the order page (`OrderResource.php:633-682`), like «Редактиране» on the lines card (`:854`). Permission `ORDER_MANAGE`. A modal, compact like the page, `columns(['default' => 1, 'sm' => 2])`.

The delivery section leaves the «Редактиране» dialog (`:2460-2508`), so there is one path. That dialog keeps lines, promotion code and reason.

**Form** (rows of two):

| Row | Address | Office / locker |
|---|---|---|
| 1 | «Вид доставка» («Адрес» / «Офис» / «Автомат») · «Държава» | same |
| 2 | «Населено място» (search) · «Куриер и метод» | same |
| 3 | «Пощенски код» · «Област» | «Офис» or «Автомат» (list) · «Не намирам офиса в списъка» |
| 4 | «Улица и номер» · «Допълнение» | only if described: «Адрес или описание на офиса» |
| 5 | «Име» · «Фамилия» | same |
| 6 | «Телефон» | same |
| 7 | «Задай друга цена» · «Цена на доставката» and «Причина за цената» | same |
| 8 | «Бележка към промяната» (optional) | same |

- «Куриер и метод» lists only what checkout would offer for this destination and kind: the matched zone's available methods, grouped by courier, labelled «Speedy — До офис (6,50 €)». Never free text. Changing kind, country or settlement clears the method and the point.
- Place and points come from `PickupPointLists::settlements()` / `points()` called server-side (the same code as `GET /api/shipping/settlements` and `/pickup-points`, `routes/api.php:116-119`), in checkout's two steps (`storefront-checkout.js:1498-1506`): before a courier method is picked the place search covers all settlements (`kind=address`), which is enough to match the zone and list the methods; once picked, it is that courier's places and points for the kind, and a place the courier does not have is cleared. No map.
- A method whose courier has no list shows the described-point text field, as checkout does (`PickupPointChoice::pickerCarrier()`, `:24`).
- An address in a country without settlement data: «Населено място» is a plain text field.
- The form opens filled with the current delivery.

**Preview** (live, above the submit button):

```
Доставка:   6,50 € → 0,00 €   (разлика −6,50 €)
Общо:      46,50 € → 40,00 €
При доставка клиентът ще плати 40,00 € (беше 46,50 €)
```

The last line is one of:

- pending COD: «При доставка клиентът ще плати X (беше Y)»;
- pending bank transfer: «Клиентът дължи X по банков път (беше Y). Уведомете го — системата не изпраща писмо.»;
- settled, new total higher: «Клиентът дължи X»;
- settled, new total lower: «Връщаме X»;
- no change: «Сумата не се променя».

**After saving**, for an order that has had a delivery change and whose money is already taken, the delivery card and the money summary show «Клиентът дължи X» or «Връщаме X» until the figures match (rule in §C). No refund is made automatically.

**Validation messages**

| Case | Text |
|---|---|
| No zone / no method for the destination | «Няма метод за доставка до това населено място.» |
| No method picked | «Изберете куриер и метод.» |
| Point unknown, inactive or of another courier / kind | the checkout's own `checkout.pickup.unavailable_choice` |
| Override without reason | «Напишете причина за ръчната цена.» |
| Override not an amount, or negative | «Въведете сума, 0 или по-голяма.» |
| New price below shipping already refunded | «Вече са върнати X за доставка; цената не може да е по-ниска.» |
| Order changed meanwhile | the existing stale-edit message (`StaleOrderEditException`) |
| Computed price differs from the previewed one | «Цената се промени на X. Прегледайте и запазете отново.» |
| Payment method not allowed for the new delivery | «Методът на плащане не се предлага за тази доставка.» |
| Nothing changed | «Няма промени.» |

**Locked.** Tooltips do not work on a phone, so the reason is also a muted line in the card.

| State | Button | Text |
|---|---|---|
| Live voucher | disabled | «Има активна товарителница. Първо я анулирайте, после променете доставката и създайте нова.» |
| Live voucher `unknown` / `requesting` | disabled | «Статусът на товарителницата не е ясен. Проверете я в блока «Товарителница».» |
| `shipped`, `delivered` | disabled | «Пратката е изпратена — доставката не може да се променя.» |
| Unreconciled bank receipt | disabled | «Има получен превод, който не е осчетоводен. Приключете го първо.» |
| `cancelled`, `refunded`, anonymised | hidden | — |
| Issued invoice (no source today, see §B) | disabled | «Има издадена фактура — доставката не може да се променя.» |

## B. Domain

**Owner of the change: `Order`.** Statuses: `placed` and `confirmed` only. `shipped`, `delivered`, `cancelled`, `refunded` are not editable. (The docblock of `OrderEditGuard.php:12-15` says a delivered order stays editable; `OrderEditor` has refused `delivered` all along.)

**New domain method** (shipping fields lose `readonly`):

```php
Order::reviseShipping(Money $shipping, ?string $methodName, ?string $methodCode,
    ?string $courier, ?string $deliveryType, ?string $serviceCode): void
```

It calls `assertEditable()`, `normalizeShipping()` and `normalizeShippingFacts()` and recomputes `total = subtotal − discount + shipping` (the database CHECK `orders_total_formula_check` still holds). `reviseDelivery()` is used as is. This changes «shipping is fixed at construction»: amend `Order.php`'s docblock, `shipping-domain-design.md` §7.1 and `order-editing-design.md` §1 in the same stage.

**New app service `App\Services\OrderDeliveryChanger`.** Separate from `OrderEditor`: no lines, no stock, no `Transaction`, and a different money gate (settled payments are allowed; owner's decision 5). `OrderEditor` loses its `$delivery` argument once the old section is removed.

Before the transaction: price the destination (below), a carrier is never called under a lock. Then in one transaction:

1. `findByIdForUpdate`; refuse anonymised; compare `edit_revision`; status gate.
2. Refuse if `ShipmentRepository::findLiveByOrderId()` is not null, **in any status**.
3. Refuse if an invoice is issued (`assertNoIssuedInvoice()`, today always passes).
4. `PaymentReceiptReader::assertReconciled()`.
5. Re-check the point with `PickupPointChoice::resolve()` — only if method or point changed (an unchanged point that has since closed does not block a phone correction).
6. Recompute the local price; compare with the previewed one.
7. Check the payment method with `PaymentMethodDescriptor::isAvailable()` (new total, country, kind), as `CheckoutOrchestrator.php:743-759` does — for a pending payment only (2026-12-04): with a settled payment the money is already in.
8. `reviseDelivery()`, `reviseShipping()`, `bumpEditRevision()`, save.
9. Replace the `order_pickup_points` row (delete, then `PickupPointChoice::store()`); delete only for an address or a described point.
10. Void and reissue the pending payment if the total changed.
11. One `order_events` row (§E).

**What is stored**

| Field | Value |
|---|---|
| `delivery_type`, address fields, `settlement`, `pickup_point_*`, recipient, phone | as checkout would write them; pickup point name, address, kind and reference come from our point row, never from the form |
| `carrier_code` | pickup: integration code, else courier name, else method name; address: null, as checkout (open question 13) |
| `shipping_method_code` / `_name` / `shipping_courier` / `shipping_delivery_type` / `shipping_service_code` | from the chosen method's quote |
| `shipping_minor`, `total_minor` | new price; recomputed total |
| `order_pickup_points` | the new point snapshot, or no row |
| `order_placement_snapshots` | **untouched**: it keeps what the customer chose |
| `parcel_weight_grams`, lines, discount | untouched |

Identity keys (`place_key`, `phone_key`) refresh by themselves on save (`EloquentOrderRepository`).

**Pricing.** Add `ShippingQuoteService::offersForOrder(...)`: the same zone match, `ShippingRateCalculator`, carrier path and `shipping.quotes` filter as checkout, without a Cart, handles or pricing hash. Inputs:

- goods after discount = `order.subtotal − order.discount` (stored; products are not re-priced);
- rate lines = the order's current lines (`OrderCurrentLinesResolver`); shipping class is read live from the variation (it is not snapshotted on the line);
- weight = the snapshotted `unit_weight_grams`, by `ParcelWeight::sum()`;
- the filter context gets `cart_id = ''` plus `order_id`.

**When the price is recalculated:** when the method or the delivery kind changes. (A different zone always means a different method, since a method belongs to one zone.) Same method and kind — another office, a corrected street — keeps the stored price.

**Override.** Staff amount replaces the computed one; reason required. No quote handle is involved. The history keeps both the computed and the charged amount.

**Concurrency and idempotency**

- Two staff: the order lock plus `edit_revision`; the second save is refused as stale. A line edit and a delivery change share the counter.
- Rates or the point list changed between preview and save: the server recomputes; the form posts `expected_shipping_minor`, and a difference refuses.
- Voucher being created: `openAttempt()` locks the order row and compares `edit_revision` with the value the draft was built from; mismatch → new refusal `order_changed`. Then either order of events is safe: the change sees the live row, or the voucher sees the new revision.
- Double submit: the second one is stale. A submit with nothing changed writes nothing.

## C. Money

Products and their discounts never change. `total = subtotal − discount + shipping`.

| Payment state | Effect of a new total |
|---|---|
| Pending, answered (COD or bank transfer) | `PendingPaymentReissuer::reissueFor()` — old row voided, new row with the new total. This is the amount to collect. Same total: untouched |
| Pending, never answered (`attemptedAt` null) | refuse a change that alters the total: there is nothing safe to reissue |
| Unreconciled bank receipt | refused (locked) |
| Settled | the payment is **not** touched; the page shows the difference |
| New total 0 | `voidOnly()`; a later increase has no pending row, so refuse it. Practically only when goods are 0 |

**Balance shown for a settled payment** (computed, never stored), with `P_owes` = max(expected amount, settled amount), `P_ret` = min(expected amount, settled amount) (open question 3; the two differ only after an accepted bank mismatch), `R` = refunds counting against that payment (owed ones included), `T` = new total:

- `T > P_owes` → «Клиентът дължи T − P_owes»;
- `P_ret − R > T` → «Връщаме P_ret − R − T»;
- otherwise nothing.

Shown only for an order that has a delivery change, and not once it is `cancelled` or `refunded`.

**Refunds stay manual**, through «Върни пари» (`MoneyOnlyRefunder`). One catch: a shipping refund is capped at the order's **current** shipping minus shipping already refunded (`app/Services/RefundCapGuard.php:157-165`). After the price is lowered, the difference must be entered as «Корекция», not «Доставка». The «Връщаме» line says so: «Върнете сумата като корекция.»

**A «Клиентът дължи» on a settled order cannot be recorded as received** (one settled payment per order). Shipping is not blocked either: `ship()` only asks that some payment is settled (`OrderStatusChanger.php:811-828`).

**Examples**

| Case | Before | After | COD pending | Bank transfer received |
|---|---|---|---|---|
| Free BOX NOW → paid Speedy (goods 40,00) | 40,00 + 0,00 = 40,00 | 40,00 + 6,50 = 46,50 | void 40,00, new 46,50 | «Клиентът дължи 6,50 €» |
| Paid Speedy office → BOX NOW, free over 100,00 (goods 120,00) | 120,00 + 5,00 = 125,00 | 120,00 + 0,00 = 120,00 | void 125,00, new 120,00 | «Връщаме 5,00 €» (as «Корекция») |
| Override to 0, reason «Наша грешка» (goods 40,00) | 40,00 + 6,50 = 46,50 | 40,00 + 0,00 = 40,00 | void 46,50, new 40,00 | «Връщаме 6,50 €» |

## D. The next BOX NOW voucher

The lock means no voucher is live while the change is made; a new one is attempt n+1, created by staff. Nothing is sent to a courier by this feature.

| Sent | Source after the change | Why it is right |
|---|---|---|
| `destination.locationId` | `external_ref` of the replaced `order_pickup_points` row | the new locker |
| `amountToBeCollected` | the one pending COD payment (reissued with the new total, delivery included) | what the customer owes now |
| `invoiceValue` | the same amount for COD, `0.00` for prepaid (`BoxNowDeliveryRequest.php:121-123`) | same rule as today |
| item `value` | `order.subtotal` (`:124-128`) | goods only; a delivery change does not move it |
| recipient, phone | the order's | the corrected ones |
| weight | `parcel_weight_grams` | goods unchanged; size is picked at creation |

Limits to know:

- A COD total above 5 000 is refused at creation (`BoxNowDeliveryRequest.php:21`).
- A settled bank-transfer order is `prepaid`: an extra «Клиентът дължи» is **not** collected by the parcel.
- A change away from BOX NOW hides the voucher block, including the history of cancelled attempts (`VoucherBlock.php:48-66`). The rows stay in the database.
- A described locker (no reference) gets no one-click voucher (`not_a_locker_order`).

## E. History and events

**History.** New `OrderEventType::DELIVERY_CHANGED = 'delivery_changed'` (`app/Enums/OrderEventType.php`; the column is a string, no migration). Both statuses null, no `transaction_id`. Who and when are the row's `staff_id`, `staff_name`, `occurred_at`. `reason` is a Bulgarian line with from → to:

```
Доставка: Speedy · офис «Младост 1» (№ 123) → BOX NOW · автомат «Mall» (№ 4567).
Цена: 6,50 € → 0,00 € (ръчно, изчислена 3,00 €; причина: Наша грешка). Общо: 46,50 € → 40,00 €.
```

Street addresses, recipient and phone changes are written from → to in the same line. This is order history, not a log, and the retention anonymisation already blanks `order_events.reason` (`app/Privacy/OrderAnonymiser.php`).

**Hooks**, both through `AfterCommit`, never for a refused or rolled-back change:

| Hook | Payload |
|---|---|
| `order.delivery_changed` (new) | `(Order $order, DeliveryChangeSummary $change, HookEventContext $context)` |
| `order.edited` (existing) | `(Order $order, int $revision)` — still fired, as a delivery-only edit fires it today |

`DeliveryChangeSummary` (readonly, no personal data): `orderId`, `revision`, `oldMethodCode`, `newMethodCode`, `oldCarrierCode`, `newCarrierCode`, `oldKind`, `newKind`, `oldPointRef`, `newPointRef`, `oldShippingMinor`, `computedShippingMinor`, `newShippingMinor`, `oldTotalMinor`, `newTotalMinor`, `currency`, `priceOverridden`, `destinationChanged`.

`$context->eventKey` = `oe:<id>`. `$context->reason` is the history line and **holds personal data**: a listener must not log it. Logs get ids and closed codes only. Add the Hook Reference row in `extensibility-design-and-hooks.md`.

## F. The «Куриер» list in the shipping method form

Today: `TextInput` with a datalist of used names (`ShippingMethodResource.php:208-211,317-327`), stored as `shipping_methods.courier`, a display name that groups methods (`ShippingCourier.php`). It is separate from `carrier_code` («whose offices», `:278-286`), which stays as it is.

Change: a searchable `Select` with «Добави нов куриер» (`createOptionForm`).

- Options = installed couriers' display names (`CourierDirectory::installed()`) ∪ distinct stored `courier` values, de-duplicated by `ShippingCourier::key()`; an installed courier already stored under another spelling (`canonicalCode`) is listed once, under the stored spelling.
- A new name is validated by `ShippingCourier::normalize()`.
- **No migration, no new table.** The stored string stays; the method's current value is always an option.
- A new installed-courier pick stores its name in the store's language, which `canonicalCode()` maps back to the code (`CourierDirectory.php:155`).
- Checkout, quote grouping, order snapshots and `CourierDirectory` do not change.
- The list is not capped at 50 as the datalist is.

## G. Stages

Each ships alone, with the Bulgarian and English lang keys and the full suite green.

### Stage 1 — close the two holes (no new screen)

- Files: `ShipmentService.php`, `ShipmentDraft.php` (carries the revision), `ShipmentResult.php`, `VoucherMessages.php`, `OrderEditor.php` (delete the `order_pickup_points` row when delivery type, courier or point reference changes).
- Tests: an edit between assemble and insert → `order_changed`, no gateway call; locker order edited to address → no row, voucher refused `not_a_locker_order`; recipient-only edit keeps the row; changed courier removes it.
- Owner checks on dev: edit a locker order to an address, no voucher can be made.
- Also: look for orders already affected (a point row on an order whose delivery no longer matches it) and report them; do not change them.

### Stage 2 — courier list in the method form (§F)

- Files: `ShippingMethodResource.php`, `lang/*/shipping.php`.
- Tests: options include installed and stored names once each; a stored free-text value survives a save; a new name is added; `ShippingMethodResourceTest`, `ShippingMethodGroupingResourceTest` stay green.
- Owner checks: open each method, the courier is selected; checkout groups look the same.

### Stage 3 — «Промени доставката» with the computed price (unsettled payments only)

- Files: `Order.php` (`reviseShipping`), new `OrderDeliveryChanger`, `DeliveryChangeSummary`, `ShippingQuoteService::offersForOrder`, `OrderDeliveryChange` (point name, kind), `OrderEventType`, `OrderResource.php` (action, preview, locks; old delivery section removed), `OrderEditFormMapper`, `OrderEditor`, lang and help, the three documents in §B and the Hook Reference.
- Tests: domain total and gates; offers equal the checkout quote for the same goods and destination (zone, free threshold, per class, filter); point checks; pickup row replace / delete; reissue; live voucher in each state; stale revision; price changed since preview; payment never answered; hook once after commit; placement snapshot unchanged.
- Existing `OrderEditActionTest`, `OrderEditKeepsAddressTest`, `OrderEditorTest` use the removed delivery fields: moving those cases to the new action changes tests, so list each for the owner's approval.
- Owner checks: office → another office (same price); BOX NOW → Speedy (price and COD change); a new BOX NOW voucher after cancelling the old one shows the new locker and amount.

### Stage 4 — price override and orders already paid

- Files: `OrderDeliveryChanger`, `OrderResource.php`, a small `OrderDeliveryBalance` reader, lang, help.
- Tests: override needs a reason; override 0; the three examples of §C; settled payment untouched; balance with and without refunds; shipping-refund cap; no automatic refund row.
- Owner checks: mark a bank transfer received, change the delivery both ways, see «Клиентът дължи» / «Връщаме», record the refund by hand.

## H. Open questions for the owner

The owner accepted all 13 recommendations (2026-12-03).

1. **Paid orders.** The editor refuses any order with a received payment. Decision 5 needs the delivery change to be allowed there. Recommend: allow it for delivery only; lines stay refused. **Decided: as recommended.**
2. **Money owed on a paid order** cannot be recorded as received. Recommend for v1: show it, staff collect it outside and add a note; a top-up payment is a separate design. **Decided: as recommended.**
3. **Accepted bank mismatch** (a short or over transfer accepted as final): is `P` the money received or the amount then expected? Recommend: the amount expected, so a forgiven shortfall is not asked for again. **Decided: as recommended.** **Refined 2026-12-04** (the answer was incomplete): money owed is measured from the higher of the expected and the settled amount, money to return from the lower, so nothing forgiven or already paid is asked again and nothing not received or kept as accepted is returned (§C).
4. **Recipient and phone** move to this dialog, and so are locked by a live voucher. Recommend: yes, they are on the voucher too. **Decided: as recommended.**
5. **Same method, new office or street** keeps the price; method or kind change recalculates. Recommend: yes. The alternative (always recalculate) picks up price-list changes made after the order. **Decided: as recommended.**
6. **Who may override the price?** Recommend: `ORDER_DISCOUNT` on top of `ORDER_MANAGE`. **Decided: as recommended.**
7. **Described office** («Не намирам офиса») in the admin, as checkout allows? Recommend: yes, with the note that no one-click voucher is possible. **Decided: as recommended.**
8. **A tracking number typed by hand** (manual couriers) is a voucher the system cannot see as live. Recommend: do not lock; warn «Анулирайте товарителницата при куриера» and offer to clear the number when the courier changes. **Decided: as recommended.**
9. **Telling the customer.** No mail is sent. Recommend: none in v1; a later listener on `order.delivery_changed`. **Decided: as recommended.**
10. **Invoices.** None can be issued today, so nothing is locked by one. Recommend: only the single method in §B step 3; the invoicing module fills it. A customer's invoice *request* does not lock. **Decided: as recommended.**
11. **Line edits do not re-price delivery**, even when they cross the free-shipping threshold. Recommend: leave it; staff can open this dialog, but with the same method nothing is recalculated — so decide whether the dialog needs «Преизчисли цената». Recommend: yes, a button, in stage 4. **Decided: as recommended.**
12. **No method offered** for the destination (no zone, method switched off, courier price unavailable): may staff save with only a typed price? Recommend: no; fix the shipping setup instead. **Decided: as recommended.**
13. **Street orders and `carrier_code`.** Today staff can type a courier on a street order, which drives the tracking link. Checkout leaves it empty. Recommend: store the integration code when the method's courier name maps to an installed courier, else leave it empty; check in stage 3 that no voucher block appears for a street order. **Decided: as recommended.**
