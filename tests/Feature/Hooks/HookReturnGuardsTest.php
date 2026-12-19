<?php

namespace Tests\Feature\Hooks;

use App\Hooks\HookReturnGuards;
use App\Media\Usage\MediaUsageProvider;
use App\Media\Usage\ProductPhotos;
use EasyCo\Extensibility\Hook;
use EasyCo\Extensibility\HookRegistry;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Tests\TestCase;

/**
 * VAL-2e, the door «a filter listener's return → the core» (validation-architecture.md §3.3c).
 *
 * The guards are set on the one registry (AppServiceProvider), so every caller of the hook has them. Most tests use a fresh registry with
 * the same guards, so the log can be read; one runs on the app's registry to prove the wiring.
 */
final class HookReturnGuardsTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $log = [];

    private HookRegistry $hooks;

    protected function setUp(): void
    {
        parent::setUp();

        $log = &$this->log;
        $logger = new class($log) extends AbstractLogger
        {
            public function __construct(private array &$records) {}

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [(string) $message, $context];
            }
        };
        $this->hooks = new HookRegistry($logger);
        HookReturnGuards::register($this->hooks);
    }

    // ---- the wiring and the inventory -------------------------------------------------------------------------------------------

    public function test_the_apps_own_registry_has_the_guards(): void
    {
        $registry = app(HookRegistry::class);
        $registry->addFilter('catalog.variation.barcode', static fn (): string => str_repeat('9', 300), 100);

        $this->assertSame('', Hook::apply('catalog.variation.barcode', ''), 'a 300 character barcode would not fit the column: the value from before stands');
    }

    public function test_every_filter_the_core_applies_is_either_guarded_or_named_as_validated_by_its_consumer(): void
    {
        // the filters whose consumer already validates the return (the reason is in validation-architecture.md §3.3c)
        $validatedByConsumer = [
            'shipping.quotes', 'shipping.method.form_fields', 'storefront.header.elements', 'storefront.footer.blocks', 'privacy.customer.lists',
        ];
        $found = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            // a literal hook name, or the constant that holds it
            preg_match_all('/Hook::apply\(\s*[\'"]([a-z0-9_.]+)[\'"]/', $code, $literal);
            foreach ($literal[1] as $name) {
                $found[$name] = true;
            }
            preg_match_all('/Hook::apply\(\s*(?:self|static)::([A-Z_]+)/', $code, $constants);
            foreach ($constants[1] as $constant) {
                if (preg_match('/const\s+'.$constant.'\s*=\s*[\'"]([a-z0-9_.]+)[\'"]/', $code, $value) === 1) {
                    $found[$value[1]] = true;
                }
            }
        }

        $this->assertNotEmpty($found);
        $unknown = array_diff(array_keys($found), HookReturnGuards::HOOKS, $validatedByConsumer);
        $this->assertSame([], array_values($unknown), 'a filter the core applies has no guard and is not named as validated by its consumer: add a guard (HookReturnGuards) or name it here and in validation-architecture.md §3.3c');

        $gone = array_diff([...HookReturnGuards::HOOKS, ...$validatedByConsumer], array_keys($found));
        $this->assertSame([], array_values($gone), 'a listed filter is not applied by the core any more');
    }

    // ---- the text filters -------------------------------------------------------------------------------------------------------

    /** @return array<string, array{string, mixed, bool}> */
    public static function textCases(): array
    {
        return [
            'barcode, a good one' => ['catalog.variation.barcode', '5901234123457', true],
            'barcode, none' => ['catalog.variation.barcode', '', true],
            'barcode, none as null' => ['catalog.variation.barcode', null, true],
            'barcode, not a string' => ['catalog.variation.barcode', 5901234123457, false],
            'barcode, an array' => ['catalog.variation.barcode', ['x'], false],
            'barcode, too long' => ['catalog.variation.barcode', str_repeat('1', 256), false],
            'barcode, exactly the column' => ['catalog.variation.barcode', str_repeat('1', 255), true],
            'barcode, a newline' => ['catalog.variation.barcode', "123\n456", false],
            'barcode, a bidi override' => ['catalog.variation.barcode', "123\u{202E}456", false],
            'base sku, a good one' => ['catalog.product.base_sku', 'SKU-1', true],
            'base sku, emptied' => ['catalog.product.base_sku', '', false],
            'base sku, null' => ['catalog.product.base_sku', null, false],
            'base sku, too long' => ['catalog.product.base_sku', str_repeat('A', 256), false],
            'variation sku, a tab' => ['catalog.variation.sku', "A\tB", false],
            'variation sku, a good one' => ['catalog.variation.sku', 'SKU-1-RED', true],
            'slug, a good one' => ['catalog.product.slug', 'cherven-tricot', true],
            'slug, not a string' => ['catalog.product.slug', 12, false],
            'slug, too long' => ['catalog.product.slug', str_repeat('a', 256), false],
        ];
    }

    #[DataProvider('textCases')]
    public function test_a_text_return_is_kept_only_when_it_fits(string $hook, mixed $returned, bool $kept): void
    {
        $this->hooks->addFilter($hook, static fn (): mixed => $returned);

        $result = $this->hooks->applyFilters($hook, 'BEFORE-1');

        $this->assertSame($kept ? $returned : 'BEFORE-1', $result);
        $this->assertCount($kept ? 0 : 1, $this->log);
    }

    public function test_a_refused_return_is_logged_by_hook_and_reason_and_never_by_value(): void
    {
        $this->hooks->addFilter('catalog.variation.barcode', static fn (): string => "SECRET\n4242");

        $this->hooks->applyFilters('catalog.variation.barcode', '');

        $this->assertCount(1, $this->log);
        $this->assertSame('catalog.variation.barcode', $this->log[0][1]['hook']);
        $this->assertSame('not_plain_text', $this->log[0][1]['reason']);
        $this->assertStringNotContainsString('SECRET', json_encode($this->log));
        $this->assertStringNotContainsString('4242', json_encode($this->log));
    }

    public function test_the_next_listener_works_on_the_kept_value_not_on_the_refused_one(): void
    {
        $this->hooks->addFilter('catalog.product.base_sku', static fn (string $v): string => str_repeat('X', 400), 10);
        $this->hooks->addFilter('catalog.product.base_sku', static fn (string $v): string => $v.'-OK', 20);

        $this->assertSame('START-OK', $this->hooks->applyFilters('catalog.product.base_sku', 'START'));
    }

    // ---- privacy export sections ------------------------------------------------------------------------------------------------

    /** @return array<string, array{title: string, data: array<mixed>}> */
    private function sections(): array
    {
        return ['account' => ['title' => 'Account', 'data' => ['a' => 1]], 'lists' => ['title' => 'Lists', 'data' => []]];
    }

    public function test_a_listener_may_add_a_section_and_fill_a_built_in_one(): void
    {
        $this->hooks->addFilter('privacy.export.sections', static function (array $s): array {
            $s['lists']['data'] = ['newsletter'];
            $s['extra'] = ['title' => 'Extra', 'data' => ['x' => 'y']];

            return $s;
        });

        $result = $this->hooks->applyFilters('privacy.export.sections', $this->sections(), 'a@b.c');

        $this->assertSame(['newsletter'], $result['lists']['data']);
        $this->assertArrayHasKey('extra', $result);
        $this->assertSame([], $this->log);
    }

    public function test_a_listener_can_never_remove_a_section(): void
    {
        $this->hooks->addFilter('privacy.export.sections', static function (array $s): array {
            unset($s['account']);

            return $s;
        });

        $this->assertSame($this->sections(), $this->hooks->applyFilters('privacy.export.sections', $this->sections(), 'a@b.c'));
        $this->assertSame('section_removed', $this->log[0][1]['reason']);
    }

    public function test_a_refused_export_return_keeps_the_core_sections_and_the_listeners_good_new_ones(): void
    {
        $extra = ['title' => 'Extra', 'data' => ['x' => 'y']];
        $this->hooks->addFilter('privacy.export.sections', static function (array $s) use ($extra): array {
            unset($s['account']);
            $s['lists'] = ['title' => 'Lists', 'data' => ['overwritten in a refused return']];

            return $s + ['extra' => $extra, 'broken' => 'x', 'half' => ['title' => 'Half']];
        }, 10);
        // the next listener works on what was kept
        $this->hooks->addFilter('privacy.export.sections', static fn (array $s): array => $s + ['later' => $extra], 20);

        $result = $this->hooks->applyFilters('privacy.export.sections', $this->sections(), 'a@b.c');

        $this->assertSame($this->sections() + ['extra' => $extra, 'later' => $extra], $result, 'the built-in sections are as they were; only well-shaped new ones were taken');
        $this->assertCount(1, $this->log);
        $this->assertSame('section_removed', $this->log[0][1]['reason']);
    }

    public function test_an_empty_export_return_never_leaves_less_than_the_core_sections(): void
    {
        $this->hooks->addFilter('privacy.export.sections', static fn (): array => []);

        $this->assertSame($this->sections(), $this->hooks->applyFilters('privacy.export.sections', $this->sections(), 'a@b.c'));
        $this->assertSame('privacy.export.sections', $this->log[0][1]['hook']);
    }

    public function test_an_export_return_that_breaks_a_built_in_section_is_refused_whole(): void
    {
        foreach ([null, 'text', ['account' => ['title' => 'A', 'data' => []], 'lists' => 'x'], ['account' => ['title' => 'A'], 'lists' => ['title' => 'L', 'data' => []]]] as $bad) {
            $hooks = new HookRegistry(new NullLogger);
            HookReturnGuards::register($hooks);
            $hooks->addFilter('privacy.export.sections', static fn (): mixed => $bad);

            $this->assertSame($this->sections(), $hooks->applyFilters('privacy.export.sections', $this->sections(), 'a@b.c'));
        }
    }

    public function test_a_new_section_of_a_wrong_shape_is_left_to_the_builder_which_drops_it_and_keeps_the_rest(): void
    {
        $this->hooks->addFilter('privacy.export.sections', static fn (array $s): array => [...$s, 'broken' => 'x']);

        $this->assertArrayHasKey('broken', $this->hooks->applyFilters('privacy.export.sections', $this->sections(), 'a@b.c'), 'the guard does not repeat the builder\'s own check of a new section');
    }

    // ---- media usages -----------------------------------------------------------------------------------------------------------

    public function test_a_listener_may_add_a_media_provider_but_never_remove_one(): void
    {
        $builtIn = new ProductPhotos;
        $extra = new class implements MediaUsageProvider
        {
            public function counts(array $ids): array
            {
                return [];
            }

            public function usagesOf(int $id): array
            {
                return [];
            }

            public function excludeUsed(Builder $query): void {}
        };

        $this->hooks->addFilter('media.usages', static fn (array $p): array => [...$p, $extra], 10);
        $this->assertSame([$builtIn, $extra], $this->hooks->applyFilters('media.usages', [$builtIn]));
        $this->assertSame([], $this->log);

        $hooks = new HookRegistry(new NullLogger);
        HookReturnGuards::register($hooks);
        $hooks->addFilter('media.usages', static fn (array $p): array => [], 10);
        $this->assertSame([$builtIn], $hooks->applyFilters('media.usages', [$builtIn]), 'a file is swept when no provider uses it: dropping a provider would let a used file go');

        // replacing a built-in provider is removing it, and the refusal is logged
        $this->hooks->addFilter('media.usages', static fn (array $p): array => [$extra], 20);
        $this->assertSame([$builtIn, $extra], $this->hooks->applyFilters('media.usages', [$builtIn]));
        $this->assertSame(['media.usages', 'provider_removed'], [$this->log[0][1]['hook'], $this->log[0][1]['reason']]);

        // an entry that is not a provider is the registry's to skip and log (MediaUsageRegistryTest), not a reason to refuse the list
        $hooks = new HookRegistry(new NullLogger);
        HookReturnGuards::register($hooks);
        $hooks->addFilter('media.usages', static fn (array $p): array => [...$p, 'not a provider'], 10);
        $this->assertSame([$builtIn, 'not a provider'], $hooks->applyFilters('media.usages', [$builtIn]));

        $hooks = new HookRegistry(new NullLogger);
        HookReturnGuards::register($hooks);
        $hooks->addFilter('media.usages', static fn (): string => 'x', 10);
        $this->assertSame([$builtIn], $hooks->applyFilters('media.usages', [$builtIn]));
    }

    // ---- the express checkout slot ----------------------------------------------------------------------------------------------

    public function test_the_express_slot_takes_a_list_and_a_name_is_a_view_name_or_nothing(): void
    {
        $this->hooks->addFilter('storefront.checkout.express', static fn (array $p): array => [...$p, 'wallet::button', 'storefront.express.wallet']);
        $this->assertSame(['wallet::button', 'storefront.express.wallet'], $this->hooks->applyFilters('storefront.checkout.express', []));

        foreach (['view', 5, null] as $bad) {
            $hooks = new HookRegistry(new NullLogger);
            HookReturnGuards::register($hooks);
            $hooks->addFilter('storefront.checkout.express', static fn (): mixed => $bad);

            $this->assertSame([], $hooks->applyFilters('storefront.checkout.express', []), 'refused: '.json_encode($bad));
        }

        foreach (['../../etc/passwd', 'a b', "x\n", '', 'storefront.', 5, ['x'], str_repeat('a', 191)] as $name) {
            $this->assertFalse(HookReturnGuards::isViewName($name), 'not a view name: '.json_encode($name));
        }
        foreach (['wallet', 'storefront.express.wallet', 'pkg::a.b-c_d'] as $name) {
            $this->assertTrue(HookReturnGuards::isViewName($name));
        }
    }

    public function test_a_listener_that_throws_still_fails_the_write_loudly(): void
    {
        $this->hooks->addFilter('catalog.product.slug', static function (): never {
            throw new \RuntimeException('boom');
        });

        $this->expectException(\RuntimeException::class);
        $this->hooks->applyFilters('catalog.product.slug', 'x', 'Name');
    }
}
