<?php

namespace Tests\Unit\Architecture;

use App\Support\Scan\PackageSourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * ARCH-1 (CLAUDE.md rules 1 and 9): the boundaries of the packages under packages/EasyCo/ * /src, frozen as they are today.
 *  - a package never names `App\` (the app layer);
 *  - a package names another package only through a pinned pair, and its composer.json `require` lists exactly those pairs;
 *  - a package imports `Illuminate\`, `Filament\` or `Livewire\` (or calls a Laravel global helper such as `app()` / `config()` / `trans()`) only in Persistence/, Providers/, Seeders/, Jobs/, Database/
 *    or a file named Laravel*; every other file that does is pinned below, with its reason.
 * The scanner is PackageSourceScanner::references() (the tokenizer: a comment is never a reference; a class-name string is).
 */
class PackageBoundaryTest extends TestCase
{
    /**
     * from => [to => the classes of `to` the package may name (null: any class of it)].
     * - Pricing: the Money / Currency value objects (CLAUDE.md rule 9), BasisPoints (VAL-4c: Promotions' ceiling is the percent's own maximum), and DefaultCurrency (the one door to the default currency, rule 8) which OperationalSales names.
     * - Shipping: the carrier adapters are plugins of Shipping; they talk to it through its Carrier and Contracts ports.
     * - Inventory: Cart reads stock through StockLevelRepository: allowed, to be reviewed.
     * - Shipping: Shipments names the ONE tracking-number rule (a pure value class, like Pricing's Money), so the aggregate and the courier answers cannot disagree on what a number is (SEC-5d).
     * - Values: the shared value objects (VAL-3, validation-architecture.md §3.1). Account, Staff, Order and the BOX NOW adapter name EmailAddress, the one email rule; Shipping names PostalCode (VAL-3b: the zone matcher compares postcodes in its compact form); Promotions and Cart name PromotionCode (VAL-4c: the one normal form of a promo code); nothing else of Values is named by a package.
     */
    private const ALLOWED = [
        'Account' => ['Values' => ['EmailAddress']],
        'Staff' => ['Values' => ['EmailAddress']],
        'OperationalSales' => ['Pricing' => ['Money', 'Currency', 'DefaultCurrency']],
        'Order' => ['Pricing' => ['Money', 'Currency', 'DefaultCurrency'], 'Values' => ['EmailAddress', 'PhoneKey', 'UnverifiedPhone']],
        'Payment' => ['Pricing' => ['Money', 'Currency', 'DefaultCurrency']],
        'Promotions' => ['Pricing' => ['Money', 'Currency', 'DefaultCurrency', 'BasisPoints'], 'Values' => ['PromotionCode']],
        'CourierBoxNow' => ['Shipping' => null, 'Values' => ['EmailAddress']],
        'CourierEcont' => ['Shipping' => null],
        'CourierSpeedy' => ['Shipping' => null],
        'Cart' => ['Inventory' => ['Contracts\\StockLevelRepository'], 'Values' => ['PromotionCode']],
        'Shipments' => ['Shipping' => ['Carrier\\TrackingNumber']],
        'Shipping' => ['Values' => ['PostalCode']],
    ];

    /** Folders (anywhere under src/) where a package may use the framework, and files named Laravel*: the adapters of the package to Laravel. */
    private const FRAMEWORK_FOLDERS = ['Persistence', 'Providers', 'Seeders', 'Jobs', 'Database'];

    /** The `App\` references: none, today. */
    private const APP_REFERENCES = [];

    /**
     * file (relative to the root) => [number of distinct framework classes and helpers it names, why it is there]. Counted as distinct names: a second use of a class already listed does not
     * change the number, a new class does.
     */
    private const FRAMEWORK_OUTSIDE_ADAPTERS = [
        'packages/EasyCo/Account/src/Security/AccountSessionVersion.php' => [3, 'Session contract, Str and the DB facade: bumps the session version of an account row; to move into Account\'s Persistence — SEC-5e'],
        'packages/EasyCo/Account/src/Security/PasswordPolicy.php' => [1, 'resource_path(): reads the common-password list from the resources folder'],
        'packages/EasyCo/Account/src/Security/SignedLink.php' => [2, 'Carbon and config(): the current time and the app key of a signed account link'],
        'packages/EasyCo/Extensibility/src/Hook.php' => [1, 'app(): the Hook facade resolves the registry from the container'],
        'packages/EasyCo/Media/src/Exceptions/ImageNotCleanableException.php' => [2, 'app() and trans(): the message is translated when the exception is made'],
        'packages/EasyCo/Media/src/Exceptions/UnsupportedFileTypeException.php' => [2, 'app() and trans(): the message is translated when the exception is made'],
        'packages/EasyCo/Media/src/Image/MetadataStripper.php' => [1, 'the Image facade: decodes and re-encodes a picture without its metadata'],
        'packages/EasyCo/Media/src/Storage/MediaUpload.php' => [2, 'ValidationException and app(): the upload door answers with a validation message'],
        'packages/EasyCo/Media/src/Storage/UploadDetailsStash.php' => [2, 'the Cache facade and now(): carries the upload details from the store call to the record'],
        'packages/EasyCo/Media/src/Storage/UploadedFileType.php' => [1, 'Str: makes the stored name of an upload'],
        'packages/EasyCo/Modules/src/ContainerModuleSettings.php' => [1, 'the Container contract: the module mechanism reads module settings from the application, by design'],
        'packages/EasyCo/Modules/src/ManifestReader.php' => [1, 'ServiceProvider: the module mechanism checks a module\'s provider class, by design'],
        'packages/EasyCo/Modules/src/ModulePoints.php' => [1, 'the Container contract: a module refused a point has the bindings it made for it put back to the keeper\'s (VAL-2e), by design'],
        'packages/EasyCo/Modules/src/ModuleRegistry.php' => [1, 'the Application contract: the module mechanism boots the enabled modules, by design'],
    ];

    /** @var array<string, string>|null path => source */
    private static ?array $sources = null;

    // ---- no App\ -------------------------------------------------------------------------------------------------------------------------

    public function test_no_package_names_the_app_layer(): void
    {
        $found = [];

        foreach ($this->sources() as $path => $source) {
            $count = count(array_filter(PackageSourceScanner::references($source), static fn (array $r): bool => str_starts_with($r['name'], 'App\\')));

            if ($count > 0) {
                $found[$path] = $count;
            }
        }

        $this->assertSame(self::APP_REFERENCES, $found, 'a package names a class of App\\ (use, fully qualified name or class-name string): the app layer depends on the packages, never the other way round');
    }

    // ---- package against package -------------------------------------------------------------------------------------------------------

    public function test_a_package_names_another_only_through_a_pinned_pair(): void
    {
        $namespaces = $this->namespaces();
        $found = [];

        foreach ($this->sources() as $path => $source) {
            $from = $this->packageOf($path);

            foreach (PackageSourceScanner::references($source) as $ref) {
                if (preg_match('/^EasyCo\\\\([A-Za-z]+)\\\\(.+)$/', $ref['name'], $m) === 1 && in_array($m[1], $namespaces, true) && $m[1] !== $namespaces[$from]) {
                    $found[$from][$m[1]][$m[2]] = true;
                }
            }
        }

        foreach ($found as $from => $targets) {
            foreach ($targets as $to => $classes) {
                $this->assertArrayHasKey($to, self::ALLOWED[$from] ?? [], $from.' names '.$to.' ('.implode(', ', array_keys($classes)).'): packages reference each other by id or string contract; if this pair is meant, pin it in ALLOWED with its reason');

                $allowedClasses = self::ALLOWED[$from][$to];

                if ($allowedClasses !== null) {
                    $this->assertSame([], array_values(array_diff(array_keys($classes), $allowedClasses)), $from.' names a class of '.$to.' that is not one of the pinned ones');
                }
            }
        }

        $this->assertNotSame([], $found, 'the scan found no cross-package reference at all: the scanner is broken');
    }

    public function test_the_composer_requires_are_exactly_the_allowed_pairs(): void
    {
        $byName = [];

        foreach ($this->composerFiles() as $dir => $composer) {
            $byName[$composer['name']] = $dir;
        }

        $required = [];

        foreach ($this->composerFiles() as $dir => $composer) {
            foreach (array_keys($composer['require'] ?? []) as $dependency) {
                if (str_starts_with($dependency, 'easyco/')) {
                    $this->assertArrayHasKey($dependency, $byName, $dir.' requires '.$dependency.', which is no package of this repository');
                    $required[$dir][] = $byName[$dependency];
                }
            }
        }

        $allowed = array_map(static fn (array $targets): array => array_keys($targets), self::ALLOWED);

        foreach ($required as &$targets) {
            sort($targets);
        }

        unset($targets);
        ksort($required);
        ksort($allowed);

        $this->assertSame($allowed, $required, 'a package\'s composer.json `require` of other easyco packages must equal the pairs ALLOWED here');
    }

    // ---- the framework -------------------------------------------------------------------------------------------------------------------

    public function test_the_framework_is_used_only_in_the_adapters_or_in_a_pinned_file(): void
    {
        $found = [];

        foreach ($this->sources() as $path => $source) {
            if ($this->isAdapterPath(substr($path, strpos($path, '/src/') + 5))) {
                continue;
            }

            $names = [];

            foreach (PackageSourceScanner::references($source) as $ref) {
                if ($ref['kind'] === 'helper' || preg_match('/^(Illuminate|Filament|Livewire)\\\\/', $ref['name']) === 1) {
                    $names[$ref['name']] = true;
                }
            }

            if ($names !== []) {
                $found[$path] = count($names);
            }
        }

        $pinned = array_map(static fn (array $entry): int => $entry[0], self::FRAMEWORK_OUTSIDE_ADAPTERS);
        ksort($pinned);
        ksort($found);

        $this->assertSame($pinned, $found, 'a package file outside Persistence/, Providers/, Seeders/, Jobs/, Database/ and Laravel* uses Illuminate, Filament, Livewire or a Laravel helper (or no longer does). Keep it behind a contract the adapter implements, or pin it in FRAMEWORK_OUTSIDE_ADAPTERS with its reason');
    }

    public function test_every_pinned_framework_file_has_a_reason_and_exists(): void
    {
        foreach (self::FRAMEWORK_OUTSIDE_ADAPTERS as $file => [$count, $reason]) {
            $this->assertGreaterThan(0, $count, $file);
            $this->assertGreaterThan(20, strlen($reason), $file.' needs a one-line reason');
            $this->assertArrayHasKey($file, $this->sources(), 'a pinned file that no longer exists: remove its entry');
        }
    }

    // ---- the scanner itself -------------------------------------------------------------------------------------------------------------

    public function test_the_scanner_reads_references_and_ignores_comments_and_plain_strings(): void
    {
        $sample = <<<'PHP'
            <?php
            namespace EasyCo\Order;

            use App\Models\User;
            use EasyCo\Pricing\Money;
            use EasyCo\Pricing\{Currency, DefaultCurrency as Default};
            use Illuminate\Support\Facades;
            use Illuminate\Support\Str as Text;
            use function strlen;

            // use App\Hidden\FromComment;
            /** @see \Illuminate\Support\Facades\Cache in a docblock */
            class Sample
            {
                public function a(): void
                {
                    $x = '\Filament\Pages\Page is only said in a message';
                    $y = 'App\\Models\\Account';
                    $z = 'EasyCo\\Shipping\\Carrier\\HttpCall';
                    Facades\DB::table('x');
                    \Livewire\Component::class;
                    $w = new \App\Mail\Thing();
                    $h = app('x') . config('y') . trans('z') . now();
                    $this->app('not a helper');
                    Foo::config('not a helper');
                    $plain = 'just text';
                    $name = 'not\a\class name';
                }

                public function config(): void {}
            }
            PHP;

        $names = array_map(static fn (array $r): string => $r['kind'].' '.$r['name'], PackageSourceScanner::references($sample));
        sort($names);

        $this->assertSame([
            'helper helper:app',
            'helper helper:config',
            'helper helper:now',
            'helper helper:trans',
            'name App\\Mail\\Thing',
            'name Illuminate\\Support\\Facades\\DB',
            'name Livewire\\Component',
            'string App\\Models\\Account',
            'string EasyCo\\Shipping\\Carrier\\HttpCall',
            'use App\\Models\\User',
            'use EasyCo\\Pricing\\Currency',
            'use EasyCo\\Pricing\\DefaultCurrency',
            'use EasyCo\\Pricing\\Money',
            'use Illuminate\\Support\\Facades',
            'use Illuminate\\Support\\Str',
        ], $names);
    }

    public function test_the_adapter_folders_and_laravel_files_are_where_the_framework_may_be_used(): void
    {
        foreach (['Persistence/Eloquent/OrderModel.php', 'Providers/OrderServiceProvider.php', 'Seeders/RoleSeeder.php', 'Jobs/ProcessMediaAssetJob.php', 'Database/Foo.php', 'Image/LaravelMediaImageProcessor.php',
            'Storage/LaravelMediaStorageAdapter.php', 'Deep/Persistence/X.php'] as $path) {
            $this->assertTrue($this->isAdapterPath($path), $path);
        }

        foreach (['Security/SignedLink.php', 'Order.php', 'Contracts/PasswordHasher.php', 'Image/MetadataStripper.php', 'Persistent/X.php', 'Providerss/X.php', 'NotLaravel.php'] as $path) {
            $this->assertFalse($this->isAdapterPath($path), $path);
        }
    }

    public function test_the_package_names_are_derived_from_composer(): void
    {
        $namespaces = $this->namespaces();

        $this->assertSame('Order', $namespaces['Order']);
        $this->assertSame('CourierBoxNow', $namespaces['CourierBoxNow']);
        $this->assertCount(count(glob(dirname(__DIR__, 3).'/packages/EasyCo/*/composer.json')), $namespaces);
    }

    // ---- helpers -------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, string> path relative to the root => source, of every PHP file of every package's src/ */
    private function sources(): array
    {
        return self::$sources ??= PackageSourceScanner::sources(dirname(__DIR__, 3), ['packages/EasyCo/*/src']);
    }

    /** @return array<string, array<string, mixed>> package folder => its composer.json */
    private function composerFiles(): array
    {
        $files = [];

        foreach (glob(dirname(__DIR__, 3).'/packages/EasyCo/*/composer.json') ?: [] as $file) {
            $files[basename(dirname($file))] = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        }

        ksort($files);

        return $files;
    }

    /** @return array<string, string> package folder => the namespace segment of its psr-4 `EasyCo\<Segment>\` */
    private function namespaces(): array
    {
        $namespaces = [];

        foreach ($this->composerFiles() as $dir => $composer) {
            foreach (array_keys($composer['autoload']['psr-4'] ?? []) as $prefix) {
                if (preg_match('/^EasyCo\\\\([A-Za-z]+)\\\\$/', $prefix, $m) === 1) {
                    $namespaces[$dir] = $m[1];
                }
            }
        }

        return $namespaces;
    }

    private function packageOf(string $path): string
    {
        return explode('/', $path)[2];
    }

    /** @param string $path relative to the package's src/ */
    private function isAdapterPath(string $path): bool
    {
        foreach (explode('/', dirname($path)) as $segment) {
            if (in_array($segment, self::FRAMEWORK_FOLDERS, true)) {
                return true;
            }
        }

        return str_starts_with(basename($path), 'Laravel');
    }
}
