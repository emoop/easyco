<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\StaffPanelUser;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\PlacesRegionOrders;
use Tests\Feature\Account\Concerns\DrivesAccountApi;
use Tests\TestCase;

/** CHK-PP-3: `addresses:clean-book`: a dry run by default; --apply removes stored offices and lockers from account books and sets a missing default. */
class CleanAddressBookCommandTest extends TestCase
{
    use DrivesAccountApi;
    use PlacesRegionOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driveAccountApi();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function me(string $email = 'me@example.com'): AccountModel
    {
        $account = $this->verifiedAccount($email);
        $this->login($email)->assertOk();

        return $account;
    }

    private function row(?AccountModel $account, string $type, ?int $marker = null, string $updatedAt = '2026-10-01 10:00:00'): int
    {
        $street = $type === 'street_address';

        return (int) DB::table('addresses')->insertGetId([
            'account_id' => $account?->getKey(), 'delivery_type' => $type, 'recipient_first_name' => 'Secretname', 'recipient_last_name' => 'Secretlast', 'phone' => '+359888123456',
            'country' => 'BG', 'city' => $street ? 'Sofia' : null, 'postal_code' => $street ? '1000' : null, 'address_line_1' => $street ? 'Secretstreet 1' : null,
            'carrier_code' => $street ? null : 'econt', 'settlement' => $street ? null : 'Sofia', 'pickup_point_address' => $street ? null : 'Secretoffice 5',
            'default_marker' => $marker, 'created_at' => $updatedAt, 'updated_at' => $updatedAt,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function table(): array
    {
        return DB::table('addresses')->orderBy('id')->get()->map(fn (object $r): array => (array) $r)->all();
    }

    private function clean(bool $apply = false): string
    {
        $this->assertSame(0, Artisan::call('addresses:clean-book', $apply ? ['--apply' => true] : []));

        return Artisan::output();
    }

    public function test_the_dry_run_lists_ids_and_counts_only_and_changes_nothing(): void
    {
        $account = $this->me();
        $point = $this->row($account, 'pickup_point', marker: 1);
        $older = $this->row($account, 'street_address', updatedAt: '2026-01-01 10:00:00');
        $newer = $this->row($account, 'street_address', updatedAt: '2026-05-01 10:00:00');
        $before = $this->table();

        $output = $this->clean();

        $this->assertSame($before, $this->table());
        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertStringContainsString("account {$account->getKey()}: delete address ids [{$point}]; new default: address {$newer}", $output);
        $this->assertStringContainsString('Would change: 1 account(s), 1 pick-up row(s) (0 referenced by orders), 1 default(s).', $output);
        $this->assertStringNotContainsString('Secret', $output);
        $this->assertStringNotContainsString('359888', $output);
        $this->assertNotSame($older, $newer);
    }

    public function test_apply_removes_points_sets_the_default_leaves_guests_and_set_defaults_and_is_idempotent(): void
    {
        $mine = $this->me();
        $point = $this->row($mine, 'pickup_point', marker: 1);
        $this->row($mine, 'street_address', updatedAt: '2026-01-01 10:00:00');
        $newer = $this->row($mine, 'street_address', updatedAt: '2026-05-01 10:00:00');

        $other = $this->verifiedAccount('other@example.com');
        $chosen = $this->row($other, 'street_address', marker: 1, updatedAt: '2026-01-01 10:00:00');
        $this->row($other, 'street_address', updatedAt: '2026-05-01 10:00:00');
        $guestPoint = $this->row(null, 'pickup_point');

        $this->assertStringContainsString('APPLY', $this->clean(true));

        $this->assertNull(DB::table('addresses')->find($point));
        $this->assertNotNull(DB::table('addresses')->find($guestPoint));
        $this->assertEqualsCanonicalizing([$newer, $chosen], DB::table('addresses')->where('default_marker', 1)->pluck('id')->all());
        $this->assertSame('2026-05-01 10:00:00', DB::table('addresses')->where('id', $newer)->value('updated_at'), 'updated_at does not move');

        $after = $this->table();
        $this->assertStringContainsString('Changed: 0 account(s), 0 pick-up row(s)', $this->clean(true));
        $this->assertSame($after, $this->table());
    }

    /** the order keeps its own destination on every surface once the saved row it points at is gone */
    public function test_a_referenced_row_is_deleted_and_the_order_still_shows_its_destination_everywhere(): void
    {
        $account = $this->me();
        $response = $this->checkout($this->pickupFields(['pickup_point_address' => 'Orderoffice 77']))->assertStatus(201);
        $orderId = (string) DB::table('orders')->value('id');
        $point = $this->row($account, 'pickup_point');
        DB::table('orders')->where('id', $orderId)->update(['address_id' => $point]);
        $orderBefore = (array) DB::table('orders')->first();

        $this->assertStringContainsString("delete address ids [{$point}] (referenced by orders: {$point})", $this->clean());
        $this->clean(true);

        $orderAfter = (array) DB::table('orders')->first();
        $this->assertNull($orderAfter['address_id']);
        unset($orderBefore['address_id'], $orderAfter['address_id']);
        $this->assertSame($orderBefore, $orderAfter, 'nothing else on the order changes');
        $this->assertNull(DB::table('addresses')->find($point));

        $this->getJson('/api/account/orders/'.$orderId)->assertOk()->assertSee('Orderoffice 77');
        $this->get('/account/orders/'.$orderId)->assertOk()->assertSee('Orderoffice 77');
        $this->get($response->json('confirmation_url'))->assertOk()->assertSee('Orderoffice 77');
        $this->assertStringContainsString('Orderoffice 77', app(\App\Mail\OrderConfirmationContent::class)->build((object) ['related_id' => $orderId, 'locale' => 'en'])->html);

        $roles = app(RoleRepository::class);
        app(StaffSystemRolesSeeder::class)->run($roles);
        $staff = Staff::create('admin-'.Str::uuid().'@example.com', app(PasswordHasher::class)->hash('password123'), 'Admin Tester', $roles->findSystemRoleByName('Administrator'));
        app(StaffRepository::class)->save($staff);
        $this->actingAs(StaffPanelUser::find($staff->id()), 'staff');
        session()->forget('password_hash_staff');
        $this->assertStringContainsString('Orderoffice 77', Livewire::test(ViewOrder::class, ['record' => $orderId])->html());
    }
}
