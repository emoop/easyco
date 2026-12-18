<?php

namespace Tests\Feature\Security;

use App\Http\TrustedProxyList;
use App\Http\UrlScheme;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\TestCase;

/**
 * SEC-5e: every absolute URL the application writes takes its scheme and host from APP_URL (App\Http\UrlScheme::pinRootFromAppUrl), and the
 * X-Forwarded-Host header is not read at all (bootstrap/app.php honours For, Port and Proto from a trusted proxy, not Host). Page cache keys
 * are the proxy's side: docker/varnish/tests/forwarded_host.vtc drops the header before the cache and proves the key does not move.
 */
class ForwardedHostTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SymfonyRequest::setTrustedProxies([], SymfonyRequest::HEADER_X_FORWARDED_FOR);
        config(['trustedproxy.proxies' => TrustedProxyList::parse('10.0.0.0/8,172.16.0.0/12'), 'easyco.noindex' => false]);

        Route::get('/_test/urls', fn (Request $request) => response()->json([
            'url' => url('/somewhere'),
            'route' => route('seo.sitemap'),
            'signed' => URL::temporarySignedRoute('seo.sitemap', now()->addMinutes(5)),
            'asset' => asset('x.css'),
            'host' => $request->getHost(),
        ]));
        Route::get('/_test/redirect', fn () => redirect()->route('seo.sitemap'));
    }

    protected function tearDown(): void
    {
        SymfonyRequest::setTrustedProxies([], SymfonyRequest::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    /** a request from the trusted proxy's network, naming another host in the forwarded header */
    private function throughTheProxy(string $uri)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.9'])
            ->withHeaders(['X-Forwarded-Host' => 'other.test', 'X-Forwarded-For' => '198.51.100.7', 'X-Forwarded-Proto' => 'https'])
            ->get($uri);
    }

    public function test_every_generated_absolute_url_uses_the_app_url_whatever_the_forwarded_host_says(): void
    {
        $base = rtrim((string) config('app.url'), '/');

        $json = $this->throughTheProxy('/_test/urls')->assertOk()->json();

        $this->assertSame($base.'/somewhere', $json['url']);
        $this->assertStringStartsWith($base.'/sitemap.xml', $json['route']);
        $this->assertStringStartsWith($base.'/sitemap.xml?', $json['signed']);
        $this->assertStringStartsWith($base.'/x.css', $json['asset']);
        $this->assertNotSame('other.test', $json['host'], 'the header is not read as the host');

        foreach (['url', 'route', 'signed', 'asset'] as $key) {
            $this->assertStringNotContainsString('other.test', $json[$key]);
        }
    }

    public function test_a_redirect_and_the_robots_sitemap_line_point_at_the_app_url(): void
    {
        $base = rtrim((string) config('app.url'), '/');

        $this->assertStringStartsWith($base.'/', (string) $this->throughTheProxy('/_test/redirect')->assertRedirect()->headers->get('Location'));

        $robots = $this->throughTheProxy('/robots.txt')->assertOk()->getContent();
        $this->assertStringContainsString("Sitemap: {$base}/sitemap.xml", $robots);
        $this->assertStringNotContainsString('other.test', $robots);
    }

    public function test_the_for_and_proto_headers_of_a_trusted_proxy_are_still_honoured(): void
    {
        Route::get('/_test/whoami', fn (Request $r) => response()->json(['ip' => $r->ip(), 'secure' => $r->isSecure()]));

        $this->throughTheProxy('/_test/whoami')->assertJson(['ip' => '198.51.100.7', 'secure' => true]);
    }

    public function test_the_root_is_pinned_only_from_a_usable_app_url(): void
    {
        $generator = new UrlGenerator(app('router')->getRoutes(), Request::create('http://request.test/x'));

        $this->assertFalse(UrlScheme::pinRootFromAppUrl($generator, null));
        $this->assertFalse(UrlScheme::pinRootFromAppUrl($generator, ''));
        $this->assertFalse(UrlScheme::pinRootFromAppUrl($generator, 'not a url'));
        $this->assertFalse(UrlScheme::pinRootFromAppUrl($generator, 'ftp://files.test'));
        $this->assertSame('http://request.test/y', $generator->to('/y'), 'nothing was pinned');

        $this->assertTrue(UrlScheme::pinRootFromAppUrl($generator, ' https://shop.test/ '));
        $this->assertSame('https://shop.test/y', $generator->to('/y'));
    }

    public function test_the_varnish_template_drops_the_header_before_anything_is_looked_up(): void
    {
        $vcl = (string) file_get_contents(base_path('docker/varnish/rules.vcl.tpl'));

        $drop = strpos($vcl, 'unset req.http.X-Forwarded-Host;');
        $this->assertNotFalse($drop, 'the template unsets X-Forwarded-Host');

        $firstReturn = strpos($vcl, 'return (', (int) strpos($vcl, 'sub vcl_recv'));
        $this->assertNotFalse($firstReturn);
        $this->assertLessThan($firstReturn, $drop, 'the header is dropped before the first return of vcl_recv');
        $this->assertFileExists(base_path('docker/varnish/tests/forwarded_host.vtc'));
    }
}
