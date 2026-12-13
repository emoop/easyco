<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * MAIL-1 (validation-architecture.md §3.2, «can this mail setup send?»): the doors to a mail provider and to the mail settings are pinned.
 *  - a provider's API host is named only by its transport;
 *  - an HTTP client for a provider is built only by MailHttpClient, which tests replace;
 *  - a provider is registered with Mail::extend only by MailTransportsServiceProvider;
 *  - the transports' own check is called only through MailSetupCheck (and its verifier).
 */
class MailProviderDoorTest extends TestCase
{
    /** @return array<string, string> relative path => source, of every PHP file of app/ and the packages */
    private function sources(): array
    {
        static $sources = null;

        if ($sources !== null) {
            return $sources;
        }

        $sources = [];

        foreach ([base_path('app'), ...glob(base_path('packages/EasyCo/*/src'))] as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $sources[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return $sources;
    }

    /** @return list<string> */
    private function filesMatching(string $pattern): array
    {
        $found = array_keys(array_filter($this->sources(), static fn (string $source): bool => preg_match($pattern, $source) === 1));
        sort($found);

        return $found;
    }

    public function test_a_providers_api_host_is_named_only_by_its_transport(): void
    {
        $this->assertSame(['app/Mail/Transports/BrevoTransport.php'], $this->filesMatching('/api\.brevo\.com/'));
        $this->assertSame(['app/Mail/Transports/MailerSendTransport.php'], $this->filesMatching('/api\.mailersend\.com/'));
    }

    public function test_the_provider_doors_are_the_pinned_ones(): void
    {
        $this->assertSame(['app/Mail/Transports/MailHttpClient.php'], $this->filesMatching('/HttpClient::create\(/'), 'a mail provider is reached through MailHttpClient');
        $this->assertSame(['app/Providers/MailTransportsServiceProvider.php'], $this->filesMatching('/(Mail::extend\([^)]|\$mail->extend\()/'));
        $this->assertSame(['app/Mail/Check/TransportMailVerifier.php'], $this->filesMatching('/\$transport->verify\(/'), 'the check runs through MailSetupCheck');
        $this->assertSame(['app/Mail/Check/MailSetupCheck.php'], $this->filesMatching('/\$this->verifier->verify\(\$transport/'));
    }
}
