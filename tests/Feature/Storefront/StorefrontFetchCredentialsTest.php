<?php

namespace Tests\Feature\Storefront;

use PHPUnit\Framework\TestCase;

/**
 * CARD-fix-1: a storefront fetch never uses credentials 'omit'. A site behind HTTP basic auth (a staging server: EASYCO_BASIC_AUTH_*) answers 401 to a request without the
 * Authorization header, and 'omit' is the mode that drops it: the page loaded, the card sizes never came. Static guards (there is no JavaScript test runner in this project).
 */
class StorefrontFetchCredentialsTest extends TestCase
{
    /** @return array<string, string> path => source of every storefront script and the sandbox page that calls the API */
    private function sources(): array
    {
        $root = dirname(__DIR__, 3);
        $files = array_merge(glob($root.'/resources/js/storefront*.js') ?: [], [$root.'/resources/views/sandbox/partials/api.blade.php']);
        $out = [];

        foreach ($files as $file) {
            $out[substr($file, strlen($root) + 1)] = (string) file_get_contents($file);
        }

        return $out;
    }

    public function test_no_storefront_fetch_omits_credentials(): void
    {
        foreach ($this->sources() as $path => $source) {
            $this->assertDoesNotMatchRegularExpression('/credentials\s*:\s*[\'"](omit|include)[\'"]/', $source, $path);
        }
    }

    public function test_every_fetch_names_same_origin_credentials(): void
    {
        $seen = 0;

        foreach ($this->sources() as $path => $source) {
            $code = (string) preg_replace('#^\s*//[^\n]*$#m', '', $source);

            // each `fetch(` call and the options object that follows it, up to the closing of the call (the scripts keep the options in the call itself)
            preg_match_all('/\bfetch\(([^;]*?)\)\s*(?:;|\.then|\n\s*\.then)/s', $code, $calls);

            foreach ($calls[1] as $args) {
                $seen++;
                $this->assertStringContainsString("credentials: 'same-origin'", $args, $path.': '.substr($args, 0, 80));
            }
        }

        $this->assertGreaterThanOrEqual(3, $seen, 'the card sizes, the CSRF cookie and the API helper were found');
    }

    public function test_the_card_sizes_fetch_is_the_one_that_was_omitting(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3).'/resources/js/storefront.js');

        $this->assertMatchesRegularExpression("#fetch\('/storefront/card-sizes\?ids=' \+ ids\.join\(','\), [^;]{0,120}credentials: 'same-origin'#", $script);
    }
}
