<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestDatabase;

/**
 * PERF-T1.1: the fail-closed guard of the test run. It is pure (two names in, an exception or nothing), so every refusal
 * is asserted here without a database; tests/bootstrap.php applies it to every run through ProcessIsolation::boot().
 */
final class TestDatabaseTest extends TestCase
{
    /** @return array<string, array{string, ?string, string}> the test database, .env's DB_DATABASE, what the message must say */
    public static function refused(): array
    {
        return [
            'empty' => ['', 'easyco', 'is empty'],
            'only spaces' => ['   ', 'easyco', 'is empty'],
            'no "test" in the name' => ['easyco', null, 'does not contain "test"'],
            'no "test", no .env' => ['easyco_dev', null, 'does not contain "test"'],
            'the SQLite memory database' => [':memory:', null, 'does not contain "test"'],
            'the database of .env' => ['easyco_testing', 'easyco_testing', 'the database of .env'],
            'the database of .env in other letter case' => ['EasyCo_Testing', 'easyco_testing', 'the database of .env'],
            'a per-worker name that is the database of .env' => ['easyco_testing_p1', 'easyco_testing_p1', 'the database of .env'],
        ];
    }

    #[DataProvider('refused')]
    public function test_it_refuses(string $testDatabase, ?string $envDatabase, string $expected): void
    {
        try {
            TestDatabase::assertSafe($testDatabase, $envDatabase);
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString('Refusing to run the tests', $refusal->getMessage());
            $this->assertStringContainsString($expected, $refusal->getMessage());

            return;
        }

        $this->fail('"'.$testDatabase.'" was accepted as a test database');
    }

    /** @return array<string, array{string, ?string}> */
    public static function accepted(): array
    {
        return [
            'the usual name' => ['easyco_testing', 'easyco'],
            'no .env' => ['easyco_testing', null],
            'a .env that names no database' => ['easyco_testing', ''],
            'a per-worker name' => ['easyco_testing_p1', 'easyco'],
            'a two-digit per-worker name' => ['easyco_testing_p12', 'easyco'],
            '"test" in upper case' => ['EASYCO_TEST', 'easyco'],
            'a private database of another worktree' => ['easyco_testing_4bc', 'easyco'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_it_accepts(string $testDatabase, ?string $envDatabase): void
    {
        TestDatabase::assertSafe($testDatabase, $envDatabase);

        $this->addToAssertionCount(1);
    }

    public function test_the_development_database_is_read_from_the_file_without_loading_it(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'easyco-env-');
        file_put_contents($path, "DB_DATABASE=a_development_database\nPERF_T1_PROBE=1\n");

        try {
            $this->assertSame('a_development_database', TestDatabase::developmentDatabase($path));
            $this->assertFalse(getenv('PERF_T1_PROBE'));
            $this->assertArrayNotHasKey('PERF_T1_PROBE', $_ENV);
            $this->assertArrayNotHasKey('PERF_T1_PROBE', $_SERVER);
        } finally {
            unlink($path);
        }
    }

    public function test_there_is_no_development_database_without_a_file_or_a_value(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'easyco-env-');
        file_put_contents($path, "APP_ENV=local\n");

        try {
            $this->assertNull(TestDatabase::developmentDatabase($path));
        } finally {
            unlink($path);
        }

        $this->assertNull(TestDatabase::developmentDatabase($path));
    }

    /** @return array<string, array{string, ?string, string}> the DB_URL, .env's DB_DATABASE, what the message must say */
    public static function refusedUrls(): array
    {
        return [
            'a URL naming the development database' => ['mysql://root@127.0.0.1:3306/easyco', null, 'does not contain "test"'],
            'a URL naming the database of .env' => ['mysql://root@127.0.0.1/easyco_testing', 'easyco_testing', 'the database of .env'],
            'the same in other letter case' => ['mysql://root@127.0.0.1/EasyCo_Testing', 'easyco_testing', 'the database of .env'],
            'a URL without a database' => ['mysql://root@127.0.0.1:3306', null, 'name is empty'],
            'a URL with an empty path' => ['mysql://root@127.0.0.1:3306/', null, 'name is empty'],
            'a URL that cannot be read' => ['mysql://:/', null, 'name is empty'],
            'a database name hidden in the query' => ['mysql://root@127.0.0.1/easyco?name=test', null, 'does not contain "test"'],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function test_it_refuses_an_unsafe_database_url_next_to_a_safe_database_name(string $url, ?string $envDatabase, string $expected): void
    {
        try {
            TestDatabase::assertSafe('easyco_testing_x', $envDatabase, $url);
        } catch (RuntimeException $refusal) {
            $this->assertStringContainsString('Refusing to run the tests', $refusal->getMessage());
            $this->assertStringContainsString('DB_URL', $refusal->getMessage());
            $this->assertStringContainsString($expected, $refusal->getMessage());

            return;
        }

        $this->fail('the URL "'.$url.'" was accepted');
    }

    public function test_it_accepts_a_database_url_that_names_a_test_database_or_no_url(): void
    {
        TestDatabase::assertSafe('easyco_testing', 'easyco', 'mysql://root@127.0.0.1:3306/easyco_testing');
        TestDatabase::assertSafe('easyco_testing', 'easyco', null);
        TestDatabase::assertSafe('easyco_testing', 'easyco', '');

        $this->addToAssertionCount(3);
    }

    public function test_the_database_url_is_read_from_the_test_env_file_without_loading_it(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'easyco-env-');
        file_put_contents($path, "DB_DATABASE=easyco_testing\nDB_URL=mysql://root@127.0.0.1/easyco_testing\n");

        try {
            $this->assertSame('mysql://root@127.0.0.1/easyco_testing', TestDatabase::configuredTestUrl($path));
            $this->assertArrayNotHasKey('DB_URL', $_ENV);
        } finally {
            unlink($path);
        }
    }

    public function test_there_is_no_database_url_without_a_file_or_a_value(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'easyco-env-');
        file_put_contents($path, "DB_DATABASE=easyco_testing\n");

        try {
            $this->assertNull(TestDatabase::configuredTestUrl($path));
        } finally {
            unlink($path);
        }

        $this->assertNull(TestDatabase::configuredTestUrl($path));
    }
}
