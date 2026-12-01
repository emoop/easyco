<?php

namespace EasyCo\CourierBoxNow;

/** One entry of `GET /api/v1/origins` (a warehouse or an any-APM origin): only what the settings page needs. The sender contact is the shop's own, from settings. */
final class BoxNowOrigin
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $addressLine = null,
        public readonly ?string $locationType = null,
    ) {}
}
