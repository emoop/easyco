<?php

namespace Tests\Feature\Modules;

use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\ModulePoints;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSource;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Fixtures\Modules\FakeModule\FakeAssembler;
use Tests\Fixtures\Modules\FakeModule\Manifest;
use Tests\Fixtures\Modules\FakeModule\PointsProvider;
use Tests\Fixtures\Modules\SecondModule\SecondAssembler;
use Tests\Fixtures\Modules\SecondModule\SecondProvider;
use Tests\Support\ArrayLogger;
use Tests\Support\FakeModules;
use Tests\TestCase;

/**
 * VAL-2e (module_api 1.9, module-api.md §13): ONE MODULE PER POINT. The first module that declares a point (assembler, panel, address_orders) for a courier keeps it; a second
 * module's declaration is refused (not registered, logged by codes, shown as a conflict on «Модули»); the same module twice is a no-op. And the refused module's container binding
 * does not replace the keeper's: the keeper's licence must guard the code that runs.
 */
class ModulePointClaimTest extends TestCase
{
    use FakeModules;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        SecondProvider::$courier = 'boxnow';
        parent::tearDown();
    }

    private function points(?ArrayLogger $log = null, ?Container $container = null): ModulePoints
    {
        $registry = $this->registry();

        return new ModulePoints($registry, fn () => $this->gate($registry), $log, $container);
    }

    /** @return array<string, array{string}> */
    public static function everyPoint(): array
    {
        return [
            'assembler' => [ModulePoints::ASSEMBLER],
            'panel' => [ModulePoints::PANEL],
            'address_orders' => [ModulePoints::ADDRESS_ORDERS],
        ];
    }

    // --- the declaration -------------------------------------------------------------------------------------------------------------

    #[DataProvider('everyPoint')]
    public function test_the_first_module_keeps_the_point_and_a_second_claim_is_refused(string $point): void
    {
        $log = new ArrayLogger;
        $points = $this->points($log);

        $points->provide('first-module', $point, 'econt', 'waybills.create');
        $points->provide('second-module', $point, 'econt', 'waybills.create');

        $this->assertSame('first-module', $points->moduleOf($point, 'econt'), 'the first module keeps the point');
        $this->assertTrue($points->isProvided($point, 'econt'));
        $this->assertSame([], $points->conflictsOf('first-module'));
        $this->assertSame([['point' => $point, 'subject' => 'econt', 'heldBy' => 'first-module']], $points->conflictsOf('second-module'));
        $this->assertSame(['warning'], array_column($log->records, 'level'));
        $this->assertSame('Module point refused: module=second-module point='.$point.' subject=econt held_by=first-module', $log->records[0]['message']);
    }

    #[DataProvider('everyPoint')]
    public function test_the_same_module_declaring_a_point_twice_changes_nothing(string $point): void
    {
        $log = new ArrayLogger;
        $points = $this->points($log);

        $points->provide('first-module', $point, 'econt', 'waybills.create');
        $points->provide('first-module', $point, 'econt', 'other.feature');

        $this->assertSame('first-module', $points->moduleOf($point, 'econt'));
        $this->assertSame([], $points->conflictsOf('first-module'));
        $this->assertSame([], $log->records, 'a no-op is not a conflict and logs nothing');
    }

    #[DataProvider('everyPoint')]
    public function test_a_refusal_is_per_point_and_per_courier(string $point): void
    {
        $points = $this->points();

        $points->provide('first-module', $point, 'econt', 'waybills.create');
        $points->provide('second-module', $point, 'speedy', 'waybills.create');

        $this->assertSame('first-module', $points->moduleOf($point, 'econt'));
        $this->assertSame('second-module', $points->moduleOf($point, 'speedy'), 'another courier is another seat');
        $this->assertSame([], $points->conflictsOf('second-module'));
    }

    public function test_one_module_may_hold_one_point_while_another_holds_the_next(): void
    {
        $points = $this->points();

        $points->provide('first-module', ModulePoints::ASSEMBLER, 'econt', 'waybills.create');
        $points->provide('second-module', ModulePoints::PANEL, 'econt', 'waybills.create');
        $points->provide('second-module', ModulePoints::ASSEMBLER, 'econt', 'waybills.create');

        $this->assertSame('first-module', $points->moduleOf(ModulePoints::ASSEMBLER, 'econt'));
        $this->assertSame('second-module', $points->moduleOf(ModulePoints::PANEL, 'econt'));
        $this->assertCount(1, $points->conflictsOf('second-module'));
    }

    public function test_a_refusal_is_logged_once_and_by_codes_only(): void
    {
        $log = new ArrayLogger;
        $points = $this->points($log);

        $points->provide('first-module', ModulePoints::PANEL, 'econt', 'waybills.create');
        $points->provide("evil\nmodule <script>", ModulePoints::PANEL, 'econt', 'the feature text must not be logged');
        $points->provide("evil\nmodule <script>", ModulePoints::PANEL, 'econt', 'again');

        $this->assertCount(1, $log->records, 'one line for one refused seat, not one per call');
        $this->assertSame('Module point refused: module=? point=panel subject=econt held_by=first-module', $log->records[0]['message']);
        $this->assertStringNotContainsString('feature', $log->records[0]['message']);
    }

    // --- the binding: the keeper's code runs under the keeper's licence ----------------------------------------------------------------

    public function test_a_refused_module_does_not_leave_its_assembler_and_panel_bound_over_the_keepers(): void
    {
        $container = new Container;
        $points = $this->points(null, $container);
        $points->ownsContainerKeys(ModulePoints::ASSEMBLER, static fn (string $c): array => [CarrierRegistration::assemblerKey($c)]);
        $points->ownsContainerKeys(ModulePoints::PANEL, static fn (string $c): array => [CarrierRegistration::panelKey($c), CarrierRegistration::panelDefaultsKey($c)]);

        // the first module: binds, declares, finishes booting
        $container->bind(CarrierRegistration::assemblerKey('econt'), static fn (): string => 'assembler of first');
        $container->bind(CarrierRegistration::panelKey('econt'), static fn (): string => 'panel of first');
        $points->provide('first-module', ModulePoints::ASSEMBLER, 'econt', 'waybills.create');
        $points->provide('first-module', ModulePoints::PANEL, 'econt', 'waybills.create');
        $points->settle('first-module');

        // the second: binds over, asks (refused), finishes booting; it also brings defaults the first never declared
        $container->bind(CarrierRegistration::assemblerKey('econt'), static fn (): string => 'assembler of second');
        $container->bind(CarrierRegistration::panelKey('econt'), static fn (): string => 'panel of second');
        $container->bind(CarrierRegistration::panelDefaultsKey('econt'), static fn (): array => ['second' => 1]);
        $points->provide('second-module', ModulePoints::ASSEMBLER, 'econt', 'waybills.create');
        $points->provide('second-module', ModulePoints::PANEL, 'econt', 'waybills.create');
        $this->assertSame('assembler of second', $container->make(CarrierRegistration::assemblerKey('econt')), 'until it has finished booting, nothing is undone');
        $points->settle('second-module');

        $this->assertSame('assembler of first', $container->make(CarrierRegistration::assemblerKey('econt')));
        $this->assertSame('panel of first', $container->make(CarrierRegistration::panelKey('econt')));
        $this->assertFalse($container->bound(CarrierRegistration::panelDefaultsKey('econt')), 'the keeper declared no defaults: the refused module\'s defaults are gone too');
    }

    public function test_the_second_module_keeps_what_it_holds_alone(): void
    {
        $container = new Container;
        $points = $this->points(null, $container);
        $points->ownsContainerKeys(ModulePoints::ASSEMBLER, static fn (string $c): array => [CarrierRegistration::assemblerKey($c)]);

        $container->bind(CarrierRegistration::assemblerKey('econt'), static fn (): string => 'first on econt');
        $points->provide('first-module', ModulePoints::ASSEMBLER, 'econt', 'waybills.create');
        $points->settle('first-module');

        $container->bind(CarrierRegistration::assemblerKey('econt'), static fn (): string => 'second on econt');
        $container->bind(CarrierRegistration::assemblerKey('speedy'), static fn (): string => 'second on speedy');
        $points->provide('second-module', ModulePoints::ASSEMBLER, 'econt', 'waybills.create');
        $points->provide('second-module', ModulePoints::ASSEMBLER, 'speedy', 'waybills.create');
        $points->settle('second-module');

        $this->assertSame('first on econt', $container->make(CarrierRegistration::assemblerKey('econt')));
        $this->assertSame('second on speedy', $container->make(CarrierRegistration::assemblerKey('speedy')));
    }

    public function test_settling_with_no_container_or_no_named_keys_does_nothing_and_never_throws(): void
    {
        $this->points()->settle('first-module');
        $this->addToAssertionCount(1);

        $container = new Container;
        $points = $this->points(null, $container);
        $container->bind(CarrierRegistration::assemblerKey('econt'), static fn (): string => 'second');
        $points->provide('first-module', ModulePoints::ASSEMBLER, 'econt');
        $points->provide('second-module', ModulePoints::ASSEMBLER, 'econt');
        $points->settle('second-module');

        $this->assertSame('second', $container->make(CarrierRegistration::assemblerKey('econt')), 'the app names no keys: nothing to undo');
    }

    // --- the whole path: two installed modules through the registry's boot ---------------------------------------------------------------

    private function installTwoModules(): ArrayLogger
    {
        config(['easyco.module_api' => '1.9']);
        Manifest::$override = ['provider' => PointsProvider::class, 'requiresModuleApi' => '^1.4'];
        PointsProvider::$addressOrders = true;
        $fake = $this->fixturePath();
        $second = dirname($fake).'/SecondModule';
        $logger = new ArrayLogger;
        $this->app->instance(LoggerInterface::class, $logger);
        $this->app->singleton(ModuleSource::class, fn () => new ComposerModuleSource(static fn (): array => [
            ['name' => 'fixture/fake-module', 'path' => $fake],
            ['name' => 'fixture/second-module', 'path' => $second],
        ]));
        $this->app->forgetInstance(ModuleRegistry::class);
        $this->app->forgetInstance(ModulePoints::class);

        $this->app->make(ModuleRegistry::class)->boot($this->app);

        return $logger;
    }

    public function test_with_two_installed_modules_the_first_registered_keeps_every_point_of_the_courier(): void
    {
        $this->installTwoModules();
        $points = $this->app->make(ModulePoints::class);

        foreach ([ModulePoints::ASSEMBLER, ModulePoints::PANEL, ModulePoints::ADDRESS_ORDERS] as $point) {
            $this->assertSame('fake-module', $points->moduleOf($point, 'boxnow'), $point);
        }

        $this->assertSame([], $points->conflictsOf('fake-module'));
        $this->assertEqualsCanonicalizing(
            [ModulePoints::ASSEMBLER, ModulePoints::PANEL, ModulePoints::ADDRESS_ORDERS],
            array_column($points->conflictsOf('second-module'), 'point'),
        );
        $this->assertSame(['fake-module'], array_values(array_unique(array_column($points->conflictsOf('second-module'), 'heldBy'))));
    }

    public function test_with_two_installed_modules_the_code_that_runs_is_the_keepers(): void
    {
        $this->installTwoModules();

        $assembler = $this->app->make(CarrierRegistration::assemblerKey('boxnow'));

        $this->assertInstanceOf(FakeAssembler::class, $assembler);
        $this->assertNotInstanceOf(SecondAssembler::class, $assembler, 'not the second module\'s assembler');
        $this->assertSame('fake-module::panel', $this->app->make(CarrierRegistration::panelKey('boxnow')));
        $this->assertFalse($this->app->bound(CarrierRegistration::panelDefaultsKey('boxnow')), 'the keeper declared no defaults, the second module\'s are not left behind');
    }

    public function test_the_booted_conflict_is_one_warning_per_seat_and_the_shop_still_boots(): void
    {
        $logger = $this->installTwoModules();

        $refusals = array_values(array_filter(array_column($logger->records, 'message'), static fn (string $m): bool => str_starts_with($m, 'Module point refused:')));

        $this->assertCount(3, $refusals);
        foreach ($refusals as $line) {
            $this->assertMatchesRegularExpression('/^Module point refused: module=second-module point=(assembler|panel|address_orders) subject=boxnow held_by=fake-module$/', $line);
        }
    }
}
