<?php

namespace EasyCo\Modules;

/** Host normalisation and matching for licence domains. */
final class LicenceHost
{
    /** The host of a URL (or a bare host): lower case, no port, no trailing dot, no brackets, no leading «www.». '' when there is none. */
    public static function of(string $urlOrHost): string
    {
        $text = trim($urlOrHost);
        $host = str_contains($text, '://') ? (string) parse_url($text, PHP_URL_HOST) : $text;

        return self::normalise($host);
    }

    public static function normalise(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[')) {
            $host = (string) strstr(substr($host, 1), ']', true);
        } elseif (substr_count($host, ':') === 1) {
            $host = (string) strstr($host, ':', true);
        }
        $host = rtrim($host, '.');

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** Whether $host (normalised) is one of $domains: exact, or «*.example.bg» for any subdomain of example.bg (never example.bg itself). */
    public static function matches(string $host, array $domains): bool
    {
        if ($host === '') {
            return false;
        }

        foreach ($domains as $domain) {
            $domain = self::normalise((string) $domain);

            if (str_starts_with($domain, '*.')) {
                $base = substr($domain, 2);
                if ($base !== '' && str_ends_with($host, '.'.$base) && strlen($host) > strlen($base) + 1) {
                    return true;
                }
            } elseif ($domain === $host) {
                return true;
            }
        }

        return false;
    }

    /** A host that is not a public domain: localhost, loopback addresses and the reserved *.test, *.localhost, *.local. */
    public static function isNonPublic(string $host): bool
    {
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        foreach (['.test', '.localhost', '.local'] as $suffix) {
            if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
                return true;
            }
        }

        return false;
    }
}
