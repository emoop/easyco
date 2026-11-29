<?php

namespace App\Http;

use Illuminate\Routing\UrlGenerator;

/**
 * ONE RULE for the scheme of every URL the application generates: when APP_URL starts with `https://`, every generated URL is https, whatever the
 * request looked like. Behind a TLS-terminating proxy (Traefik on Coolify) the request reaches PHP as plain http; the forwarded `X-Forwarded-Proto`
 * is believed only from a TRUSTED proxy (config/trustedproxy.php: a wildcard is never accepted), so without this rule `asset()` and `url()` (the admin's
 * three stylesheets, Livewire's script) came out as `http://` and the browser blocked them as mixed content. `ASSET_URL` does not help: config/app.php
 * does not read it. The storefront never showed it because it links its own files with relative URLs.
 *
 * No host is named here: the rule reads APP_URL, so a server with another domain needs nothing changed. An http APP_URL (a laptop, a test) is untouched.
 */
final class UrlScheme
{
    /** @return bool whether https was forced */
    public static function forceFromAppUrl(UrlGenerator $url, ?string $appUrl): bool
    {
        if (! is_string($appUrl) || ! str_starts_with(strtolower(trim($appUrl)), 'https://')) {
            return false;
        }

        $url->forceScheme('https');

        return true;
    }
}
