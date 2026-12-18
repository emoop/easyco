# Skeleton module

The smallest EasyCo module that is complete: a manifest, a service provider, one panel written on the styling kit, texts in bg and en, one test class and a changelog. Copy it, rename it, grow it. The step-by-step guide is [`packages/EasyCo/documents/module-guide.md`](../../packages/EasyCo/documents/module-guide.md); the reference is [`module-api.md`](../../packages/EasyCo/documents/module-api.md).

**It is an example, not a package of the core.** The core's `composer.json` does not list it, its autoloader does not know it, `php artisan` does not find it and the Docker image does not contain it. It does nothing in a shop even when installed: its panel is for the courier code `example`, which no courier has.

## What is in it

| File | What it shows |
|---|---|
| `composer.json` | `"type": "easyco-module"`, `extra.easyco-module.code` and `.manifest`, a PSR-4 path for the manifest |
| `src/Manifest.php` | the ten answers of `ModuleManifest`; `requiresModuleApi()` is the lowest range that has what the module uses |
| `src/SkeletonServiceProvider.php` | one extension point: a panel (its view name, its default values, the declaration `ModulePoints::provide`) |
| `resources/views/panel.blade.php` | a panel on the `ec-*` kit: a field with a tip, a group of options, an information box |
| `resources/lang/{bg,en}/messages.php` | the module's own words, namespace `skeleton` |
| `tests/` | one test class and a bootstrap that uses the core's `vendor/` |
| `CHANGELOG.md` | its first heading is the version of `Manifest::VERSION` |

## Try it

From the core's folder (the core's `vendor/` is installed):

```
php artisan easyco:check-module examples/module-skeleton
php vendor/bin/phpunit -c examples/module-skeleton/phpunit.xml
```

Once the folder is a repository of its own, outside the core, point the tests at the core with `EASYCO_CORE=/path/to/core`.

## Make your own

1. Copy the folder out of the core: `cp -r examples/module-skeleton ../my-module`.
2. Rename, everywhere: the package name (`example/skeleton-module`), the module code (`skeleton`: in `composer.json`, `Manifest::CODE`, the view and lang namespace in the provider and the view), the namespace (`Example\Skeleton`, in `composer.json` and every file) and the courier code in `SkeletonServiceProvider::COURIER`.
3. Run the two commands above again. Both must pass before you change anything else.
4. Read `module-guide.md` §3 for the point you want and replace the panel.

## What it does not do

It has no assembler, no gateway, no tables, no pages and no licensed feature, on purpose. The guide says where each of them goes and which rules the core applies to what they hand back.
