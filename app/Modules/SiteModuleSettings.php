<?php

namespace App\Modules;

use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Modules\ModuleSettings;

/** The on/off switch of an installed module: site setting `modules.<code>.enabled` ('1' / '0'); nothing stored = ON (the default after install). */
final class SiteModuleSettings implements ModuleSettings
{
    public function __construct(private readonly SiteSettingsRepository $settings) {}

    public static function key(string $code): string
    {
        return 'modules.'.$code.'.enabled';
    }

    public function isEnabled(string $code): bool
    {
        return $this->settings->get(self::key($code)) !== '0';
    }

    public function setEnabled(string $code, bool $enabled): void
    {
        $this->settings->set(self::key($code), $enabled ? '1' : '0');
    }
}
