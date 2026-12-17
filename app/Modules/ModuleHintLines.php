<?php

namespace App\Modules;

use App\Couriers\CourierDirectory;
use App\Filament\Pages\Settings\ModulesSettings;
use EasyCo\Modules\ModulePoints;
use Illuminate\Support\HtmlString;

/**
 * X6 (paid-modules-design.md §8.6): the one plain line the ADMIN shows where a feature exists only in a module. Exactly two places ask for it (the «Куриери» page,
 * the tracking-number field of an order), each for a courier that has no one-click waybill. It answers null, so nothing is drawn, when:
 *
 *  - the merchant switched the hints off («Скрий подсказките за модули», ModuleHints), or
 *  - the feature is there: the courier has a gateway (a module provided it), or a module declared an assembler for it.
 *
 * Plain translated strings: no network, no module code, no link beyond the one to the «Модули» page, never a banner, a notification or anything on the storefront.
 */
final class ModuleHintLines
{
    /** The couriers whose one-click waybill is sold as a module. A courier that is not here never gets the line. */
    public const WAYBILL_COURIERS = [CourierDirectory::ECONT, CourierDirectory::SPEEDY];

    public function __construct(
        private readonly ModuleHints $hints,
        private readonly CourierDirectory $couriers,
        private readonly ModulePoints $points,
    ) {}

    /** The line for a courier's one-click waybill, or null when it must not be shown. */
    public function oneClickWaybill(?string $courierCode): ?string
    {
        if ($courierCode === null || ! in_array($courierCode, self::WAYBILL_COURIERS, true) || $this->hints->hidden()) {
            return null;
        }

        if ($this->couriers->hasGateway($courierCode) || $this->points->isProvided(ModulePoints::ASSEMBLER, $courierCode)) {
            return null;
        }

        return (string) __('couriers.module_hint.waybill');
    }

    /** The same line with the link to the «Модули» page (the order page's version); HTML-safe. */
    public function oneClickWaybillWithLink(?string $courierCode): ?HtmlString
    {
        $line = $this->oneClickWaybill($courierCode);

        if ($line === null) {
            return null;
        }

        return new HtmlString('<span data-module-hint="waybill">'.e($line).' · <a href="'.e(ModulesSettings::getUrl()).'" class="underline">'.e((string) __('couriers.module_hint.link')).'</a></span>');
    }
}
