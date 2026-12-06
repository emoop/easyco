<?php

namespace EasyCo\Modules;

/** A package of type `easyco-module` whose composer.json does not say how to load it (no `extra.easyco-module`, no manifest class). Reported, never thrown. */
final readonly class ModuleSourceProblem
{
    public function __construct(
        public string $package,
        public string $message,
    ) {}
}
