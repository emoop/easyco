<?php

namespace Tests\Feature\Couriers;

use App\Filament\Pages\Settings\CouriersSettings;
use App\Models\ActivityLogModel;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\SenderProfile;
use EasyCo\CourierBoxNow\BoxNowDescriptor;
use EasyCo\Shipping\Carrier\CourierField;
use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EnablesBoxNow;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/** COUR-3a.5: «Подател и склад» in the BOX NOW card: declared by the descriptor, saved by the card's own «Запази», only for the shown courier. */
class CouriersSenderSectionTest extends TestCase
{
    use ActsAsMailStaff;
    use EnablesBoxNow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->actAsPanelAdministrator();
        // a phone written the Bulgarian way is read against the store's country
        $this->storeSetting(\App\Settings\StoreCountry::KEY, 'BG');
    }

    /** @param array<string, mixed> $values */
    private function save(array $values, string $courier = 'boxnow')
    {
        $updates = [];

        foreach ($values as $path => $value) {
            $updates['data.'.$path] = $value;
        }

        return Livewire::test(CouriersSettings::class)->set('courier', $courier)->update(calls: [['method' => 'save', 'params' => [], 'path' => '']], updates: $updates);
    }

    private function sender(): array
    {
        return app(SenderProfile::class)->for('boxnow');
    }

    public function test_the_descriptor_declares_the_sender_fields_and_the_page_shows_them_in_their_own_section(): void
    {
        $fields = array_filter((new BoxNowDescriptor)->fields(), static fn (CourierField $f): bool => $f->isSender());

        $this->assertSame(['origin_id', 'sender_name', 'sender_phone', 'sender_email'], array_values(array_map(static fn (CourierField $f): string => $f->name, $fields)));
        $this->assertNotContains(CourierField::SECRET, array_map(static fn (CourierField $f): string => $f->kind, $fields), 'no secret in this section');

        $html = Livewire::test(CouriersSettings::class)->html();

        $this->assertStringContainsString('data-courier-sender="boxnow"', $html);
        $this->assertStringContainsString(e(__('couriers.sender.section')), $html);
        $this->assertStringContainsString('data.boxnow.test.origin_id', $html);
        $this->assertStringContainsString('data.boxnow.production.origin_id', $html);
        $this->assertStringContainsString('data.boxnow.common.sender_name', $html);
        $this->assertStringContainsString('data.boxnow.common.sender_email', $html);
        $this->assertStringContainsString(e(__('couriers.boxnow.origin_id')), $html, 'the label is «Номер на склад»');
    }

    public function test_the_warehouse_is_a_plain_text_input_with_no_default_no_placeholder_and_no_select(): void
    {
        $field = collect((new BoxNowDescriptor)->fields())->first(static fn (CourierField $f): bool => $f->name === 'origin_id');

        $this->assertSame(CourierField::TEXT, $field->kind);
        $this->assertSame([], $field->defaults, 'no hard-coded warehouse id');
        $this->assertNull($field->defaultFor(\EasyCo\Shipping\Carrier\CourierEnvironment::TEST));
        $this->assertSame(BoxNowDescriptor::ORIGIN_ID_PATTERN, $field->pattern);

        $component = Livewire::test(CouriersSettings::class);
        $this->assertNull($component->get('data.boxnow.test.origin_id'), 'nothing pre-filled');
        $this->assertNull($component->get('data.boxnow.production.origin_id'));
        $this->assertNull($component->get('data.boxnow.common.sender_name'));
        $this->assertStringNotContainsString('placeholder="2"', $component->html());

        // a select would carry the field's path in its own tag
        $this->assertDoesNotMatchRegularExpression('/<select[^>]*boxnow\.(test|production)\.origin_id/', $component->html());
        $this->assertStringContainsString(e(__('couriers.boxnow.origin_id_help')), $component->html(), 'the example (2) is only in the hint');
    }

    public function test_saving_stores_the_sender_once_and_the_warehouse_per_environment(): void
    {
        $this->save([
            'boxnow.test.origin_id' => ' 7 ',
            'boxnow.production.origin_id' => '2',
            'boxnow.common.sender_name' => ' Shop Test Ltd ',
            'boxnow.common.sender_phone' => '0888 123 456',
            'boxnow.common.sender_email' => 'shop@example.test',
        ])->assertHasNoFormErrors();

        $this->assertSame('7', $this->stored('couriers.boxnow.test.origin_id'));
        $this->assertSame('2', $this->stored('couriers.boxnow.production.origin_id'));
        $this->assertSame('Shop Test Ltd', $this->stored('couriers.boxnow.sender_name'));
        $this->assertSame('+359888123456', $this->stored('couriers.boxnow.sender_phone'), 'stored as E.164');
        $this->assertSame('shop@example.test', $this->stored('couriers.boxnow.sender_email'));
        $this->assertNull($this->stored('couriers.boxnow.test.sender_name'), 'the sender is not per environment');

        $this->enableBoxNow('test', false);
        $this->assertSame(['originRef' => '7', 'sender' => ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359888123456', 'sender_email' => 'shop@example.test'], 'missing' => []], $this->sender());

        // the page shows what is stored
        $component = Livewire::test(CouriersSettings::class);
        $this->assertSame('7', $component->get('data.boxnow.test.origin_id'));
        $this->assertSame('Shop Test Ltd', $component->get('data.boxnow.common.sender_name'));
    }

    /** @return array<string, array{string, string, string}> */
    public static function badValues(): array
    {
        return [
            'warehouse with a space' => ['boxnow.test.origin_id', 'A 2', 'boxnow.test.origin_id'],
            'warehouse too long' => ['boxnow.production.origin_id', str_repeat('1', 21), 'boxnow.production.origin_id'],
            'warehouse with a slash' => ['boxnow.test.origin_id', '2/3', 'boxnow.test.origin_id'],
            'not a phone' => ['boxnow.common.sender_phone', 'call me', 'boxnow.common.sender_phone'],
            'not an e-mail' => ['boxnow.common.sender_email', 'not-an-email', 'boxnow.common.sender_email'],
        ];
    }

    #[DataProvider('badValues')]
    public function test_a_bad_value_is_refused_and_nothing_is_saved(string $path, string $value, string $errorPath): void
    {
        $this->save(['boxnow.enabled' => true, $path => $value])->assertHasFormErrors([substr($errorPath, 0)]);

        $this->assertNull($this->stored('couriers.boxnow.enabled'), 'nothing of the card was saved');
    }

    public function test_letters_digits_dash_and_underscore_are_a_good_warehouse_number(): void
    {
        $this->save(['boxnow.test.origin_id' => 'WH-2_b'])->assertHasNoFormErrors();

        $this->assertSame('WH-2_b', $this->stored('couriers.boxnow.test.origin_id'));
    }

    public function test_a_stored_value_that_does_not_fit_the_pattern_reads_as_missing(): void
    {
        $this->enableBoxNow();
        app(SiteSettingsRepository::class)->set('couriers.boxnow.test.origin_id', 'bad value!');

        $this->assertContains('origin_id', $this->sender()['missing']);
        $this->assertNull($this->sender()['originRef']);
    }

    public function test_missing_sender_data_is_listed_and_the_warehouse_is_checked_for_the_active_environment(): void
    {
        $this->enableBoxNow();
        $this->assertSame(['origin_id', 'sender_name', 'sender_phone', 'sender_email'], $this->sender()['missing']);

        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.production.origin_id', '2');
        $this->assertContains('origin_id', $this->sender()['missing'], 'the test environment is active and has no warehouse of its own');

        $settings->set('couriers.boxnow.environment', 'production');
        $this->assertNotContains('origin_id', $this->sender()['missing']);
    }

    public function test_the_sender_section_never_changes_the_tab_state_and_a_save_changes_only_the_shown_courier(): void
    {
        $this->enableBoxNow();
        $html = Livewire::test(CouriersSettings::class)->html();
        $this->assertStringContainsString('data-courier-state="ready"', $html, 'a filled-in access section is «ready» even with no sender data');

        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        $this->enableCourier('econt', 'econt-user-stored');
        $before = $this->stored('couriers.econt.test.username');

        $this->save(['boxnow.common.sender_name' => 'Shop Test Ltd']);

        $this->assertSame($before, $this->stored('couriers.econt.test.username'));
        $this->assertTrue(ActivityLogModel::query()->where('field', 'like', 'couriers.boxnow.sender_name%')->exists());
        $this->assertFalse(ActivityLogModel::query()->where('field', 'like', 'couriers.econt.%')->exists());
    }

    public function test_a_sender_value_posted_for_a_courier_without_sender_fields_is_ignored(): void
    {
        $this->save(['econt.common.sender_name' => 'sneaky', 'econt.common.origin_id' => '9'], 'econt');

        $this->assertNull($this->stored('couriers.econt.sender_name'));
        $this->assertNull($this->stored('couriers.econt.origin_id'));
    }

    public function test_a_field_cannot_be_a_secret_in_the_sender_section_nor_carry_a_pattern_unless_it_is_text(): void
    {
        $this->expectException(InvalidCarrierDataException::class);

        new CourierField('x', 'boxnow.x', CourierField::SECRET, true, 20, [], [], true, CourierField::SECTION_SENDER);
    }

    public function test_a_pattern_on_a_non_text_field_is_refused(): void
    {
        $this->expectException(InvalidCarrierDataException::class);

        new CourierField('x', 'boxnow.x', CourierField::EMAIL, true, 20, [], [], true, CourierField::SECTION_SENDER, '/^a$/D');
    }
}
