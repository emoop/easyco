<?php

namespace Tests\Support\Shipping;

use Closure;
use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\PickupPointBatch;
use EasyCo\Shipping\Contracts\PickupPointCatalogue;

final class FakePickupProvider implements PickupPointCatalogue
{
    /** @param Closure(string): array<int, mixed> $answer the points for a country */
    public function __construct(private readonly Closure $answer) {}

    public function allPoints(CourierCredentials $credentials, string $countryCode): PickupPointBatch
    {
        return new PickupPointBatch(($this->answer)($countryCode));
    }

    public function settlements(CourierCredentials $credentials, string $countryCode): array
    {
        return [];
    }
}
