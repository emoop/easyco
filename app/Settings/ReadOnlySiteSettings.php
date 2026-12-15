<?php

namespace App\Settings;

use App\Settings\Contracts\SiteSettingsReader;
use App\Settings\Contracts\SiteSettingsRepository;

/** SiteSettingsReader over the repository: reading only. It is a wrapper, not a subclass, so nothing that can write is reachable from it (SEC-5d). */
final class ReadOnlySiteSettings implements SiteSettingsReader
{
    public function __construct(private readonly SiteSettingsRepository $settings) {}

    public function get(string $key): ?string
    {
        return $this->settings->get($key);
    }

    public function getMany(array $keys): array
    {
        return $this->settings->getMany($keys);
    }
}
