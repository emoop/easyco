<?php

namespace Tests\Feature\Media;

use App\Media\MediaRights;
use App\Media\Usage\MediaUsageRegistry;
use EasyCo\Extensibility\HookRegistry;
use EasyCo\Staff\Enums\Permission;
use ReflectionClass;
use Tests\TestCase;

/**
 * SEC-5f, the map of MediaRights::USAGE_PERMISSIONS (usage kind → permission): a usage kind the registry's built-in providers produce that has no entry fails here, so a new kind of place
 * cannot fall through to «allowed» (MediaRights would give an unmapped kind the content permission at run time, but a new kind is meant to be decided on purpose, in the same change).
 * The kinds are read from the source of each built-in provider (`new MediaUsage('kind', …)`), the scanner has a self-test, and an entry no provider produces fails too.
 */
class MediaRightsMapTest extends TestCase
{
    /**
     * @return list<string> the kinds written as a literal in a provider's source
     */
    public static function kindsIn(string $source): array
    {
        preg_match_all('/new\s+MediaUsage\(\s*[\'"]([a-z0-9_]+)[\'"]/', $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param  list<string>  $kinds
     * @param  array<string, mixed>  $map
     * @return list<string> the kinds that have no entry
     */
    public static function unmapped(array $kinds, array $map): array
    {
        return array_values(array_filter($kinds, static fn (string $kind): bool => ! array_key_exists($kind, $map)));
    }

    /** @return array<string, list<string>> provider class => its kinds */
    private function builtInKinds(): array
    {
        app(HookRegistry::class)->clear(MediaUsageRegistry::HOOK);
        $found = [];

        foreach ((new MediaUsageRegistry)->builtInProviders() as $provider) {
            $found[$provider::class] = self::kindsIn((string) file_get_contents((new ReflectionClass($provider))->getFileName()));
        }

        return $found;
    }

    public function test_every_kind_a_built_in_provider_produces_has_an_entry(): void
    {
        $byProvider = $this->builtInKinds();
        $this->assertGreaterThanOrEqual(14, count($byProvider));

        foreach ($byProvider as $class => $kinds) {
            $this->assertNotSame([], $kinds, "{$class} names no kind as a literal in `new MediaUsage('…')`: MediaRights cannot see what it is");
            $this->assertSame([], self::unmapped($kinds, MediaRights::USAGE_PERMISSIONS), "{$class} produces a usage kind with no entry in MediaRights::USAGE_PERMISSIONS");
        }
    }

    public function test_an_entry_no_provider_produces_is_a_leftover(): void
    {
        $produced = array_unique(array_merge(...array_values($this->builtInKinds())));

        $this->assertSame([], array_values(array_diff(array_keys(MediaRights::USAGE_PERMISSIONS), $produced)), 'an entry of MediaRights::USAGE_PERMISSIONS that no built-in provider produces');
    }

    public function test_the_map_only_names_permissions_a_place_can_be_managed_with(): void
    {
        foreach (MediaRights::USAGE_PERMISSIONS as $kind => $permission) {
            $this->assertInstanceOf(Permission::class, $permission, $kind);
            $this->assertContains($permission, MediaRights::UPLOAD, "{$kind}: the permission of a place is one of the three that may upload");
        }

        $this->assertSame(Permission::CONTENT_MANAGE, MediaRights::MODULE_USAGE);
    }

    public function test_the_decided_kinds_map_as_the_owner_decided(): void
    {
        $expected = [
            Permission::PRODUCT_MANAGE->value => ['product', 'variation'],
            Permission::TAXONOMY_MANAGE->value => ['brand', 'category', 'season', 'collection', 'attribute_value'],
            Permission::CONTENT_MANAGE->value => ['html_block', 'html_block_body', 'html_block_background', 'html_block_card', 'design', 'site_icon', 'site_logo'],
        ];

        $actual = [];

        foreach (MediaRights::USAGE_PERMISSIONS as $kind => $permission) {
            $actual[$permission->value][] = $kind;
        }

        ksort($expected);
        ksort($actual);

        $this->assertSame($expected, $actual);
    }

    // ---- the scanner's own test --------------------------------------------------------------------------------------------------

    public function test_the_scanner_finds_a_new_kind_and_the_check_fails_for_it(): void
    {
        $source = <<<'PHP'
            return [new MediaUsage('brand', 'x'), new MediaUsage( "banner_slot", 'y'), new  MediaUsage('brand', 'z')];
            PHP;

        $kinds = self::kindsIn($source);

        $this->assertSame(['brand', 'banner_slot'], $kinds);
        $this->assertSame(['banner_slot'], self::unmapped($kinds, MediaRights::USAGE_PERMISSIONS), 'a kind with no entry is reported');
        $this->assertSame([], self::kindsIn('return [];'), 'a source with no literal kind finds none (and the provider test above fails for it)');
    }
}
