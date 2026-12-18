<?php

namespace App\Media\Usage;

use EasyCo\Extensibility\Hook;
use EasyCo\Media\Persistence\Eloquent\MediaAssetModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Every place that can hold a picture, asked together (media-library-design.md §3, ML-D2): the built-in providers plus whatever an extension adds through the `media.usages` FILTER hook
 * `(list<MediaUsageProvider> $providers): list<MediaUsageProvider>`. Something in the list that is not a provider is skipped and logged ONCE per process, never a failure. The hook is applied
 * once per registry instance (the container keeps one per request).
 */
final class MediaUsageRegistry
{
    public const HOOK = 'media.usages';

    /** @var list<MediaUsageProvider>|null */
    private ?array $providers = null;

    /** @var list<class-string<MediaUsageProvider>>|null the classes of the built-in providers (SEC-5f: a provider of any other class came from the hook) */
    private ?array $builtInClasses = null;

    /** @var array<string, true> */
    private static array $logged = [];

    /**
     * The providers this application ships, before the hook ran. One new instance per call; the list is the ONE place the built-in providers are named.
     *
     * @return list<MediaUsageProvider>
     */
    public function builtInProviders(): array
    {
        // the two providers that look into HTML blocks share ONE read of the blocks
        $blocks = new HtmlBlockRows;

        return [new ProductPhotos, new VariationPhotos, new BrandLogo, new CategoryPictures, new AttributeValuePictures, new SeasonPictures, new CollectionPictures, new HtmlBlockPictures($blocks), new HtmlBlockBody($blocks), new HtmlBlockBackgrounds($blocks), new HtmlBlockCards($blocks), new DesignZones, new SiteIconUsage, new SiteLogoUsage];
    }

    /** @return list<MediaUsageProvider> */
    public function providers(): array
    {
        if ($this->providers !== null) {
            return $this->providers;
        }

        $builtIn = $this->builtInProviders();
        $this->builtInClasses = array_map(static fn (MediaUsageProvider $provider): string => $provider::class, $builtIn);
        $filtered = Hook::apply(self::HOOK, $builtIn);
        $valid = [];

        foreach (is_array($filtered) ? $filtered : [] as $provider) {
            if ($provider instanceof MediaUsageProvider) {
                $valid[] = $provider;

                continue;
            }

            $what = is_object($provider) ? $provider::class : get_debug_type($provider);
            if (! isset(self::$logged[$what])) {
                self::$logged[$what] = true;
                Log::warning('media.usages: a registered provider is not a MediaUsageProvider and was skipped', ['got' => $what]);
            }
        }

        return $this->providers = $valid;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int> id => total uses over all providers (only the used ids); ONE query (or JSON read) per provider
     */
    public function counts(array $ids): array
    {
        $total = [];

        foreach ($this->providers() as $provider) {
            foreach ($provider->counts($ids) as $id => $n) {
                $total[(int) $id] = ($total[(int) $id] ?? 0) + (int) $n;
            }
        }

        return $total;
    }

    /** @return list<MediaUsage> */
    public function usagesOf(int $id): array
    {
        $usages = [];

        foreach ($this->providers() as $provider) {
            array_push($usages, ...$provider->usagesOf($id));
        }

        return $usages;
    }

    /**
     * SEC-5f: every use of one picture with where it came from: `builtIn` is true only for a provider of exactly one of this application's own classes. A provider
     * added through the hook is never built-in, whatever `kind` it gives its uses (MediaRights maps those to the content permission).
     *
     * @return list<array{usage: MediaUsage, builtIn: bool}>
     */
    public function usagesWithOrigin(int $id): array
    {
        $found = [];

        foreach ($this->providers() as $provider) {
            $builtIn = in_array($provider::class, $this->builtInClasses ?? [], true);

            foreach ($provider->usagesOf($id) as $usage) {
                $found[] = ['usage' => $usage, 'builtIn' => $builtIn];
            }
        }

        return $found;
    }

    /** Narrows the query to the pictures NO provider uses. */
    public function excludeUsed(Builder $query): void
    {
        foreach ($this->providers() as $provider) {
            $provider->excludeUsed($query);
        }
    }

    /** Narrows the query to the pictures SOME provider uses: the complement of excludeUsed(), so no provider needs a second implementation. */
    public function onlyUsed(Builder $query): void
    {
        $unused = MediaAssetModel::query()->select('catalog_media.id');
        $this->excludeUsed($unused);

        $query->whereNotIn('catalog_media.id', $unused->toBase());
    }
}
