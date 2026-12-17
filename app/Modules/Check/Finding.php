<?php

namespace App\Modules\Check;

/**
 * VAL-2e: one thing `easyco:check-module` found: the rule it breaks (a stable id, see ModuleChecker::RULES), where (`file` relative to the module's folder, `line` 0 for a
 * whole-file finding) and a sentence. `error` fails the check; `note` is information (something the static check could not verify) and never fails it.
 */
final readonly class Finding
{
    public const ERROR = 'error';

    public const NOTE = 'note';

    public function __construct(
        public string $rule,
        public string $file,
        public int $line,
        public string $message,
        public string $severity = self::ERROR,
    ) {}

    public function isError(): bool
    {
        return $this->severity === self::ERROR;
    }

    /** @return array{rule: string, severity: string, file: string, line: int, message: string} */
    public function toArray(): array
    {
        return ['rule' => $this->rule, 'severity' => $this->severity, 'file' => $this->file, 'line' => $this->line, 'message' => $this->message];
    }

    public function location(): string
    {
        return $this->file.($this->line > 0 ? ':'.$this->line : '');
    }
}
