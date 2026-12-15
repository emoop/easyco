<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\EnvironmentRestore;

/**
 * TEST-WIN: the restore rules of Tests\Support\EnvironmentRestore, asserted on every OS with arrays (the real environment is only read by the last test).
 */
final class EnvironmentRestoreTest extends TestCase
{
    /** An environment as Windows hands it over: unchanged entries, mixed-case names, and the `=C:` entries cmd.exe adds. */
    private function windowsLike(): array
    {
        return [
            '=C:' => 'C:\\laragon\\www',
            '=ExitCode' => '00000000',
            'Path' => 'C:\\Windows;C:\\php',
            'ProgramFiles(x86)' => 'C:\\Program Files (x86)',
            'EMPTYVAL' => '',
            'APP_ENV' => 'testing',
            'DB_DATABASE' => 'easyco_testing_p1',
        ];
    }

    public function test_an_unchanged_environment_gives_an_empty_plan_and_is_never_touched(): void
    {
        foreach ([true, false] as $windows) {
            $this->assertSame(['unset' => [], 'put' => []], EnvironmentRestore::plan($this->windowsLike(), $this->windowsLike(), $windows));
        }
    }

    public function test_only_the_changed_names_are_in_the_plan(): void
    {
        $saved = $this->windowsLike();
        $current = $saved;
        $current['APP_ENV'] = 'production';           // changed
        $current['EASYCO_SANDBOX'] = 'true';          // added by the test
        unset($current['DB_DATABASE']);               // removed by the test

        $plan = EnvironmentRestore::plan($saved, $current, true);

        $this->assertSame(['EASYCO_SANDBOX'], $plan['unset']);
        $this->assertSame(['APP_ENV' => 'testing', 'DB_DATABASE' => 'easyco_testing_p1'], $plan['put']);
    }

    public function test_a_name_with_a_leading_equals_sign_is_never_put_back_or_removed(): void
    {
        $saved = ['=C:' => 'C:\\old', 'A' => '1'];
        $current = ['=C:' => 'C:\\new', '=D:' => 'D:\\x', 'A' => '2'];

        foreach ([true, false] as $windows) {
            $plan = EnvironmentRestore::plan($saved, $current, $windows);

            $this->assertSame([], $plan['unset']);
            $this->assertSame(['A' => '1'], $plan['put']);
        }
    }

    /** @return array<string, array{array<array-key, mixed>, string}> */
    public static function rejectedEntries(): array
    {
        return [
            'an empty name' => [['' => 'v'], '(empty name): empty name'],
            'a NUL byte in the value' => [['NUL' => "a\0b"], 'NUL: value has a NUL byte'],
            'a name of only digits (an integer key)' => [[123 => 'v'], '123: name is only digits'],
            'a name of only digits (a string key)' => [['0123' => 'v'], '0123: name is only digits'],
        ];
    }

    #[DataProvider('rejectedEntries')]
    public function test_a_rejected_entry_is_named_and_never_re_created_on_windows(array $environment, string $line): void
    {
        $this->assertSame([$line], EnvironmentRestore::rejected($environment, true));

        // it was in the saved environment and is gone now: it is NOT put back
        $this->assertSame(['unset' => [], 'put' => []], EnvironmentRestore::plan($environment, [], true));
        // it is in the current environment and was not saved: it is NOT removed with a call Windows would refuse
        $this->assertSame(['unset' => [], 'put' => []], EnvironmentRestore::plan([], $environment, true));
    }

    public function test_a_name_of_only_digits_is_a_legal_name_off_windows(): void
    {
        $this->assertSame([], EnvironmentRestore::rejected(['123' => 'v'], false));
        $this->assertSame(['123' => 'v'], EnvironmentRestore::plan(['123' => 'v'], [], false)['put']);
    }

    public function test_a_name_with_an_equals_sign_is_never_in_a_plan_though_a_child_process_starts_with_it(): void
    {
        $this->assertSame([], EnvironmentRestore::rejected(['A=B' => 'v', '=C:' => 'x'], true));
        $this->assertSame(['unset' => [], 'put' => []], EnvironmentRestore::plan(['A=B' => 'v'], [], true));
        $this->assertSame(['unset' => [], 'put' => []], EnvironmentRestore::plan([], ['A=B' => 'v'], true));
    }

    public function test_the_ordinary_entries_of_a_windows_environment_are_accepted(): void
    {
        // an empty value and names with parentheses or mixed case are fine (measured: proc_open starts a child with them)
        $this->assertSame([], EnvironmentRestore::rejected($this->windowsLike(), true));
    }

    public function test_an_integer_key_in_a_saved_array_is_compared_as_its_string_name(): void
    {
        // PHP turns the name «7» into the integer key 7; the plan still treats it as one name and, off Windows, puts it back
        $plan = EnvironmentRestore::plan([7 => 'a'], [7 => 'b'], false);

        $this->assertSame(['7' => 'a'], $plan['put']);
        $this->assertSame([], $plan['unset']);
    }

    /** The plan, applied to a real process environment, brings back exactly the saved one and leaves the unrelated entries alone. */
    public function test_apply_restores_the_real_process_environment_byte_for_byte(): void
    {
        $before = getenv();
        $saved = $before + ['TESTWIN_KEPT' => 'kept', 'TESTWIN_CHANGED' => 'original'];

        putenv('TESTWIN_KEPT=kept');
        putenv('TESTWIN_CHANGED=changed');
        putenv('TESTWIN_ADDED=added');

        try {
            EnvironmentRestore::apply(EnvironmentRestore::plan($saved, getenv()));

            $this->assertSame('kept', getenv('TESTWIN_KEPT'));
            $this->assertSame('original', getenv('TESTWIN_CHANGED'));
            $this->assertFalse(getenv('TESTWIN_ADDED'));
            $this->assertSame($this->sorted($saved), $this->sorted(getenv()));
        } finally {
            putenv('TESTWIN_KEPT');
            putenv('TESTWIN_CHANGED');
            putenv('TESTWIN_ADDED');
        }

        $this->assertSame($this->sorted($before), $this->sorted(getenv()));
    }

    /** @param array<array-key, mixed> $environment */
    private function sorted(array $environment): array
    {
        ksort($environment, SORT_STRING);

        return $environment;
    }

    /**
     * The canary: if an earlier test of this worker left an entry a child process cannot be started with, THIS test names it,
     * instead of ModuleInstallerTest failing later with «CreateProcess failed, error code: 87».
     */
    public function test_the_environment_of_this_process_can_start_a_child_process(): void
    {
        $this->assertSame([], EnvironmentRestore::rejected(getenv()), 'entries of the process environment that make proc_open fail');
    }
}
