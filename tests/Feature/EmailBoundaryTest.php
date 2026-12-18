<?php

namespace Tests\Feature;

use App\Rules\StaffAccountFields;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Values\EmailAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Concerns\PlacesRegionOrders;
use Tests\Feature\Account\Concerns\DrivesAccountApi;
use Tests\TestCase;

/**
 * VAL-3 part 1 (validation-architecture.md §3.1, «Email»): ONE address rule everywhere: trimmed, lower-cased, at most 254 characters. An address of 254 is taken whole at every door (registration, login,
 * forgot password, the email change, the checkout email, the second recipient, the invoice email, a staff member); one of 255 is refused at each, with nothing written.
 */
class EmailBoundaryTest extends TestCase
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

    /** an address of exactly $length characters (64 for the local part, then labels of at most 63) */
    private function address(int $length): string
    {
        $domainLength = $length - 65;
        $domain = str_repeat('d', 63).'.'.str_repeat('e', 63).'.'.str_repeat('f', $domainLength - 63 - 1 - 63 - 1 - 1 - 3).'.com';
        $address = str_repeat('a', 64).'@'.$domain;
        $this->assertSame($length, strlen($address), 'the fixture has the length it names');

        return $address;
    }

    public function test_the_fixture_is_valid_at_254_and_not_at_255(): void
    {
        $this->assertNotNull(EmailAddress::tryFrom($this->address(254)));
        $this->assertNull(EmailAddress::tryFrom($this->address(255)));
    }

    // ---- the account ------------------------------------------------------------------------------------------------------------

    public function test_registration_takes_254_and_refuses_255(): void
    {
        $body = ['password' => $this->strong, 'password_confirmation' => $this->strong];

        $this->postJson('/api/account/register', ['email' => $this->address(255)] + $body)->assertStatus(422);
        $this->assertSame(0, AccountModel::count());

        $this->postJson('/api/account/register', ['email' => $this->address(254)] + $body)->assertStatus(202);
        $this->assertSame($this->address(254), AccountModel::query()->value('email'), 'taken whole, never cut');
    }

    public function test_registration_and_login_read_the_address_in_its_one_form(): void
    {
        $body = ['password' => $this->strong, 'password_confirmation' => $this->strong];

        $this->postJson('/api/account/register', ['email' => '  Mixed.Case@Example.COM '] + $body)->assertStatus(202);
        $this->assertSame('mixed.case@example.com', AccountModel::query()->value('email'));

        $this->postJson('/api/account/register', ['email' => 'MIXED.case@example.com'] + $body)->assertStatus(202);
        $this->assertSame(1, AccountModel::count(), 'the same address in another case is the same account');

        AccountModel::query()->update(['email_verified_at' => now()]);
        $this->postJson('/api/account/login', ['email' => ' MIXED.CASE@example.com', 'password' => $this->strong])->assertOk();
    }

    public function test_gmail_dots_and_plus_tags_stay_as_typed(): void
    {
        $body = ['password' => $this->strong, 'password_confirmation' => $this->strong];

        $this->postJson('/api/account/register', ['email' => 'first.last+shop@gmail.com'] + $body)->assertStatus(202);
        $this->postJson('/api/account/register', ['email' => 'firstlast@gmail.com'] + $body)->assertStatus(202);

        $this->assertSame(2, AccountModel::count(), 'two different addresses, as typed');
        $this->assertSame('first.last+shop@gmail.com', AccountModel::query()->orderBy('id')->value('email'));
    }

    public function test_login_and_forgot_password_refuse_255_and_take_254(): void
    {
        $this->postJson('/api/account/login', ['email' => $this->address(255), 'password' => $this->strong])->assertStatus(422);
        $this->postJson('/api/account/login', ['email' => $this->address(254), 'password' => $this->strong])->assertStatus(401); // read whole, then no such account

        $this->postJson('/api/account/password/forgot', ['email' => $this->address(255)])->assertStatus(422);
        $this->postJson('/api/account/password/forgot', ['email' => $this->address(254)])->assertStatus(202);
    }

    public function test_the_email_change_takes_254_and_refuses_255_with_nothing_written(): void
    {
        $this->verifiedAccount('me@example.com');
        $this->postJson('/api/account/login', ['email' => 'me@example.com', 'password' => $this->strong])->assertOk();

        $this->postJson('/api/account/email', ['email' => $this->address(255), 'current_password' => $this->strong])->assertStatus(422);
        $this->assertSame(0, DB::table('account_email_changes')->count());

        $this->postJson('/api/account/email', ['email' => $this->address(254), 'current_password' => $this->strong])->assertStatus(202);
        $this->assertSame(1, DB::table('account_email_changes')->count());
        $this->assertSame($this->address(254), DB::table('account_email_changes')->value('new_email'));
    }

    // ---- the checkout -----------------------------------------------------------------------------------------------------------

    public function test_the_checkout_email_takes_254_and_refuses_255(): void
    {
        $this->checkout($this->streetFields('BG'), ['email' => $this->address(255)])->assertStatus(422);
        $this->assertSame(0, DB::table('orders')->count());

        $this->checkout($this->streetFields('BG'), ['email' => $this->address(254)])->assertStatus(201);
        $this->assertSame($this->address(254), DB::table('orders')->value('email'));
        $this->assertSame($this->address(254), DB::table('orders')->value('email_key'), 'the key is the whole address: never cut to 255 or less');
    }

    public function test_the_second_recipient_and_the_invoice_email_take_254_and_refuse_255(): void
    {
        $this->checkout($this->streetFields('BG'), ['recipient_email' => $this->address(255)])->assertStatus(422);
        $this->checkout($this->streetFields('BG'), ['invoice' => $this->invoice(['email' => $this->address(255)])])->assertStatus(422);
        $this->assertSame(0, DB::table('orders')->count());

        $this->checkout($this->streetFields('BG'), ['recipient_email' => $this->address(254), 'invoice' => $this->invoice(['email' => $this->address(254)])])->assertStatus(201);
        $this->assertSame($this->address(254), DB::table('orders')->value('recipient_email'));
        $this->assertSame($this->address(254), DB::table('order_invoice_details')->value('invoice_email'));
    }

    public function test_the_checkout_stores_the_order_email_key_in_the_one_form(): void
    {
        $this->checkout($this->streetFields('BG'), ['email' => '  Guest.Buyer@Example.COM '])->assertStatus(201);

        $this->assertSame('guest.buyer@example.com', DB::table('orders')->value('email_key'));
    }

    /** @param array<string, mixed> $override */
    private function invoice(array $override = []): array
    {
        return array_merge([
            'recipient_type' => 'company', 'legal_name' => 'Acme OOD', 'tax_id' => '123456789', 'country' => 'BG', 'city' => 'Sofia',
            'postal_code' => '1000', 'address_line_1' => '1 Main St',
        ], $override);
    }

    // ---- staff ------------------------------------------------------------------------------------------------------------------

    public function test_the_staff_email_rule_takes_254_and_refuses_255(): void
    {
        $passes = fn (string $email): bool => ! Validator::make(['email' => $email], ['email' => StaffAccountFields::email()])->fails();

        $this->assertTrue($passes($this->address(254)));
        $this->assertFalse($passes($this->address(255)));
        $this->assertFalse($passes('not-an-email'));
        $this->assertFalse($passes(''));
    }
}
