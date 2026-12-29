<?php

namespace Tests\Feature\Modules;

use App\Modules\SiteModuleSettings;
use App\Providers\Filament\AdminPanelProvider;
use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\GateReason;
use EasyCo\Modules\ModuleReason;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSettings;
use EasyCo\Modules\ModuleSource;
use EasyCo\Modules\ModuleState;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\Modules\FakeModule\FakePage;
use Tests\Fixtures\Modules\FakeModule\Manifest;
use Tests\Fixtures\Modules\FakeModule\Provider;
use Tests\Fixtures\Modules\FakeModule\ThrowingProvider;
use Tests\Support\ArrayLogger;
use Tests\Support\FakeModules;
use Tests\Support\InMemoryLicenceStore;
use Tests\Support\InMemoryModuleSettings;
use Tests\Support\MakesLicenceKeys;
use Tests\TestCase;

/**
 * MOD-1: the module mechanism, through a fixture package that is read by the REAL ComposerModuleSource (only the list of install paths is the test's own).
 */
class ModuleMechanismTest extends TestCase
{
    use FakeModules;
    use MakesLicenceKeys;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetFakeModule();
    }

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        parent::tearDown();
    }

    private function normal(string $path): string
    {
        return str_replace('\\', '/', (string) realpath($path));
    }

    /** @return list<string> */
    private function migratorPaths(): array
    {
        return array_map($this->normal(...), $this->app->make('migrator')->paths());
    }

    /** @return list<string> */
    private function pagesOfPanel(ModuleRegistry $registry): array
    {
        $this->app->instance(ModuleRegistry::class, $registry);

        return array_values((new AdminPanelProvider($this->app))->panel(Panel::make())->getPages());
    }

    public function test_an_installed_module_is_discovered_with_its_manifest(): void
    {
        $modules = $this->registry()->modules();

        $this->assertCount(1, $modules);
        $info = $modules[0];
        $this->assertSame('fake-module', $info->code);
        $this->assertSame('fixture/fake-module', $info->package);
        $this->assertSame('Fake module', $info->name);
        $this->assertSame('1.2.0', $info->version);
        $this->assertSame('2026-03-01', $info->releasedOn);
        $this->assertSame(ModuleState::ACTIVE, $info->state);
        $this->assertTrue($info->isInstalled() && $info->isCompatible() && $info->isEnabled());
        $this->assertSame([], $info->reasons);
        $this->assertSame(['things.make', 'things.print'], $info->features());
    }

    public function test_an_enabled_module_boots_its_provider_migrations_lang_and_page(): void
    {
        $registry = $this->registry();
        $registry->boot($this->app);

        $this->assertSame(1, Provider::$registered);
        $this->assertSame(1, Provider::$booted);
        $this->assertSame('registered', $this->app->make('fake-module.marker'));
        $this->assertContains($this->normal($this->fixturePath().'/database/migrations'), $this->migratorPaths());
        $this->assertSame('Hello from the module', trans('fake-module::messages.hello', [], 'en'));
        $this->assertSame('Здравей от модула', trans('fake-module::messages.hello', [], 'bg'));
        $this->assertContains(FakePage::class, $this->pagesOfPanel($registry));
    }

    public function test_the_registry_boots_a_module_once(): void
    {
        $registry = $this->registry();
        $registry->boot($this->app);
        $registry->boot($this->app);

        $this->assertSame(1, Provider::$registered);
    }

    public function test_a_disabled_module_loads_only_migrations_and_lang(): void
    {
        $registry = $this->registry(new InMemoryModuleSettings(['fake-module' => false]));
        $registry->boot($this->app);

        $info = $registry->find('fake-module');
        $this->assertSame(ModuleState::DISABLED, $info->state);
        $this->assertTrue($info->isCompatible());
        $this->assertFalse($info->isEnabled());
        $this->assertSame(ModuleReason::DISABLED, $info->reasons[0]->code);

        $this->assertSame(0, Provider::$registered, 'no provider runs');
        $this->assertSame(0, Provider::$booted);
        $this->assertFalse($this->app->bound('fake-module.marker'));
        $this->assertContains($this->normal($this->fixturePath().'/database/migrations'), $this->migratorPaths(), 'its data stays readable');
        $this->assertSame('Hello from the module', trans('fake-module::messages.hello', [], 'en'));
        $this->assertNotContains(FakePage::class, $this->pagesOfPanel($registry), 'no page');
        $this->assertSame([], $registry->filamentPages());
    }

    public function test_a_module_whose_api_range_does_not_fit_is_not_registered_and_logged_once(): void
    {
        $logger = new ArrayLogger;
        $registry = $this->registry(moduleApi: '2.0', logger: $logger);
        $registry->boot($this->app);
        $registry->boot($this->app);
        $registry->modules();

        $info = $registry->find('fake-module');
        $this->assertSame(ModuleState::INCOMPATIBLE, $info->state);
        $this->assertFalse($info->isCompatible());
        $this->assertSame(ModuleReason::API_RANGE, $info->reasons[0]->code);
        $this->assertStringContainsString('^1.0', $info->reasons[0]->detail);
        $this->assertStringContainsString('2.0', $info->reasons[0]->detail);

        $this->assertSame(0, Provider::$registered);
        $this->assertNotContains($this->normal($this->fixturePath().'/database/migrations'), $this->migratorPaths(), 'nothing of it is registered');
        $this->assertNotContains(FakePage::class, $this->pagesOfPanel($registry));
        $this->assertCount(1, $logger->records, 'one log line');
        $this->assertSame('warning', $logger->records[0]['level']);
    }

    public function test_the_gate_answers_for_each_state(): void
    {
        $this->newKeyPair();
        $active = $this->gate($this->registry(), new InMemoryLicenceStore(['fake-module' => $this->key()]), $this->verifier());
        $this->assertTrue($active->allows('fake-module', 'things.make'));
        $this->assertSame(GateReason::UNKNOWN_FEATURE, $active->decide('fake-module', 'things.delete')->reason);
        $this->assertSame(GateReason::NOT_INSTALLED, $active->decide('other-module', 'things.make')->reason);

        $off = $this->gate($this->registry(new InMemoryModuleSettings(['fake-module' => false])));
        $this->assertFalse($off->allows('fake-module', 'things.make'));
        $this->assertSame(GateReason::DISABLED, $off->decide('fake-module', 'things.make')->reason);

        $incompatible = $this->gate($this->registry(moduleApi: '3.1'));
        $this->assertSame(GateReason::INCOMPATIBLE, $incompatible->decide('fake-module', 'things.make')->reason);

        Manifest::$override = ['version' => 'one'];
        $invalid = $this->gate($this->registry());
        $this->assertSame(GateReason::INVALID, $invalid->decide('fake-module', 'things.make')->reason);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function brokenManifests(): array
    {
        return [
            'bad version' => [['version' => 'one'], ModuleReason::MANIFEST_BROKEN],
            'version with a v' => [['version' => 'v1.0.0'], ModuleReason::MANIFEST_BROKEN],
            'bad date format' => [['releasedOn' => '01.03.2026'], ModuleReason::MANIFEST_BROKEN],
            'date that does not exist' => [['releasedOn' => '2026-02-30'], ModuleReason::MANIFEST_BROKEN],
            'empty name' => [['name' => ' '], ModuleReason::MANIFEST_BROKEN],
            'bad code' => [['code' => 'Fake_Module'], ModuleReason::MANIFEST_BROKEN],
            'code differs from composer.json' => [['code' => 'another-module'], ModuleReason::CODE_MISMATCH],
            'bad api range' => [['requiresModuleApi' => '>=1.0'], ModuleReason::MANIFEST_BROKEN],
            'provider class missing' => [['provider' => 'Nope\\Missing\\Provider'], ModuleReason::MANIFEST_BROKEN],
            'provider is not a service provider' => [['provider' => \stdClass::class], ModuleReason::MANIFEST_BROKEN],
            'migrations folder missing' => [['migrationsPath' => '/no/such/folder'], ModuleReason::MANIFEST_BROKEN],
            'lang folder missing' => [['langPath' => '/no/such/folder'], ModuleReason::MANIFEST_BROKEN],
            'page class missing' => [['filamentPages' => ['Nope\\Missing\\Page']], ModuleReason::MANIFEST_BROKEN],
            'bad feature code' => [['features' => ['Make Things']], ModuleReason::MANIFEST_BROKEN],
            'the manifest throws' => [['name' => fn () => throw new \RuntimeException('boom')], ModuleReason::MANIFEST_BROKEN],
        ];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('brokenManifests')]
    public function test_a_broken_manifest_is_refused_with_a_reason_and_never_breaks_the_boot(array $override, string $reason): void
    {
        Manifest::$override = $override;
        $logger = new ArrayLogger;
        $registry = $this->registry(logger: $logger);

        $registry->boot($this->app);

        $info = $registry->find('fake-module') ?? $registry->modules()[0];
        $this->assertSame(ModuleState::INVALID, $info->state);
        $this->assertSame($reason, $info->reasons[0]->code);
        $this->assertNotSame('', $info->reasons[0]->detail);
        $this->assertFalse($info->isCompatible());
        $this->assertSame(0, Provider::$registered);
        $this->assertSame([], $registry->filamentPages());
        $this->assertNotEmpty($logger->records);
    }

    public function test_a_package_whose_manifest_class_is_missing_is_refused(): void
    {
        $dir = sys_get_temp_dir().'/easyco-mod1-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/composer.json', json_encode(['name' => 'x/y', 'type' => 'easyco-module', 'extra' => ['easyco-module' => ['code' => 'ghost', 'manifest' => 'Ghost\\Manifest']]]));

        try {
            $registry = $this->registry(packages: [['name' => 'x/y', 'path' => $dir]]);
            $registry->boot($this->app);

            $info = $registry->modules()[0];
            $this->assertSame('ghost', $info->code);
            $this->assertSame(ModuleState::INVALID, $info->state);
            $this->assertSame(ModuleReason::MANIFEST_MISSING, $info->reasons[0]->code);
        } finally {
            @unlink($dir.'/composer.json');
            @rmdir($dir);
        }
    }

    public function test_a_package_that_does_not_say_how_to_load_it_is_refused(): void
    {
        $dir = sys_get_temp_dir().'/easyco-mod1-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/composer.json', json_encode(['name' => 'x/y', 'type' => 'easyco-module']));

        try {
            $registry = $this->registry(packages: [['name' => 'x/y', 'path' => $dir], ['name' => 'x/none', 'path' => null]]);
            $registry->boot($this->app);

            $this->assertCount(2, $registry->modules());
            foreach ($registry->modules() as $info) {
                $this->assertSame(ModuleState::INVALID, $info->state);
                $this->assertSame(ModuleReason::SOURCE, $info->reasons[0]->code);
            }
        } finally {
            @unlink($dir.'/composer.json');
            @rmdir($dir);
        }
    }

    public function test_two_packages_with_one_code_second_is_refused(): void
    {
        $registry = $this->registry(packages: [
            ['name' => 'fixture/fake-module', 'path' => $this->fixturePath()],
            ['name' => 'fixture/fake-module-copy', 'path' => $this->fixturePath()],
        ]);
        $registry->boot($this->app);

        $this->assertSame(ModuleState::ACTIVE, $registry->modules()[0]->state);
        $this->assertSame(ModuleState::INVALID, $registry->modules()[1]->state);
        $this->assertSame(ModuleReason::DUPLICATE_CODE, $registry->modules()[1]->reasons[0]->code);
        $this->assertSame(1, Provider::$registered);
    }

    public function test_a_provider_that_fails_is_logged_and_the_shop_boots(): void
    {
        Manifest::$override = ['provider' => ThrowingProvider::class];
        $logger = new ArrayLogger;
        $registry = $this->registry(logger: $logger);

        $registry->boot($this->app);

        $this->assertTrue(collect($logger->records)->contains(fn (array $r): bool => $r['level'] === 'error' && str_contains($r['message'], 'provider failed on purpose')));
    }

    public function test_the_switch_is_a_site_setting_and_on_by_default(): void
    {
        $settings = $this->app->make(ModuleSettings::class);
        $this->assertInstanceOf(SiteModuleSettings::class, $settings);
        $this->assertTrue($settings->isEnabled('fake-module'), 'default after install: on');

        $settings->setEnabled('fake-module', false);
        $this->assertSame('0', DB::table('site_settings')->where('key', 'modules.fake-module.enabled')->value('value'));
        $this->assertSame(ModuleState::DISABLED, $this->registry($settings)->modules()[0]->state);

        $settings->setEnabled('fake-module', true);
        $this->assertSame(ModuleState::ACTIVE, $this->registry($settings)->modules()[0]->state);
    }

    public function test_an_unreadable_settings_store_means_the_default_and_never_a_broken_boot(): void
    {
        $broken = new class implements ModuleSettings
        {
            public function isEnabled(string $code): bool
            {
                throw new \RuntimeException('no table yet');
            }

            public function setEnabled(string $code, bool $enabled): void {}

            public function get(string $code, string $key): ?string
            {
                return null;
            }

            public function set(string $code, string $key, string $value): void {}

            public function forget(string $code, string $key): void {}
        };

        $this->assertSame(ModuleState::ACTIVE, $this->registry($broken)->modules()[0]->state);
    }

    public function test_with_no_module_installed_the_shop_boots_as_before_and_touches_nothing(): void
    {
        $this->assertSame('1.0.0', config('easyco.version'));
        $this->assertSame('1.10', config('easyco.module_api'));
        $this->assertTrue(\EasyCo\Modules\ModuleApiRange::satisfies('^1.8', (string) config('easyco.module_api')), 'a module that asks for ^1.8 keeps working');
        $this->assertInstanceOf(ComposerModuleSource::class, $this->app->make(ModuleSource::class));

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $registry = $this->app->make(ModuleRegistry::class);
        $registry->boot($this->app);

        $this->assertSame([], $registry->modules());
        $this->assertSame([], $registry->filamentPages());
        $this->assertSame(0, $queries, 'no module = no query');
        $this->assertNotContains(FakePage::class, $this->pagesOfPanel($registry));
    }

    public function test_the_panel_names_no_module(): void
    {
        $source = (string) file_get_contents(app_path('Providers/Filament/AdminPanelProvider.php'));
        $this->assertStringNotContainsString('courier-pro', $source);
        $this->assertStringNotContainsString('CourierPro', $source);
    }
}
