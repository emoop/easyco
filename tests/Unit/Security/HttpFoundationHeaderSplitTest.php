<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * SEC-DEP: symfony/http-foundation's HeaderUtils::split(), which every request's Cache-Control goes through (CVE-2026-108082,
 * a ReDoS). The advisory's first fixed version is 7.4.19, but 7.4.19 and 7.4.20 broke a whitespace separator, so the lock
 * must hold 7.4.21 or later: the two tests here fail on 7.4.18 (the second) and on 7.4.19 / 7.4.20 (the first).
 */
final class HttpFoundationHeaderSplitTest extends TestCase
{
    public function test_a_whitespace_separator_still_splits_two_values(): void
    {
        $this->assertSame(['foo', 'bar'], HeaderUtils::split('foo bar', ' '));
    }

    /**
     * Before the fix the run of spaces exhausted PCRE's backtrack limit: the header came back EMPTY, its directives lost
     * (with a higher limit the same input costs exponential time, hence the time bound too).
     */
    public function test_a_cache_control_header_with_a_run_of_spaces_before_a_separator_is_parsed_quickly_and_keeps_its_directives(): void
    {
        $started = hrtime(true);
        $headers = new HeaderBag(['Cache-Control' => 'no-cache'.str_repeat(' ', 20).', max-age=5']);
        $seconds = (hrtime(true) - $started) / 1e9;

        $this->assertTrue($headers->hasCacheControlDirective('no-cache'));
        $this->assertSame('5', $headers->getCacheControlDirective('max-age'));
        $this->assertLessThan(1.0, $seconds);
    }
}
