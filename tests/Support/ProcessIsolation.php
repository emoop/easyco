<?php

namespace Tests\Support;

use Dotenv\Dotenv;
use PDO;

/**
 * PERF-T1: what a test process sets up BEFORE any application is booted (tests/bootstrap.php).
 *
 * EVERY run: DB_DATABASE is pinned to the test database as a process environment variable, the way CI sets it. Laravel may
 * then never overwrite it from an env file: without the pin, a test that boots the production environment (tests/Feature/
 * Sandbox) after any other test loaded .env.testing was pointed at .env's DEV database.
 *
 * `php artisan test --parallel`: every ParaTest worker also gets its OWN test database, storage folder, temp folder and
 * provider manifests. The application under test, the tests that do not use RefreshDatabase, the production-environment sandbox tests and every
 * subprocess a test starts therefore all see the same per-worker values.
 *
 *  - database  <test database>_p<token>, created here when missing (never the test database itself; TestDatabase::assertSafe refuses .env's);
 *  - storage   storage/framework/testing/parallel/p<token> (laravel.log, compiled views, Storage::fake() roots, heartbeats);
 *  - temp      <that folder>/tmp (the privacy export ZIP is named by the request id, which every database starts at 1);
 *  - providers bootstrap/cache is shared, so services.php / packages.php are written per worker.
 *
 * Laravel's own per-worker database handling is switched OFF (LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES): it only switches
 * for tests with a database trait, and would add a second suffix on top of this one.
 */
final class ProcessIsolation
{
    public static function boot(string $root): void
    {
        self::pinTestDatabase($root);

        $token = (string) (getenv('TEST_TOKEN') ?: '');

        if ($token === '' || ! getenv('PARATEST')) {
            return;
        }

        self::isolateFiles($root, 'storage/framework/testing/parallel/p'.$token);
        self::isolateDatabase($root, $token);
    }

    /** Fail closed (PERF-T1.1): no test database, or an unsafe one, stops the run here, before anything is booted. */
    private static function pinTestDatabase(string $root): void
    {
        $database = TestDatabase::configuredTestDatabase($root.'/.env.testing');

        TestDatabase::assertSafe($database, TestDatabase::developmentDatabase($root.'/.env'), TestDatabase::configuredTestUrl($root.'/.env.testing'));

        self::set('DB_DATABASE', $database);
    }

    private static function isolateFiles(string $root, string $relative): void
    {
        $storage = $root.'/'.$relative;

        foreach (['app/public', 'app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'framework/testing', 'logs', 'tmp'] as $folder) {
            is_dir($storage.'/'.$folder) || @mkdir($storage.'/'.$folder, 0777, true);
        }

        // the log tests read the log: start every run with an empty one
        @unlink($storage.'/logs/laravel.log');

        self::set('LARAVEL_STORAGE_PATH', str_replace('/', DIRECTORY_SEPARATOR, $storage));
        // relative on purpose: Laravel does not take a Windows "C:\..." value as an absolute cache path
        self::set('APP_SERVICES_CACHE', $relative.'/services.php');
        self::set('APP_PACKAGES_CACHE', $relative.'/packages.php');

        foreach (['TMP', 'TEMP', 'TMPDIR'] as $name) {
            self::set($name, str_replace('/', DIRECTORY_SEPARATOR, $storage.'/tmp'));
        }
    }

    private static function isolateDatabase(string $root, string $token): void
    {
        $file = is_file($root.'/.env.testing') ? Dotenv::parse((string) file_get_contents($root.'/.env.testing')) : [];
        $value = static function (string $name, string $default = '') use ($file): string {
            $fromProcess = getenv($name);

            return $fromProcess !== false && $fromProcess !== '' ? $fromProcess : (string) ($file[$name] ?? $default);
        };

        // SQLite (and anything else) is left to the run's own configuration
        if (! in_array($value('DB_CONNECTION'), ['mysql', 'mariadb'], true)) {
            return;
        }

        $base = TestDatabase::configuredTestDatabase($root.'/.env.testing');
        $database = $base.'_p'.$token;

        // the worker's own name is checked too, before it is dropped or created
        TestDatabase::assertSafe($database, TestDatabase::developmentDatabase($root.'/.env'));

        $pdo = new PDO(
            'mysql:host='.$value('DB_HOST', '127.0.0.1').';port='.$value('DB_PORT', '3306'),
            $value('DB_USERNAME', 'root'),
            $value('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $quoted = '`'.str_replace('`', '``', $database).'`';

        if (getenv('LARAVEL_PARALLEL_TESTING_RECREATE_DATABASES')) {
            $pdo->exec('DROP DATABASE IF EXISTS '.$quoted);
        }

        // the same default character set and collation as the test database itself
        $schema = $pdo->prepare('SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $schema->execute([$base]);
        [$charset, $collation] = $schema->fetch(PDO::FETCH_NUM) ?: ['utf8mb4', 'utf8mb4_unicode_ci'];

        $pdo->exec('CREATE DATABASE IF NOT EXISTS '.$quoted.' CHARACTER SET '.$charset.' COLLATE '.$collation);

        self::set('DB_DATABASE', $database);
        $_SERVER['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = '1';
    }

    private static function set(string $name, string $value): void
    {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
}
