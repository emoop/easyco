<?php

namespace App\Modules\Check;

/**
 * VAL-2e: one place where a module's source names a class of the core, or a member of one (`CoreUseScanner`).
 *
 * `kind`: `class` (the class is named: an import, a type, `new`, a name), `method`, `property`, `constant` (a class constant, an enum case, a static property).
 * `inferred`: the type of the receiver was not written in the source (an `object`, a `mixed` or an untyped value) and was taken from the member's name and the listed API.
 *
 * @internal
 */
final readonly class CoreUse
{
    public function __construct(
        public string $class,
        public ?string $member,
        public string $kind,
        public int $line,
        public bool $inferred = false,
        public bool $listed = true,
    ) {}

    public function label(): string
    {
        return $this->member === null ? $this->class : $this->class.'::'.$this->member.($this->kind === 'method' ? '()' : '');
    }
}
