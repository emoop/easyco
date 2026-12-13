<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\CartMergeServiceProvider::class,
    App\Providers\CatalogSkuGeneratorServiceProvider::class,
    App\Providers\CatalogSlugGeneratorServiceProvider::class,
    App\Providers\Filament\AdminPanelProvider::class,
    App\Providers\MailTransportsServiceProvider::class,
    App\Providers\MediaControllerServiceProvider::class,
    App\Providers\ProductConditionsServiceProvider::class,
    App\Providers\SandboxServiceProvider::class,
    App\Providers\SiteSettingsServiceProvider::class,
];
