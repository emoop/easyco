<?php

namespace Tests\Feature\Shipments;

use App\Shipments\ShipmentResult;
use EasyCo\Shipments\Enums\ShipmentEventSource;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Enums\ShipmentTransition;
use EasyCo\Shipping\Carrier\ShipmentError;
use Illuminate\Support\Arr;
use ReflectionClass;
use Tests\TestCase;

/** COUR-3a.5: every closed code the code can produce has a bg AND an en sentence; bg and en move together. */
class ShipmentsLangTest extends TestCase
{
    /** The codes the service itself adds next to the refusals and the courier's closed codes (ShipmentService / the block). */
    private const EXTRA_CODES = ['gateway_exception', 'not_found', 'parcel_count_mismatch', 'conflict', 'size_missing', 'sender_missing', 'generic'];

    /** @return list<string> */
    private function codes(): array
    {
        $refusals = array_values(array_filter(
            (new ReflectionClass(ShipmentResult::class))->getConstants(),
            static fn (mixed $value, string $name): bool => str_starts_with($name, 'REFUSAL_') && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        ));
        $errors = array_values(array_filter((new ReflectionClass(ShipmentError::class))->getConstants(), 'is_string'));

        return array_values(array_unique([...$refusals, ...$errors, ...self::EXTRA_CODES]));
    }

    public function test_the_code_lists_are_what_the_test_thinks_they_are(): void
    {
        $codes = $this->codes();

        foreach (['still_requesting', 'cod_state_unclear', 'bank_transfer_unpaid', 'phone_invalid', 'cod_not_allowed', 'account_overdue', 'courier_unavailable', 'bad_size', 'rejected', 'cannot_cancel', 'unknown_outcome', 'already_live'] as $named) {
            $this->assertContains($named, $codes);
        }
    }

    public function test_every_refusal_and_failure_code_has_a_non_empty_text_in_both_languages(): void
    {
        foreach ($this->codes() as $code) {
            foreach (['bg', 'en'] as $locale) {
                $text = (string) __('shipments.reason.'.$code, [], $locale);

                $this->assertNotSame('shipments.reason.'.$code, $text, "{$locale}: {$code} has no text");
                $this->assertNotSame('', trim($text), "{$locale}: {$code} is empty");
            }
        }
    }

    public function test_every_result_kind_has_its_sentence_in_both_languages(): void
    {
        $kinds = ['created', 'cancelled', 'cancel_pending', 'cancel_refused', 'still_unknown', 'unknown', 'failed', 'label_unavailable'];

        foreach ($kinds as $kind) {
            foreach (['bg', 'en'] as $locale) {
                $this->assertNotSame('shipments.notify.'.$kind, (string) __('shipments.notify.'.$kind, [], $locale), "{$locale}: {$kind}");
            }
        }
    }

    public function test_every_state_event_and_source_has_a_text(): void
    {
        $groups = [
            'state' => ['none', 'requesting', ...ShipmentState::values()],
            'event' => ShipmentTransition::values(),
            'source' => ShipmentEventSource::values(),
            'sizes.boxnow' => ['1', '2', '3'],
        ];

        foreach ($groups as $group => $values) {
            foreach ($values as $value) {
                foreach (['bg', 'en'] as $locale) {
                    $key = "shipments.{$group}.{$value}";
                    $this->assertNotSame($key, (string) __($key, [], $locale), "{$locale}: {$key}");
                }
            }
        }
    }

    public function test_bg_and_en_have_the_same_keys_and_placeholders_in_the_new_groups(): void
    {
        foreach (['shipments', 'couriers'] as $file) {
            $en = Arr::dot(require base_path("lang/en/{$file}.php"));
            $bg = Arr::dot(require base_path("lang/bg/{$file}.php"));

            $this->assertSame(array_keys($en), array_keys($bg), $file);

            foreach ($en as $key => $english) {
                $this->assertNotSame('', trim((string) $english), "{$file}.{$key}");
                $this->assertNotSame('', trim((string) $bg[$key]), "{$file}.{$key}");

                preg_match_all('/:[a-z_]+/', (string) $english, $enPlaceholders);
                preg_match_all('/:[a-z_]+/', (string) $bg[$key], $bgPlaceholders);
                $this->assertEqualsCanonicalizing($enPlaceholders[0], $bgPlaceholders[0], "{$file}.{$key}");
            }
        }
    }

    public function test_every_sender_field_of_the_courier_has_a_label_and_a_hint_in_both_languages(): void
    {
        foreach ((new \EasyCo\CourierBoxNow\BoxNowDescriptor)->fields() as $field) {
            if (! $field->isSender()) {
                continue;
            }

            foreach (['bg', 'en'] as $locale) {
                foreach ([$field->label, $field->label.'_help'] as $key) {
                    $this->assertNotSame('couriers.'.$key, (string) __('couriers.'.$key, [], $locale), "{$locale}: {$key}");
                }
            }
        }
    }

    public function test_the_cod_accounting_texts_are_untouched(): void
    {
        // wording pending an accountant decision: this stage does not edit it
        $this->assertSame('Receipt for cash on delivery', __('couriers.options.cod_accounting', [], 'en'));
    }
}
