<?php

namespace EasyCo\Modules;

/** One installed package of type `easyco-module`, as its composer.json declares it (before anything of it has been instantiated). */
final readonly class ModulePackage
{
    public function __construct(
        public string $package,
        public string $code,
        public string $manifestClass,
    ) {}
}
