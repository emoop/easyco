<?php

namespace Tests\Unit\Architecture;

use EasyCo\Values\EmailAddress;
use Tests\TestCase;

/**
 * VAL-3 (validation-architecture.md §3.1, «Email»): an email address is read, trimmed, lower-cased and checked in ONE place, `EasyCo\Values\EmailAddress`. Everywhere else in `app/`,
 * `routes/`, `config/` and the packages' `src/` the address goes through it: `EmailAddress::normalise()` for a key or a comparison, `EmailAddress::tryFrom()` / `from()` for a check, the
 * `App\Rules\ValidEmailAddress` rule (or `StaffAccountFields::email()`) for a form or an API field. A hand-made lower-case of an email, a `FILTER_VALIDATE_EMAIL`, Laravel's bare `email`
 * rule or Filament's `->email()` fails here until it is replaced (or, with a reason, pinned below). The scanner is tested on its own, further down.
 */
class EmailAddressDoorTest extends TestCase
{
    use ValueDoorSources;

    /** file => the hits it may hold, and why. */
    private const PINNED = [
        'packages/EasyCo/Values/src/EmailAddress.php' => 1, // THE validator
    ];

    public function test_an_email_is_checked_and_normalised_only_by_the_email_address(): void
    {
        $this->assertSame(self::PINNED, $this->doorHits(ValueDoorScanner::email(...)), 'an email is lower-cased or validated outside EasyCo\\Values\\EmailAddress: use EmailAddress::normalise() / tryFrom() or the ValidEmailAddress rule');
    }

    public function test_the_html_limit_of_an_email_field_is_the_domain_limit(): void
    {
        $this->assertSame(254, EmailAddress::MAX_LENGTH);

        $views = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('resources/views'), \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! str_ends_with($file->getPathname(), '.blade.php')) {
                continue;
            }

            // the views are read as text: an email input with a literal maxlength is a second copy of the limit
            preg_match_all('/<input\b[^>]*>/s', (string) file_get_contents($file->getPathname()), $tags);

            foreach ($tags[0] as $tag) {
                if (str_contains($tag, 'type="email"') && preg_match('/maxlength="\d+"/', $tag) === 1) {
                    $views[] = substr(str_replace('\\', '/', $file->getPathname()), strlen(base_path()) + 1);
                }
            }
        }

        $this->assertSame([], $views, 'an email input with a literal maxlength: write {{ \\EasyCo\\Values\\EmailAddress::MAX_LENGTH }}');
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_way_around_the_door(): void
    {
        $source = <<<'PHP'
        <?php
        $a = filter_var($x, FILTER_VALIDATE_EMAIL);
        $b = strtolower($email);
        $c = mb_strtolower(trim($request->input('email')));
        $d = ['email' => 'required|string|email|max:254'];
        $e = ['required', 'string', 'email'];
        $f = TextInput::make('email')->email();
        $g = $input->email();
        PHP;

        $what = array_column(ValueDoorScanner::email($source), 'what');

        $this->assertContains('FILTER_VALIDATE_EMAIL', $what);
        $this->assertCount(2, array_keys($what, 'lower-case of an email'));
        $this->assertContains('the email rule in a rule string (required|string|email|max:254)', $what);
        $this->assertContains('the email rule as an element of a rule array', $what);
        $this->assertCount(2, array_keys($what, "Filament's ->email()"));
    }

    public function test_the_scanner_leaves_the_allowed_forms_alone(): void
    {
        $source = <<<'PHP'
        <?php
        // FILTER_VALIDATE_EMAIL, strtolower($email) and 'email' in a comment are not code
        /** mb_strtolower(trim($email)) */
        $a = EmailAddress::normalise($email);
        $b = strtolower($name);
        $c = $order->email();
        $d = ['email' => ['required', 'string', new ValidEmailAddress()]];
        $e = 'email';
        $f = ['label' => 'email'];
        $g = $this->strtolower($email);
        $h = 'required|string|max:254';
        $i = 'not_email|x';
        PHP;

        $this->assertSame([], ValueDoorScanner::email($source));
    }

    public function test_the_scanner_reads_a_rule_array_only_on_a_rule_line(): void
    {
        $this->assertSame([], ValueDoorScanner::email("<?php\n\$a = ['email', 'phone'];\n"));
        $this->assertCount(1, ValueDoorScanner::email("<?php\n\$a = ['nullable', 'email', 'max:254'];\n"));
    }
}
