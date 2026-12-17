<?php

namespace App\Modules\Check;

/** VAL-2e: what `easyco:check-module` found in one module folder. */
final readonly class CheckReport
{
    /**
     * @param  list<Finding>  $findings  errors and notes, in the order of file and line
     * @param  array{php_files: int, views: int, panel_views: int}  $checked
     */
    public function __construct(
        public string $path,
        public string $moduleApi,
        public array $findings,
        public array $checked,
    ) {}

    /** @return list<Finding> */
    public function errors(): array
    {
        return array_values(array_filter($this->findings, static fn (Finding $f): bool => $f->isError()));
    }

    /** @return list<Finding> */
    public function notes(): array
    {
        return array_values(array_filter($this->findings, static fn (Finding $f): bool => ! $f->isError()));
    }

    public function passed(): bool
    {
        return $this->errors() === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'module_api' => $this->moduleApi,
            'ok' => $this->passed(),
            'errors' => count($this->errors()),
            'checked' => $this->checked,
            'findings' => array_map(static fn (Finding $f): array => $f->toArray(), $this->findings),
        ];
    }
}
