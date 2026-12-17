<?php

namespace Tests\Fixtures\Modules\FakeModule;

use EasyCo\Extensibility\Hook;
use EasyCo\Modules\ModulePoints;
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\ServiceProvider;

/**
 * A fixture module that uses every MOD-4 point (X1, X2, X3, X5's slot) for the courier named in `$courier`. The statics let a test choose how the assembler
 * behaves and read what was called; FakeModules::resetFakeModule() puts them back.
 */
final class PointsProvider extends ServiceProvider
{
    public static string $courier = 'boxnow';

    /** delegate | throw | refuse | not_a_draft | broken_draft */
    public static string $assemblerMode = 'delegate';

    public static string $panelView = 'fake-module::panel';

    /** The courier code X1 adds `label` to (null = X1 not used). */
    public static ?string $capabilityFor = null;

    /** module_api 1.4: also declare ModulePoints::ADDRESS_ORDERS for the courier. */
    public static bool $addressOrders = false;

    /** SEC-5d: with `$assemblerMode = 'tamper'`: which fact the draft gets wrong (`order`, `carrier`, `cod`, `phone`) and the wrong value. */
    public static string $tamper = 'order';

    public static string $tamperValue = '';

    /** VAL-2d: with `$assemblerMode = 'refuse_field'`: the field and the label the refusal names (bad_input). */
    public static string $refusalField = 'weight';

    public static string $refusalLabel = 'Weight (grams)';

    /** VAL-2d: declare `CarrierRegistration::panelDefaultsKey()` (at install) with what `$panelDefaults` holds when the key is asked (a Closure is called; a Throwable thrown). */
    public static bool $declareDefaults = false;

    public static mixed $panelDefaults = null;

    public static int $assembled = 0;

    /** @var array<string, mixed> */
    public static array $lastInput = [];

    public static function reset(): void
    {
        self::$courier = 'boxnow';
        self::$assemblerMode = 'delegate';
        self::$panelView = 'fake-module::panel';
        self::$capabilityFor = null;
        self::$assembled = 0;
        self::$lastInput = [];
        self::$addressOrders = false;
        self::$tamper = 'order';
        self::$tamperValue = '';
        self::$refusalField = 'weight';
        self::$refusalLabel = 'Weight (grams)';
        self::$declareDefaults = false;
        self::$panelDefaults = null;
    }

    public function register(): void
    {
        if (self::$capabilityFor !== null) {
            $this->app->make(CarrierRegistry::class)->addCapability(self::$capabilityFor, CarrierCapability::LABEL); // X1
        }

        $this->app->bind(CarrierRegistration::assemblerKey(self::$courier), FakeAssembler::class);          // X2
        $this->app->bind(CarrierRegistration::panelKey(self::$courier), static fn (): string => self::$panelView); // X3

        if (self::$declareDefaults) {
            $this->app->bind(CarrierRegistration::panelDefaultsKey(self::$courier), static fn (): mixed => self::$panelDefaults instanceof \Closure ? (self::$panelDefaults)() : self::$panelDefaults); // VAL-2d
        }

        $points = $this->app->make(ModulePoints::class);
        $points->provide('fake-module', ModulePoints::ASSEMBLER, self::$courier, 'things.make');
        $points->provide('fake-module', ModulePoints::PANEL, self::$courier, 'things.make');

        if (self::$addressOrders) {
            $points->provide('fake-module', ModulePoints::ADDRESS_ORDERS, self::$courier, 'things.make'); // 1.4
        }

        Hook::filter('shipping.method.form_fields', static fn (array $fields): array => [...$fields, TextInput::make('fake_module_field')]); // X5 slot
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/views', 'fake-module');
    }
}
