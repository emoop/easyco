<?php

namespace Tests\Feature;

use App\Couriers\CourierDirectory;
use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * COUR-2a.6: a pick-up destination of an INTEGRATED courier stores the courier's CODE (`speedy`), not its display name («Спиди»). One mapping
 * (CourierDirectory::canonicalCode): the code or the display name in either language, case and spacing ignored; any other text stays as it is.
 */
class SavedPickupCourierCodeTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): void
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from('courier-code@example.com'), 'hashed-password');
        app(AccountRepository::class)->save($account);
        $this->actingAs(AccountModel::findOrFail($account->id()), 'customer');
        $this->withHeader('Referer', 'http://localhost/');
    }

    /** an old saved office of the signed-in customer (CHK-PP-3: the API no longer writes one) */
    private function stored(string $carrier): int
    {
        return (int) DB::table('addresses')->insertGetId([
            'account_id' => DB::table('accounts')->value('id'), 'delivery_type' => 'pickup_point', 'recipient_first_name' => 'Ana', 'recipient_last_name' => 'Testova',
            'phone' => '+359888111222', 'country' => 'BG', 'carrier_code' => $carrier, 'settlement' => 'Харманли', 'pickup_point_address' => 'ул. Тестова 1', 'pickup_point_kind' => 'office',
        ]);
    }

    public static function names(): array
    {
        return [
            'the code' => ['speedy', 'speedy'], 'bulgarian name' => ['Спиди', 'speedy'], 'english name' => ['Speedy', 'speedy'],
            'case and spaces' => ["  СПИДИ\u{00A0}", 'speedy'], 'econt' => ['Еконт', 'econt'], 'box now with a space' => ['box  now', 'boxnow'],
            'a courier that is not integrated keeps its name' => ['Local Courier', 'Local Courier'], 'a near miss is not a match' => ['Спиди експрес', 'Спиди експрес'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('names')]
    public function test_the_one_mapping(string $stored, string $expected): void
    {
        $this->assertSame($expected, app(CourierDirectory::class)->canonicalCode($stored));
    }

    public function test_nothing_in_nothing_out(): void
    {
        $this->assertNull(app(CourierDirectory::class)->canonicalCode(null));
        $this->assertSame('', app(CourierDirectory::class)->canonicalCode(''));
    }

    public function test_a_stored_row_with_a_display_name_is_listed_under_the_code(): void
    {
        $this->signIn();
        $this->stored('Спиди');

        $this->getJson('/api/addresses')->assertOk()->assertJsonPath('data.0.carrier_code', 'speedy');
    }

    public function test_the_migration_converts_the_display_names_of_integrated_couriers_and_leaves_the_rest(): void
    {
        $this->signIn();
        $kept = ['Local Courier', 'Спиди експрес', 'unknown'];
        $names = ['Спиди' => 'speedy', 'Еконт' => 'econt', ' Econt ' => 'econt', 'BOX NOW' => 'boxnow', 'speedy' => 'speedy'];

        foreach ([...array_keys($names), ...$kept] as $value) {
            $id = $this->stored('speedy');
            DB::table('addresses')->where('id', $id)->update(['carrier_code' => $value, 'pickup_point_address' => 'ул. '.md5($value)]);
        }

        $migration = require base_path('database/migrations/2026_11_29_000001_store_courier_codes_on_saved_pickup_addresses.php');
        $migration->up();
        $after = DB::table('addresses')->orderBy('id')->pluck('carrier_code')->all();
        $migration->up();   // twice: the same

        $this->assertSame([...array_values($names), ...$kept], $after);
        $this->assertSame($after, DB::table('addresses')->orderBy('id')->pluck('carrier_code')->all());
    }

    public function test_the_migration_is_safe_on_an_empty_table(): void
    {
        $migration = require base_path('database/migrations/2026_11_29_000001_store_courier_codes_on_saved_pickup_addresses.php');
        $migration->up();

        $this->assertSame(0, DB::table('addresses')->count());
    }
}
