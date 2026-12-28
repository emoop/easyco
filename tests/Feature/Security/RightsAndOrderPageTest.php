<?php

namespace Tests\Feature\Security;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\StaffPanelUser;
use App\Services\DeliveryChange\DeliveryChangeRequest;
use App\Services\DeliveryChange\OrderDeliveryChanger;
use App\Services\DeliveryChange\DeliveryChangeRefusedException;
use App\Services\Exceptions\OrderAddLineRefusedException;
use App\Services\Exceptions\RefundPermissionDeniedException;
use App\Services\Exceptions\StaffPermissionDeniedException;
use App\Services\OrderCurrentLinesResolver;
use App\Services\OrderEditor;
use App\Services\OrderPromotionCodeChange;
use App\Services\OrderStatusChanger;
use App\Services\ProductStatusChanger;
use App\Services\RefundStatusChanger;
use App\Settings\Contracts\SiteSettingsRepository;
use DateTimeImmutable;
use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Contracts\PasswordHasher as AccountPasswordHasher;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Product;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use EasyCo\OperationalSales\SaleLine;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRefundRepository;
use EasyCo\Payment\Enums\PaymentRefundStatus;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Enums\PriceListMode;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceList;
use EasyCo\Pricing\PriceListItem;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Role;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Livewire;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\TestCase;

/**
 * SEC-4b (security review 2026-12-09, findings 8 and 9, and the owner's decision on the order-received page):
 *
 *  1. Cancelling an OWED refund needs its OWN permission, `refund_cancel` (Administrator only), checked INSIDE
 *     RefundStatusChanger and fail-closed without an acting staff member; the panel hides the button without it.
 *  2. The order editor's rights are enforced inside the services, not only by the Filament caller: a manual line
 *     discount (ORDER_DISCOUNT) in OrderEditor/OrderLineEditor, a manual delivery price (ORDER_DISCOUNT) in
 *     OrderDeliveryChanger; and a RAISED quantity of an existing line passes PurchasableVariations (SEC-2's one rule).
 *  3. The signed order-received page shows the order's personal data only within one hour of placement; after that
 *     only the number, a neutral sentence and a link to the account.
 */
class RightsAndOrderPageTest extends TestCase
{
    use BuildsRefundableOrders;
    use ProvidesCheckoutShipping;
    use RefreshDatabase;

    private static int $pageCounter = 0;

    private ?PriceList $priceList = null;

    protected function setUp(): void
    {
        parent::setUp();

        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;
    }

    // ---- staff -------------------------------------------------------------------------------------------------------------------------

    private function actingAsSystemRole(string $roleName): StaffPanelUser
    {
        $roles = app(RoleRepository::class);
        $role = $roles->findSystemRoleByName($roleName);

        if ($role === null) {
            app(StaffSystemRolesSeeder::class)->run($roles);
            $role = $roles->findSystemRoleByName($roleName);
        }

        return $this->actingAsRole($role);
    }

    /** @param list<Permission> $permissions */
    private function actingAsCustomRole(array $permissions): StaffPanelUser
    {
        $role = Role::create('Custom '.Str::uuid(), $permissions);
        app(RoleRepository::class)->save($role);

        return $this->actingAsRole($role);
    }

    private function actingAsRole(Role $role): StaffPanelUser
    {
        $staff = Staff::create('sec4b-'.Str::uuid().'@example.com', app(PasswordHasher::class)->hash('password123'), 'SEC-4b Tester', $role);
        app(StaffRepository::class)->save($staff);
        $model = StaffPanelUser::find($staff->id());
        $this->actingAs($model, 'staff');
        session()->forget('password_hash_staff');

        return $model;
    }

    /** The cashier of finding 8: may take and record cash refunds, nothing more. */
    private function actingAsCashier(): StaffPanelUser
    {
        return $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE, Permission::REFUND_CASH]);
    }

    // ---- 1. cancelling an OWED refund ----------------------------------------------------------------------------------------------------

    /** A settled cash order (4 x 10.00) with ONE OWED refund of 2 units, recorded by an Administrator. */
    private function owedCashRefund(): array
    {
        $this->actingAsSystemRole('Administrator');
        $order = $this->refundableOrder([['quantity' => 4, 'unit' => 1000]], method: 'cash_on_delivery');
        app(OrderStatusChanger::class)->recordReturn($order['orderId'], [['originatingSaleLineId' => $order['saleLineIds'][0], 'quantityReturned' => 2, 'restock' => true]], $this->at());
        $refund = $this->refundsOf($order['payment'])[0];
        $this->assertSame(PaymentRefundStatus::OWED, $refund->status());

        return ['order' => $order, 'refund' => $refund];
    }

    private function refundStatus(string $refundId): PaymentRefundStatus
    {
        return app(PaymentRefundRepository::class)->findById($refundId)->status();
    }

    private function assertNothingCancelled(string $orderId, string $refundId): void
    {
        $this->assertSame(PaymentRefundStatus::OWED, $this->refundStatus($refundId));
        $this->assertSame(0, DB::table('operational_sales_sale_lines')->where('type', 'refund_reversal')->count(), 'no storno written');
        $this->assertSame(0, DB::table('order_events')->where('order_id', $orderId)->where('type', 'refund_cancelled')->count(), 'no history entry');
    }

    public function test_a_role_with_refund_cash_but_without_refund_cancel_cannot_cancel_an_owed_refund(): void
    {
        ['order' => $order, 'refund' => $refund] = $this->owedCashRefund();
        $this->actingAsCashier();

        try {
            app(RefundStatusChanger::class)->cancelOwed($refund->id(), 'withdrawn', $this->at());
            $this->fail('a cashier without refund_cancel must not cancel an OWED refund');
        } catch (StaffPermissionDeniedException $e) {
            $this->assertSame(Permission::REFUND_CANCEL, $e->permission);
        }

        $this->assertNothingCancelled($order['orderId'], $refund->id());
    }

    public function test_the_cashier_can_still_record_and_pay_out_a_cash_refund(): void
    {
        ['refund' => $refund] = $this->owedCashRefund();
        $this->actingAsCashier();

        app(RefundStatusChanger::class)->markPaidOut($refund->id(), new DateTimeImmutable('2026-09-28 11:00:00'), null, null, $this->at());

        $this->assertSame(PaymentRefundStatus::PAID_OUT, $this->refundStatus($refund->id()));
    }

    public function test_the_administrator_can_cancel_and_the_journal_entry_stays(): void
    {
        ['order' => $order, 'refund' => $refund] = $this->owedCashRefund();
        $this->actingAsSystemRole('Administrator');

        app(RefundStatusChanger::class)->cancelOwed($refund->id(), 'entered by mistake', $this->at());

        $this->assertSame(PaymentRefundStatus::CANCELLED, $this->refundStatus($refund->id()));
        $this->assertSame(1, DB::table('order_events')->where('order_id', $order['orderId'])->where('type', 'refund_cancelled')->count());
        $this->assertSame(1, DB::table('operational_sales_sale_lines')->where('type', 'refund_reversal')->count());
    }

    public function test_refund_cancel_alone_is_not_enough_the_channel_permission_is_still_needed(): void
    {
        ['order' => $order, 'refund' => $refund] = $this->owedCashRefund();
        $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE, Permission::REFUND_CANCEL]);

        $this->expectException(RefundPermissionDeniedException::class);

        try {
            app(RefundStatusChanger::class)->cancelOwed($refund->id(), 'withdrawn', $this->at());
        } finally {
            $this->assertNothingCancelled($order['orderId'], $refund->id());
        }
    }

    public function test_cash_plus_refund_cancel_is_enough(): void
    {
        ['refund' => $refund] = $this->owedCashRefund();
        $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE, Permission::REFUND_CASH, Permission::REFUND_CANCEL]);

        app(RefundStatusChanger::class)->cancelOwed($refund->id(), 'withdrawn', $this->at());

        $this->assertSame(PaymentRefundStatus::CANCELLED, $this->refundStatus($refund->id()));
    }

    public function test_a_direct_service_call_without_acting_staff_is_refused(): void
    {
        ['order' => $order, 'refund' => $refund] = $this->owedCashRefund();
        Auth::guard('staff')->logout();

        $this->expectException(RefundPermissionDeniedException::class);

        try {
            app(RefundStatusChanger::class)->cancelOwed($refund->id(), 'withdrawn', $this->at());
        } finally {
            $this->assertNothingCancelled($order['orderId'], $refund->id());
        }
    }

    public function test_the_panel_hides_the_cancel_button_without_refund_cancel_and_keeps_paying_out(): void
    {
        ['order' => $order, 'refund' => $refund] = $this->owedCashRefund();
        $cancel = TestAction::make('cancel_refund')->schemaComponent('refund_actions_'.$refund->id());
        $payOut = TestAction::make('mark_refund_paid_out')->schemaComponent('refund_actions_'.$refund->id());

        // A hidden action is left out of the schema altogether, so «hidden» is asserted as «not on the page».
        $this->actingAsCashier();
        Livewire::test(ViewOrder::class, ['record' => $order['orderId']])
            ->assertActionVisible($payOut)
            ->assertDontSee(__('orders.refunds.cancel.label'));

        // The Manager holds refund_cash and not refund_cancel.
        $this->actingAsSystemRole('Manager');
        Livewire::test(ViewOrder::class, ['record' => $order['orderId']])->assertActionVisible($payOut)->assertDontSee(__('orders.refunds.cancel.label'));

        $this->actingAsSystemRole('Administrator');
        Livewire::test(ViewOrder::class, ['record' => $order['orderId']])->assertActionVisible($cancel)->assertActionVisible($payOut)->assertSee(__('orders.refunds.cancel.label'));
    }

    public function test_the_permission_is_in_the_vocabulary_the_administrator_role_and_the_role_screen_labels(): void
    {
        $this->assertSame('refund_cancel', Permission::REFUND_CANCEL->value);

        app(StaffSystemRolesSeeder::class)->run(app(RoleRepository::class));
        $roles = app(RoleRepository::class);
        $this->assertTrue($roles->findSystemRoleByName('Administrator')->grants(Permission::REFUND_CANCEL));
        $this->assertFalse($roles->findSystemRoleByName('Manager')->grants(Permission::REFUND_CANCEL));
        $this->assertFalse($roles->findSystemRoleByName('Product Entry')->grants(Permission::REFUND_CANCEL));

        $this->assertSame('Анулиране на дължимо връщане', trans('roles.permissions.refund_cancel', [], 'bg'));
        $this->assertSame('Cancel an owed refund', trans('roles.permissions.refund_cancel', [], 'en'));
    }

    // ---- 2. the order editor's rights inside the services --------------------------------------------------------------------------------

    /** An editable order: PLACED, its cash payment not settled, one line of 2 x 10.00 on an ACTIVE product with stock 10 (8 left). */
    private function editableOrder(): array
    {
        return $this->refundableOrder([['quantity' => 2, 'unit' => 1000]], status: OrderStatus::PLACED, settle: false);
    }

    /** @return array<int, SaleLine> */
    private function currentLines(string $orderId): array
    {
        return app(OrderCurrentLinesResolver::class)->resolve(app(OrderRepository::class)->findById($orderId));
    }

    private function edit(string $orderId, array $changes): void
    {
        app(OrderEditor::class)->apply($orderId, 0, $changes, OrderPromotionCodeChange::unchanged(), null, null, null, $this->at());
    }

    private function revision(string $orderId): int
    {
        return (int) DB::table('orders')->where('id', $orderId)->value('edit_revision');
    }

    public function test_the_order_editor_refuses_a_manual_discount_from_staff_without_order_discount(): void
    {
        $order = $this->editableOrder();
        $line = $this->currentLines($order['orderId'])[0];
        $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE]);

        try {
            $this->edit($order['orderId'], [['change' => 'discount', 'originatingLine' => $line, 'discretionaryDiscount' => $this->eur(500)]]);
            $this->fail('a manual discount needs ORDER_DISCOUNT, whoever calls the service');
        } catch (StaffPermissionDeniedException $e) {
            $this->assertSame(Permission::ORDER_DISCOUNT, $e->permission);
        }

        $this->assertSame(0, $this->revision($order['orderId']), 'nothing written');
        $this->assertSame(0, (int) DB::table('orders')->where('id', $order['orderId'])->value('discount_minor'));
    }

    public function test_a_manual_discount_without_acting_staff_is_refused(): void
    {
        $order = $this->editableOrder();
        $line = $this->currentLines($order['orderId'])[0];
        Auth::guard('staff')->logout();

        $this->expectException(StaffPermissionDeniedException::class);
        $this->edit($order['orderId'], [['change' => 'discount', 'originatingLine' => $line, 'discretionaryDiscount' => $this->eur(500)]]);
    }

    public function test_a_line_added_with_a_manual_discount_is_refused_without_order_discount(): void
    {
        $order = $this->editableOrder();
        $variationId = $this->pageVariation(); // SEC-5e: the editor prices an added line itself, so the variation needs a price
        $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE]);

        $this->expectException(StaffPermissionDeniedException::class);
        $this->edit($order['orderId'], [['change' => 'add', 'pricedLine' => [
            'variationId' => $variationId, 'quantity' => 1,
            'regularUnitPrice' => $this->eur(1000), 'finalUnitPrice' => $this->eur(1000), 'unitCost' => null,
            'productName' => 'Added', 'sku' => 'ADD-1',
            'promotionDiscountShare' => $this->eur(0), 'discretionaryDiscount' => $this->eur(300),
        ]]]);
    }

    public function test_staff_with_order_discount_can_give_the_discount_and_staff_without_it_can_still_edit_quantities(): void
    {
        $order = $this->editableOrder();
        $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE]);
        $this->edit($order['orderId'], [['change' => 'change_quantity', 'originatingLine' => $this->currentLines($order['orderId'])[0], 'quantity' => 1]]);
        $this->assertSame(1, $this->revision($order['orderId']), 'a quantity change needs no ORDER_DISCOUNT');

        $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE, Permission::ORDER_DISCOUNT]);
        app(OrderEditor::class)->apply($order['orderId'], 1, [['change' => 'discount', 'originatingLine' => $this->currentLines($order['orderId'])[0], 'discretionaryDiscount' => $this->eur(200)]], OrderPromotionCodeChange::unchanged(), null, null, null, $this->at());

        $this->assertSame(200, (int) DB::table('orders')->where('id', $order['orderId'])->value('discount_minor'));
    }

    public function test_a_manual_delivery_price_is_refused_inside_the_service_without_order_discount_even_if_the_caller_says_yes(): void
    {
        $order = $this->editableOrder();
        $request = new DeliveryChangeRequest(
            kind: 'address', recipientFirstName: 'Ivan', recipientLastName: 'Ivanov', phone: '+359888123456', country: 'BG', settlement: 'Sofia', postalCode: '1000', addressLine1: 'Vitosha Blvd 1',
            overridePrice: '1.00', overrideReason: 'phoned',
        );

        foreach ([fn () => $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE]), fn () => Auth::guard('staff')->logout()] as $who) {
            $who();

            try {
                app(OrderDeliveryChanger::class)->change($order['orderId'], 0, 0, $request, $this->at(), mayOverridePrice: true);
                $this->fail('a manual delivery price needs ORDER_DISCOUNT');
            } catch (DeliveryChangeRefusedException $e) {
                $this->assertSame(DeliveryChangeRefusedException::PRICE_NOT_ALLOWED, $e->reason);
            }
        }

        $this->assertSame(0, $this->revision($order['orderId']));
    }

    public function test_raising_the_quantity_of_a_line_whose_product_was_archived_is_refused(): void
    {
        $order = $this->editableOrder();
        $variationId = $order['variationIds'][0];
        $this->actingAsSystemRole('Administrator');
        app(ProductStatusChanger::class)->archive((string) DB::table('catalog_variations')->where('id', $variationId)->value('product_id'));

        try {
            $this->edit($order['orderId'], [['change' => 'change_quantity', 'originatingLine' => $this->currentLines($order['orderId'])[0], 'quantity' => 3]]);
            $this->fail('an archived product cannot be sold more of');
        } catch (OrderAddLineRefusedException) {
        }

        $this->assertSame(0, $this->revision($order['orderId']));
        $this->assertSame(10, $this->stockOf($variationId), 'no stock moved (the fixture never reserved any)');
    }

    public function test_raising_the_quantity_of_a_sellable_line_still_works_and_lowering_an_archived_one_too(): void
    {
        $order = $this->editableOrder();
        $this->actingAsSystemRole('Administrator');

        $this->edit($order['orderId'], [['change' => 'change_quantity', 'originatingLine' => $this->currentLines($order['orderId'])[0], 'quantity' => 3]]);
        $this->assertSame(1, $this->revision($order['orderId']));

        app(ProductStatusChanger::class)->archive((string) DB::table('catalog_variations')->where('id', $order['variationIds'][0])->value('product_id'));
        app(OrderEditor::class)->apply($order['orderId'], 1, [['change' => 'change_quantity', 'originatingLine' => $this->currentLines($order['orderId'])[0], 'quantity' => 1]], OrderPromotionCodeChange::unchanged(), null, null, null, $this->at());
        $this->assertSame(2, $this->revision($order['orderId']), 'taking units off an archived product is not selling it');
    }

    // ---- 3. the order-received page ------------------------------------------------------------------------------------------------------

    private function pageVariation(): string
    {
        self::$pageCounter++;
        $n = self::$pageCounter;
        $product = Product::createSimple("Page product {$n}", "PGE-{$n}", "page-product-{$n}", createdAt: now()->toDateTimeImmutable());
        $product->publish();
        app(ProductRepository::class)->save($product);
        $variationId = $product->variations()[0]->id();

        if ($this->priceList === null) {
            $this->priceList = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
            app(PriceListRepository::class)->save($this->priceList);
        }

        app(PriceListItemRepository::class)->save(new PriceListItem(
            null, $this->priceList->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0),
        ));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, 50));

        return $variationId;
    }

    /** @return array{id: string, url: string} */
    private function placeGuestOrder(string $method = 'cash_on_delivery'): array
    {
        $this->withHeader('Referer', 'http://localhost/');
        $cartId = $this->postJson('/api/cart/lines', ['variation_id' => $this->pageVariation(), 'quantity' => 2])->assertStatus(201)->json('cart_id');
        $response = $this->postJson('/api/checkout', [
            'cart_id' => (string) $cartId,
            'email' => 'private.buyer@example.com',
            'recipient_first_name' => 'Radostina', 'recipient_last_name' => 'Kovacheva',
            'phone' => '+359888765432',
            'payment_method' => $method,
            'delivery_type' => 'street_address',
            'country' => 'BG', 'city' => 'Sofia', 'postal_code' => '1000',
            'address_line_1' => 'Tsar Simeon 77',
            'customer_note' => 'Ring twice please',
            ...$this->shippingPayload(),
        ])->assertStatus(201);

        return ['id' => (string) $response->json('order.id'), 'url' => (string) $response->json('confirmation_url')];
    }

    /** Every personal fact and every order detail the full page carries. */
    private const PRIVATE = ['Radostina', 'Kovacheva', 'private.buyer@example.com', '+359888765432', '888765432', 'Tsar Simeon 77', 'Ring twice please', 'Page product', '20.00', 'sf-received-line'];

    public function test_two_hours_later_the_signed_link_shows_no_personal_data(): void
    {
        $order = $this->placeGuestOrder();
        $this->travel(2)->hours();

        $html = $this->get($order['url'])->assertOk()->getContent();

        foreach (self::PRIVATE as $fact) {
            $this->assertStringNotContainsString($fact, $html, "«{$fact}» must not be shown after the hour");
        }

        $this->assertStringContainsString('Order No. '.$order['id'].' has been received.', $html);
        $this->assertStringContainsString('/account', $html, 'a link to log in / the account');
    }

    public function test_within_the_hour_the_page_shows_everything(): void
    {
        $order = $this->placeGuestOrder();
        $this->travel(59)->minutes();

        $html = $this->get($order['url'])->assertOk()->getContent();

        foreach (['Radostina', 'private.buyer@example.com', 'Tsar Simeon 77', 'Ring twice please', 'Page product', '20.00', 'sf-received-line'] as $fact) {
            $this->assertStringContainsString($fact, $html);
        }
    }

    public function test_the_hour_boundary_is_exact(): void
    {
        // SEC-4b.1 / CI-fix: the clock is frozen at a whole second BEFORE the order is placed, and the checkout takes its placement
        // time from that clock (CheckoutController::placementTime()). Before the fix it read the real clock, so whenever the
        // checkout crossed into the next second the order was stored one second after the frozen time and «one second past» was
        // still the full page.
        $frozen = $this->freezeSecond();
        $order = $this->placeGuestOrder();
        $this->assertSame($frozen->format('Y-m-d H:i:s'), (string) DB::table('orders')->where('id', $order['id'])->value('placed_at'), 'placed at the frozen second');

        $this->travel(3600)->seconds();
        $this->assertStringContainsString('Radostina', $this->get($order['url'])->assertOk()->getContent(), 'exactly one hour: still full');

        $this->travel(1)->seconds();
        $this->assertStringNotContainsString('Radostina', $this->get($order['url'])->assertOk()->getContent(), 'one second past: limited');
    }

    public function test_the_limited_page_is_translated(): void
    {
        $order = $this->placeGuestOrder();
        $this->travel(2)->hours();

        app(SiteSettingsRepository::class)->set('site.locale', 'bg');
        $html = $this->get($order['url'])->assertOk()->getContent();

        $this->assertStringContainsString('Поръчка № '.$order['id'].' е приета.', $html);
        $this->assertStringNotContainsString('Radostina', $html);
    }

    public function test_the_limited_page_keeps_no_store_noindex_and_no_referrer(): void
    {
        $order = $this->placeGuestOrder();
        $this->travel(2)->hours();

        $response = $this->get($order['url'])->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag').$response->getContent());
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_an_unsigned_or_expired_link_is_still_a_404_after_the_hour(): void
    {
        $order = $this->placeGuestOrder();
        $this->travel(2)->hours();

        $this->get('/order/received/'.$order['id'])->assertNotFound();
        $this->travel(31)->days();
        $this->get($order['url'])->assertNotFound();
    }

    public function test_the_owner_still_sees_everything_in_the_account(): void
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from('private.buyer@example.com'), app(AccountPasswordHasher::class)->hash('Sec4b-pass-1234'));
        app(AccountRepository::class)->save($account);
        $owner = AccountModel::findOrFail($account->id());
        $owner->forceFill(['email_verified_at' => now()])->save();

        $this->actingAs($owner->fresh(), 'customer');
        $order = $this->placeGuestOrder();
        $this->assertSame((string) $account->id(), (string) DB::table('orders')->where('id', $order['id'])->value('account_id'), 'an order placed while logged in belongs to the account');

        $this->travel(2)->hours();

        $this->assertStringNotContainsString('Tsar Simeon 77', $this->get($order['url'])->assertOk()->getContent(), 'the link itself is limited for everyone');

        $html = $this->get('/account/orders/'.$order['id'])->assertOk()->getContent();
        foreach (['Radostina', 'Tsar Simeon 77', 'Ring twice please', 'Page product'] as $fact) {
            $this->assertStringContainsString($fact, $html);
        }
    }

    // ---- SEC-4b.1: the bank-transfer block stays after the first hour while the transfer is still owed -------------------------------------

    private function setBankDetails(): void
    {
        $settings = app(SiteSettingsRepository::class);
        $settings->set('payment.bank_transfer.account_holder', 'Raf Ltd');
        $settings->set('payment.bank_transfer.bank_name', 'Test Bank');
        $settings->set('payment.bank_transfer.iban', 'BG80BNBG96611020345678');
        $settings->set('payment.bank_transfer.bic', 'BNBGBGSD');
        $settings->set('payment.bank_transfer.deadline_days', '5');
    }

    /** The personal facts and order details that never come back after the hour, bank block or not (the amount due, 20.00, is the block's own row). */
    private const NEVER_AFTER_THE_HOUR = ['Radostina', 'Kovacheva', 'private.buyer@example.com', '+359888765432', '888765432', 'Tsar Simeon 77', 'Ring twice please', 'Page product', 'sf-received-line', 'sf-received-destination', 'sf-cart-totals'];

    private function limitedPage(array $order): string
    {
        $this->travel(2)->hours();

        return $this->get($order['url'])->assertOk()->getContent();
    }

    public function test_two_hours_after_a_bank_transfer_order_the_block_is_shown_and_nothing_personal(): void
    {
        $this->setBankDetails();
        $order = $this->placeGuestOrder('bank_transfer');
        $html = $this->limitedPage($order);

        $this->assertStringContainsString('Order No. '.$order['id'].' has been received.', $html);
        $this->assertStringContainsString('sf-bank-details', $html);
        $this->assertStringContainsString('Raf Ltd', $html);
        $this->assertStringContainsString('Test Bank', $html);
        $this->assertStringContainsString('BG80 BNBG 9661 1020 3456 78', $html);
        $this->assertStringContainsString('BNBGBGSD', $html);
        $this->assertStringContainsString('Order '.$order['id'], $html, 'the payment reference is the order number');
        $this->assertStringContainsString('20.00', $html, 'the amount due');
        $this->assertStringContainsString('within 5 day(s)', $html, 'the deadline');

        foreach (self::NEVER_AFTER_THE_HOUR as $fact) {
            $this->assertStringNotContainsString($fact, $html, "«{$fact}» must not come back with the bank block");
        }

        $this->assertSame(1, substr_count($html, '20.00'), 'only the single amount due, no breakdown');
        $this->assertLessThan(strpos($html, 'sf-received-limited-account'), strpos($html, 'sf-bank-details'), 'heading, block, then the privacy sentence and the account link');
        $this->assertLessThan(strpos($html, 'sf-bank-details'), strpos($html, 'has been received.'));
    }

    public function test_the_block_after_the_hour_is_translated(): void
    {
        $this->setBankDetails();
        $order = $this->placeGuestOrder('bank_transfer');
        app(SiteSettingsRepository::class)->set('site.locale', 'bg');
        $html = $this->limitedPage($order);

        $this->assertStringContainsString('Поръчка № '.$order['id'].' е приета.', $html);
        $this->assertStringContainsString(trans('mail.bank_transfer.heading', [], 'bg'), $html);
        $this->assertStringContainsString(trans('mail.bank_transfer.reason_value', ['number' => $order['id']], 'bg'), $html);
        $this->assertStringContainsString(trans('mail.bank_transfer.deadline', ['days' => 5], 'bg'), $html);
        $this->assertStringContainsString('BG80 BNBG 9661 1020 3456 78', $html);
        $this->assertStringNotContainsString('Radostina', $html);
    }

    public function test_a_paid_bank_transfer_has_no_block_after_the_hour(): void
    {
        $this->setBankDetails();
        $order = $this->placeGuestOrder('bank_transfer');
        $payment = app(\EasyCo\Payment\Contracts\PaymentRepository::class)->findByOrderId($order['id'])[0];
        $payment->confirm(new DateTimeImmutable());
        app(\EasyCo\Payment\Contracts\PaymentRepository::class)->save($payment);

        $this->assertLimitedWithoutBlock($order);
    }

    public function test_a_cancelled_order_has_no_block_after_the_hour(): void
    {
        $this->setBankDetails();
        $order = $this->placeGuestOrder('bank_transfer');
        // The status alone is what the page reads; the fixture sets it directly.
        DB::table('orders')->where('id', $order['id'])->update(['status' => OrderStatus::CANCELLED->value]);

        $this->assertLimitedWithoutBlock($order);
    }

    public function test_a_payment_that_needs_attention_has_no_block_after_the_hour(): void
    {
        $this->setBankDetails();
        $order = $this->placeGuestOrder('bank_transfer');
        // «needs attention»: PENDING with no attempt date (the full page's own rule).
        DB::table('payments')->where('order_id', $order['id'])->update(['attempted_at' => null]);

        $this->assertLimitedWithoutBlock($order);
    }

    public function test_empty_bank_settings_give_no_block_after_the_hour(): void
    {
        $order = $this->placeGuestOrder('bank_transfer');

        $this->assertLimitedWithoutBlock($order);
    }

    public function test_a_cash_on_delivery_order_has_no_iban_anywhere_after_the_hour(): void
    {
        $this->setBankDetails();
        $order = $this->placeGuestOrder();

        $html = $this->assertLimitedWithoutBlock($order);
        $this->assertStringNotContainsString('BG80', $html);
        $this->assertStringNotContainsString('Raf Ltd', $html);
    }

    public function test_within_the_hour_the_full_page_of_a_bank_transfer_order_is_unchanged(): void
    {
        $this->setBankDetails();
        $order = $this->placeGuestOrder('bank_transfer');
        $this->travel(30)->minutes();

        $html = $this->get($order['url'])->assertOk()->getContent();

        foreach (['Radostina', 'Tsar Simeon 77', 'Page product', 'sf-received-line', 'sf-bank-details', 'BG80 BNBG 9661 1020 3456 78', 'within 5 day(s)'] as $fact) {
            $this->assertStringContainsString($fact, $html);
        }
        $this->assertStringNotContainsString('has been received.', $html);
    }

    public function test_the_limited_page_with_the_block_keeps_its_headers(): void
    {
        $this->setBankDetails();
        $order = $this->placeGuestOrder('bank_transfer');
        $this->travel(2)->hours();

        $response = $this->get($order['url'])->assertOk()->assertSee('sf-bank-details', false);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame([], $response->headers->getCookies());
    }

    private function assertLimitedWithoutBlock(array $order): string
    {
        $html = $this->limitedPage($order);

        $this->assertStringContainsString('Order No. '.$order['id'].' has been received.', $html);
        $this->assertStringNotContainsString('sf-bank-details', $html);
        $this->assertStringNotContainsString('IBAN', $html);

        foreach (self::PRIVATE as $fact) {
            $this->assertStringNotContainsString($fact, $html);
        }

        return $html;
    }
}
