<?php

namespace App\Console\Commands;

use App\Modules\Check\ModuleChecker;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * `php artisan easyco:check-module <path>` (VAL-2e). Check a module's folder against the module API before it is released. STATIC ONLY: it reads text and never loads or runs the
 * module's code (App\Modules\Check\ModuleChecker lists the rules). Exit code 0: nothing found; 1: at least one finding; 2: the path is not a folder.
 * `--json` prints one JSON document (the same findings) for a pipeline.
 */
class CheckModule extends Command
{
    protected $signature = 'easyco:check-module {path : The module\'s folder (the one that holds its composer.json)} {--json : Print the findings as one JSON document}';

    protected $description = 'Check a module against the module API (listed members, core tables, panel views, manifest, composer type). Static: the module is never run.';

    public function handle(): int
    {
        $checker = new ModuleChecker(base_path(), (string) config('easyco.module_api'));

        try {
            $report = $checker->check((string) $this->argument('path'));
        } catch (InvalidArgumentException $e) {
            $this->option('json')
                ? $this->line((string) json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                : $this->error($e->getMessage());

            return 2;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return $report->passed() ? self::SUCCESS : self::FAILURE;
        }

        $this->line('Module API of this core: '.$report->moduleApi.'. Checked '.$report->checked['php_files'].' PHP file(s) and '.$report->checked['views'].' panel view file(s) in '.$report->path.' (static: nothing of the module was run).');

        foreach ($report->findings as $finding) {
            $this->line(($finding->isError() ? '  FAIL ' : '  note ').str_pad($finding->rule, 20).' '.$finding->location().'  '.$finding->message);
        }

        $errors = count($report->errors());
        $this->line($errors === 0
            ? 'OK: no finding that fails the check'.($report->notes() === [] ? '.' : ' ('.count($report->notes()).' note(s) above).')
            : 'FAILED: '.$errors.' finding(s) to fix'.($report->notes() === [] ? '.' : ' (and '.count($report->notes()).' note(s)).'));

        return $report->passed() ? self::SUCCESS : self::FAILURE;
    }
}
