<?php

namespace EasyCo\Shipping\Contracts;

/** A small cache for NON-SECRET courier reads (e.g. BOX NOW's list of warehouses, 1 h). Never for a token: that is TokenStore. */
interface CourierCache
{
    public function get(string $key): ?string;

    public function put(string $key, string $value, int $ttlSeconds): void;
}
