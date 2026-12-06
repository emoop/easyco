<?php

namespace App\Modules;

use App\Settings\Contracts\SiteSettingsRepository;

/** «Скрий подсказките за модули»: the site setting `modules.hints.hidden` ('1' = hidden), off by default. Written on the «Модули» page; the hint lines themselves (MOD-4) read it here. */
final class ModuleHints
{
    public const KEY = 'modules.hints.hidden';

    public function __construct(private readonly SiteSettingsRepository $settings) {}

    public function hidden(): bool
    {
        return $this->settings->get(self::KEY) === '1';
    }

    public function setHidden(bool $hidden): void
    {
        $this->settings->set(self::KEY, $hidden ? '1' : '0');
    }
}
