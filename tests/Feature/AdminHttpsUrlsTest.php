<?php

namespace Tests\Feature;

use App\Http\UrlScheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Behind a TLS-terminating proxy the request reaches PHP as plain http and the proxy headers are not believed (a wildcard TRUSTED_PROXIES is never accepted),
 * so the admin generated `http://` stylesheets and a `http://` Livewire script, which the browser blocks as mixed content. One rule (App\Http\UrlScheme, called
 * by AppServiceProvider::boot): an `https://` APP_URL means https for every generated URL. The app is built with APP_URL in the ENVIRONMENT, as a server has it.
 */
class AdminHttpsUrlsTest extends TestCase
{
    use RefreshDatabase;

    /** What PHP sees behind the proxy: a plain http request for the host, while APP_URL (the public address) is https and no proxy header is trusted. */
    private const PROXIED = 'http://shop.example';

    private ?string $originalAppUrl = null;

    private function bootWithAppUrl(string $url): void
    {
        $this->originalAppUrl = $_SERVER['APP_URL'] ?? $_ENV['APP_URL'] ?? (getenv('APP_URL') === false ? null : getenv('APP_URL'));

        foreach ([&$_SERVER, &$_ENV] as &$bag) {
            $bag['APP_URL'] = $url;
        }

        unset($bag);
        putenv('APP_URL='.$url);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->originalAppUrl !== null) {
            $_SERVER['APP_URL'] = $_ENV['APP_URL'] = $this->originalAppUrl;
            putenv('APP_URL='.$this->originalAppUrl);
        }
    }

    /** @return list<string> every URL a script, link or image tag of the page loads */
    private function loadedUrls(string $html): array
    {
        preg_match_all('/<(?:script|link|img)\b[^>]*?\b(?:src|href)=["\']([^"\']+)["\']/i', $html, $m);

        return $m[1];
    }

    /** @return list<string> the loaded URLs that are plain http */
    private function insecure(string $html): array
    {
        return array_values(array_filter($this->loadedUrls($html), static fn (string $url): bool => str_starts_with(strtolower($url), 'http://')));
    }

    public function test_the_admin_login_page_loads_nothing_over_http_and_the_livewire_script_is_https(): void
    {
        $this->bootWithAppUrl('https://shop.example');
        $this->refreshApplication();

        $html = $this->get(self::PROXIED.'/admin/login')->assertOk()->getContent();

        $this->assertSame([], $this->insecure($html), 'no http:// script, stylesheet or image on the admin login page');
        $livewire = array_values(array_filter($this->loadedUrls($html), static fn (string $url): bool => str_contains($url, 'livewire')));
        $this->assertNotSame([], $livewire, 'the page loads Livewire');
        $this->assertStringStartsWith('https://', $livewire[0]);
    }

    public function test_a_filament_page_for_a_signed_in_administrator_loads_nothing_over_http(): void
    {
        $this->bootWithAppUrl('https://shop.example');
        $this->refreshApplication();
        $staff = $this->actingAsAdministrator();
        $this->actingAs(\App\Filament\StaffPanelUser::findOrFail($staff->getKey()), 'staff');
        session()->forget('password_hash_staff');

        $html = $this->get(self::PROXIED.parse_url(\App\Filament\Pages\NeedsAttention::getUrl(), PHP_URL_PATH))->assertOk()->getContent();

        $this->assertSame([], $this->insecure($html));
        $this->assertStringContainsString('https://shop.example/css/admin/product-media-gallery.css', $html, 'the admin stylesheets are generated with the https origin');
        $this->assertStringContainsString('https://shop.example/css/admin/order-view.css', $html);
        $this->assertStringContainsString('https://shop.example/css/admin/measurement-grid.css', $html);
    }

    public function test_the_storefront_generates_no_http_url_either(): void
    {
        $this->bootWithAppUrl('https://shop.example');
        $this->refreshApplication();

        $this->assertSame([], $this->insecure($this->get(self::PROXIED.'/')->assertOk()->getContent()));
    }

    public function test_an_http_app_url_is_left_alone(): void
    {
        $this->bootWithAppUrl('http://localhost:8000');
        $this->refreshApplication();

        $html = $this->get('/admin/login')->assertOk()->getContent();

        $this->assertNotSame([], $this->insecure($html), 'a laptop on http keeps http: the rule only follows an https APP_URL');
    }

    public function test_the_rule_reads_the_app_url_and_names_no_host(): void
    {
        $url = $this->createMock(\Illuminate\Routing\UrlGenerator::class);
        $url->expects($this->exactly(2))->method('forceScheme')->with('https');

        $this->assertTrue(UrlScheme::forceFromAppUrl($url, 'https://any.domain.test'));
        $this->assertTrue(UrlScheme::forceFromAppUrl($url, '  HTTPS://Other.example/path '));
        $this->assertFalse(UrlScheme::forceFromAppUrl($url, 'http://localhost'));
        $this->assertFalse(UrlScheme::forceFromAppUrl($url, null));
        $this->assertFalse(UrlScheme::forceFromAppUrl($url, ''));
        $this->assertFalse(UrlScheme::forceFromAppUrl($url, 'httpsfoo://x'));
    }
}
