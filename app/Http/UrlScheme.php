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
 * No host is named here: the rule reads APP_URL, so a server with another domain needs nothing changed. An http APP_URL (a laptop, a test) never forces https here; the pin below keeps its URLs http.
 *
 * THE HOST IS PINNED THE SAME WAY (SEC-5e): every absolute URL the application writes (the canonical and og links, the sitemap, the links in a mail, a signed
 * link) takes its scheme AND host from APP_URL, never from the request. `X-Forwarded-Host` is not among the headers a proxy is believed for (bootstrap/app.php),
 * and the Host header does not name the site either: with the root pinned, a request that arrives under another host name still produces APP_URL's addresses.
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

    /**
     * Pins the root of every generated URL to APP_URL (scheme, host, port and any path prefix). A missing or unreadable APP_URL pins nothing.
     *
     * @return bool whether the root was pinned
     */
    public static function pinRootFromAppUrl(UrlGenerator $url, ?string $appUrl): bool
    {
        $root = is_string($appUrl) ? rtrim(trim($appUrl), '/') : '';
        $parts = $root === '' ? false : parse_url($root);

        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return false;
        }

        // The root alone would still take its scheme from the request (a proxy's X-Forwarded-Proto says https for an http APP_URL): the scheme is APP_URL's too.
        $url->forceScheme(strtolower((string) $parts['scheme']));
        $url->forceRootUrl($root);

        return true;
    }
}
