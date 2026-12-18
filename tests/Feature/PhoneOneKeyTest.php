<?php

namespace Tests\Feature;

use App\Enums\OrderBlockType;
use App\Privacy\PrivacySource;
use App\Privacy\SuppressionList;
use App\Services\OrderBlockService;
use App\Services\PhoneKeys;
use App\Services\PromotionCustomer;
use App\Settings\CheckoutFormSettings;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\PlacesRegionOrders;
use Tests\TestCase;

/**
 * VAL-3 part 2 (validation-architecture.md §3.1, «Phone number + its identity key»): ONE key for a phone number, asked through `PhoneKeys::for(raw, deliveryCountry)`. The order's key
 * (`orders.phone_key`), the promotion identity, the block key and the privacy hash all agree on it, in the DELIVERY country of the order; a saved address keeps its number in E.164.
 */
class PhoneOneKeyTest extends TestCase
{
    use PlacesRegionOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRegionOrders();
        app(SiteSettingsRepository::class)->set('site.country', 'BG');
    }

    private function lastOrder(): object
    {
        return DB::table('orders')->orderByDesc('id')->first();
    }

    /** @return list<array{string}> */
    public static function bulgarianSpellings(): array
    {
        return [['+359888123456'], ['0888123456'], ['0888 123 456'], ['00359888123456'], ['888123456'], ['+359 (888) 123-456']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bulgarianSpellings')]
    public function test_every_spelling_of_a_bulgarian_number_is_one_key_through_the_checkout(string $typed): void
    {
        $this->checkout($this->streetFields('BG'), ['phone' => $typed])->assertStatus(201);

        $this->assertSame('+359888123456', $this->lastOrder()->phone_key);
    }

    public function test_the_order_key_the_promotion_identity_the_block_key_and_the_privacy_hash_agree(): void
    {
        $this->checkout($this->streetFields('BG'), ['phone' => '0888 123 456'])->assertStatus(201);
        $order = $this->lastOrder();

        $this->assertSame('+359888123456', $order->phone_key);
        $this->assertSame($order->phone_key, PromotionCustomer::of(null, 'guest@example.com', '0888 123 456', 'BG')->phoneKey);
        $this->assertSame($order->phone_key, OrderBlockService::keyFor(OrderBlockType::PHONE, '+359888123456', null));
        $this->assertSame($order->phone_key, OrderBlockService::keyFor(OrderBlockType::PHONE, '0888123456', 'BG'));

        $hash = app(\App\Privacy\PrivacyHash::class);
        $this->assertSame($hash->phone('+359888123456', null), $hash->phone('0888123456', 'BG'));
    }

    public function test_a_national_number_is_keyed_by_the_delivery_country_not_the_stores(): void
    {
        // the store is in Bulgaria; the parcel goes to Greece, where 210 is Athens
        $this->assertSame('+302101234567', PhoneKeys::for('210 123 4567', 'GR'));
        $this->assertSame('+302101234567', PhoneKeys::for('+30 210 123 4567', 'BG'));
        // the same digits read in the store's country are another (unreadable here) value
        $this->assertNotSame(PhoneKeys::for('210 123 4567', 'GR'), PhoneKeys::for('210 123 4567', 'BG'));
        $this->assertSame('+302101234567', PromotionCustomer::of(null, null, '210 123 4567', 'GR')->phoneKey);
    }

    public function test_a_value_that_cannot_be_read_gets_the_separate_unverified_key_and_never_an_e164_one(): void
    {
        $key = PhoneKeys::for('123456789', 'BG');

        $this->assertSame('u:123456789', $key);
        $this->assertNull(PhoneKeys::for('12345', 'BG'), 'fewer than nine digits: no key');
        $this->assertNull(PhoneKeys::for(null, 'BG'));
        $this->assertNull(PhoneKeys::for('   ', 'BG'));
    }

    public function test_a_saved_address_keeps_its_number_in_e164_on_the_order_and_the_typed_one_is_not_kept(): void
    {
        $account = new AccountModel(['email' => 'me@example.com', 'password' => Hash::make('plum-cart-7731')]);
        $account->forceFill(['email_verified_at' => now()])->save();
        $this->postJson('/api/account/login', ['email' => 'me@example.com', 'password' => 'plum-cart-7731'])->assertOk();

        $saved = (int) DB::table('addresses')->insertGetId([
            'account_id' => $account->getKey(), 'delivery_type' => 'street_address', 'recipient_first_name' => 'Ivan', 'recipient_last_name' => 'Ivanov',
            'phone' => '+359888123456', 'country' => 'BG', 'city' => 'Sofia', 'postal_code' => '1000', 'address_line_1' => 'Rakovski 12',
            'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);

        $this->postJson('/api/checkout', $this->regionPayload($this->regionCart(), ['address_id' => (string) $saved], ['phone' => '0877 000 111']))->assertStatus(201);

        $order = $this->lastOrder();
        $this->assertSame('+359888123456', $order->phone, 'the order carries the saved number, in E.164');
        $this->assertSame('+359888123456', $order->phone_key);
        $this->assertSame(0, DB::table('orders')->where('phone', 'like', '%877%')->count(), 'the typed number is not kept');
    }

    public function test_a_phone_that_was_forgotten_stays_suppressed_in_any_spelling_and_takes_the_marketing_consent_away(): void
    {
        app(SiteSettingsRepository::class)->set(CheckoutFormSettings::NEWSLETTER_KEY, '1');
        $requestId = (int) DB::table('privacy_requests')->insertGetId($this->privacyRequestRow());

        $this->assertTrue(app(SuppressionList::class)->suppress('phone', '+359888123456', $requestId));

        $list = app(SuppressionList::class);
        $this->assertTrue($list->isPhoneSuppressed('0888 123 456', 'BG'));
        $this->assertTrue($list->isPhoneSuppressed('00359888123456', 'BG'));
        $this->assertFalse($list->isPhoneSuppressed('0877 000 111', 'BG'));
        $this->assertFalse($list->isPhoneSuppressed(null, 'BG'));

        $this->checkout($this->streetFields('BG'), ['phone' => '0888123456', 'marketing_consent' => true])->assertStatus(201);
        $this->assertNotSame(1, (int) $this->lastOrder()->marketing_consent, 'a suppressed phone gives no consent');

        $this->checkout($this->streetFields('BG'), ['phone' => '0877000111', 'marketing_consent' => true])->assertStatus(201);
        $this->assertSame(1, (int) $this->lastOrder()->marketing_consent);
    }

    public function test_the_class_the_module_api_lists_is_the_phone_number_and_keeps_its_four_properties(): void
    {
        $parsed = \App\Services\PhoneNumbers::parse('0888 123 456', 'BG');

        $this->assertInstanceOf(\EasyCo\Values\PhoneNumber::class, $parsed);
        $this->assertInstanceOf(\App\Services\PhoneParse::class, $parsed, 'PhoneParse (module-api.md) is an alias of PhoneNumber');
        $this->assertSame('+359888123456', $parsed->e164);
        $this->assertSame('BG', $parsed->region);
        $this->assertIsString($parsed->type);
        $this->assertFalse($parsed->isFixedLine);
        $this->assertSame($parsed->e164, $parsed->e164());
    }

    public function test_a_national_number_without_a_country_is_refused_by_the_rule(): void
    {
        $fails = fn (array $data): bool => \Illuminate\Support\Facades\Validator::make($data, ['phone' => [new \App\Rules\ValidPhone()]])->fails();

        $this->assertTrue($fails(['phone' => '0888123456']), 'a national number needs a country');
        $this->assertFalse($fails(['phone' => '+359888123456']), 'an international number needs none');
        $this->assertFalse($fails(['phone' => '0888123456', 'country' => 'BG']));
    }

    /** @return array<string, mixed> */
    private function privacyRequestRow(): array
    {
        return ['kind' => 'erase', 'source' => PrivacySource::STOREFRONT->value, 'status' => 'done', 'email_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()];
    }
}
