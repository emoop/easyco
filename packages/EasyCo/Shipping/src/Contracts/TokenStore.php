<?php

namespace EasyCo\Shipping\Contracts;

/**
 * Where an adapter keeps a courier's short-lived access token between requests (courier-integration-design.md §15.8). Adapter-neutral:
 * the application implements it and MUST keep the token encrypted at rest (the cache store is the database). The key is already a
 * hash (of the client id and the environment); a token is never logged, never in a snapshot and never in a queue payload.
 */
interface TokenStore
{
    public function get(string $key): ?string;

    public function put(string $key, string $token, int $ttlSeconds): void;

    public function forget(string $key): void;
}
