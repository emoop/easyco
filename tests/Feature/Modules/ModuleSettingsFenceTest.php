<?php

namespace Tests\Feature\Modules;

use App\Settings\Contracts\SiteSettingsReader;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\ReadOnlySiteSettings;
use EasyCo\Modules\ModuleSettingKey;
use EasyCo\Modules\ModuleSettingRefused;
use EasyCo\Modules\ModuleSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Support\InMemoryModuleSettings;

/**
 * SEC-5d (module_api 1.5): a module writes the site settings through ModuleSettings only, and only its own `modules.<code>.*`; it reads the core's settings through the
 * read-only SiteSettingsReader. The real store (SiteModuleSettings over SiteSettingsRepository) and the test double both go through the same fence (ModuleSettingKey).
 */
class ModuleSettingsFenceTest extends TestCase
{
    use RefreshDatabase;

    private function settings(): ModuleSettings
    {
        return app(ModuleSettings::class);
    }

    private function repository(): SiteSettingsRepository
    {
        return app(SiteSettingsRepository::class);
    }

    // ---- what a module may do -----------------------------------------------------------------------------------------------------------

    public function test_a_module_writes_reads_and_forgets_its_own_keys(): void
    {
        $this->settings()->set('fake-module', 'modules.fake-module.options.weight', '12');

        $this->assertSame('12', $this->settings()->get('fake-module', 'modules.fake-module.options.weight'));
        $this->assertSame('12', $this->repository()->get('modules.fake-module.options.weight'), 'it is the one setting store');

        $this->settings()->forget('fake-module', 'modules.fake-module.options.weight');

        $this->assertNull($this->settings()->get('fake-module', 'modules.fake-module.options.weight'));
    }

    // ---- what it may not ------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{string, string, string}> code, key, reason */
    public static function refused(): array
    {
        return [
            'a courier setting' => ['fake-module', 'couriers.boxnow.waybills', ModuleSettingRefused::NOT_OWN_KEY],
            'a courier credential' => ['fake-module', 'couriers.boxnow.client_secret', ModuleSettingRefused::NOT_OWN_KEY],
            'an admin setting' => ['fake-module', 'admin.activity_log_enabled', ModuleSettingRefused::NOT_OWN_KEY],
            'another module\'s key' => ['fake-module', 'modules.other-module.options.x', ModuleSettingRefused::NOT_OWN_KEY],
            'another module\'s switch' => ['fake-module', 'modules.other-module.enabled', ModuleSettingRefused::NOT_OWN_KEY],
            'the core\'s own module hints' => ['fake-module', 'modules.hints.dismissed', ModuleSettingRefused::NOT_OWN_KEY],
            'a short name, not guessed into place' => ['fake-module', 'options.weight', ModuleSettingRefused::NOT_OWN_KEY],
            'a prefix of the own code only' => ['fake-module', 'modules.fake-module-two.x', ModuleSettingRefused::NOT_OWN_KEY],
            'its own switch' => ['fake-module', 'modules.fake-module.enabled', ModuleSettingRefused::RESERVED],
            'its own licence' => ['fake-module', 'modules.fake-module.licence', ModuleSettingRefused::RESERVED],
            'a level under the licence' => ['fake-module', 'modules.fake-module.licence.key', ModuleSettingRefused::RESERVED],
            'no name' => ['fake-module', 'modules.fake-module.', ModuleSettingRefused::BAD_KEY],
            'an upper-case name' => ['fake-module', 'modules.fake-module.Options', ModuleSettingRefused::BAD_KEY],
            'an empty level' => ['fake-module', 'modules.fake-module.options..x', ModuleSettingRefused::BAD_KEY],
            'a path trick' => ['fake-module', 'modules.fake-module.../couriers.boxnow', ModuleSettingRefused::BAD_KEY],
            'a name over 100 characters' => ['fake-module', 'modules.fake-module.'.'a', ModuleSettingRefused::BAD_KEY],
            'the core\'s code' => ['hints', 'modules.hints.dismissed', ModuleSettingRefused::BAD_KEY],
            'a code that is no code' => ['Not A Code', 'modules.Not A Code.x', ModuleSettingRefused::BAD_KEY],
            'an empty code' => ['', 'modules..x', ModuleSettingRefused::BAD_KEY],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_module_cannot_write_outside_its_own_keys(string $code, string $key, string $reason): void
    {
        if ($key === 'modules.fake-module.'.'a') {
            $key = 'modules.fake-module.'.str_repeat('a', ModuleSettingKey::MAX_NAME_LENGTH + 1);
        }

        $before = $this->snapshot();

        try {
            $this->settings()->set($code, $key, 'x');
            $this->fail('the write was accepted');
        } catch (ModuleSettingRefused $e) {
            $this->assertSame($reason, $e->reason);
        }

        $this->assertSame($before, $this->snapshot(), 'nothing was written');
    }

    #[DataProvider('refused')]
    public function test_nor_read_or_forget_outside_them(string $code, string $key, string $reason): void
    {
        if ($key === 'modules.fake-module.'.'a') {
            $key = 'modules.fake-module.'.str_repeat('a', ModuleSettingKey::MAX_NAME_LENGTH + 1);
        }

        $this->repository()->set('couriers.boxnow.waybills', 'one_click');
        $before = $this->snapshot();

        foreach (['get' => [$code, $key], 'forget' => [$code, $key]] as $method => $arguments) {
            try {
                $this->settings()->{$method}(...$arguments);
                $this->fail($method.' was accepted');
            } catch (ModuleSettingRefused $e) {
                $this->assertSame($reason, $e->reason, $method);
            }
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_core_s_settings_are_untouched_by_a_refused_write(): void
    {
        $this->repository()->set('couriers.boxnow.waybills', 'manual');

        try {
            $this->settings()->set('fake-module', 'couriers.boxnow.waybills', 'one_click');
        } catch (ModuleSettingRefused) {
        }

        $this->assertSame('manual', $this->repository()->get('couriers.boxnow.waybills'));
    }

    public function test_the_test_double_is_fenced_the_same_way(): void
    {
        $double = new InMemoryModuleSettings;
        $double->set('fake-module', 'modules.fake-module.x', '1');

        $this->assertSame('1', $double->get('fake-module', 'modules.fake-module.x'));
        $this->expectException(ModuleSettingRefused::class);

        $double->set('fake-module', 'couriers.boxnow.waybills', '1');
    }

    // ---- reading the core's settings -----------------------------------------------------------------------------------------------------

    public function test_a_module_reads_core_settings_through_a_reader_that_cannot_write(): void
    {
        $this->repository()->set('site.locale', 'bg');
        $reader = app(SiteSettingsReader::class);

        $this->assertInstanceOf(ReadOnlySiteSettings::class, $reader);
        $this->assertNotInstanceOf(SiteSettingsRepository::class, $reader);
        $this->assertSame('bg', $reader->get('site.locale'));
        $this->assertSame(['site.locale' => 'bg', 'site.nothing_here' => null], $reader->getMany(['site.locale', 'site.nothing_here']));
        foreach (['set', 'forget', 'setMany', 'delete'] as $writer) {
            $this->assertFalse(method_exists($reader, $writer), 'the reader has no '.$writer.'()');
        }
        $this->assertSame([], array_values(array_filter(
            (new \ReflectionClass($reader))->getProperties(),
            static fn (\ReflectionProperty $p): bool => $p->isPublic(),
        )), 'and hands out nothing it wraps');
    }

    /** @return array<string, ?string> */
    private function snapshot(): array
    {
        return \Illuminate\Support\Facades\DB::table('site_settings')->orderBy('key')->pluck('value', 'key')->all();
    }
}
