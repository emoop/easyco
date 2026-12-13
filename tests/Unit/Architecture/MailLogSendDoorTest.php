<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * MAIL-1.1 (validation-architecture.md §3.2, «may a mail_log row be sent from the log»): the only job that sends from the log is SendMailJob, and only
 * MailDispatcher creates it, right after it wrote the row of an order confirmation. A «resend» added elsewhere fails here: it must ask
 * MailTemplates::canBeSentFromLog() first, because the row of an account mail has no content.
 */
class MailLogSendDoorTest extends TestCase
{
    public function test_only_the_dispatcher_creates_the_job_that_sends_from_the_log(): void
    {
        $found = [];

        foreach ([base_path('app'), ...glob(base_path('packages/EasyCo/*/src'))] as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php' && preg_match('/new SendMailJob\(|SendMailJob::dispatch/', (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
                }
            }
        }

        $this->assertSame(['app/Mail/MailDispatcher.php'], $found);
    }
}
