<?php

namespace EasyCo\Modules;

/**
 * Where the registry gets its candidates. The ONE real implementation is ComposerModuleSource (installed packages of type `easyco-module`);
 * a test double feeds the registry the same ModulePackage values, so a fixture and a real composer package take the same path from here on.
 */
interface ModuleSource
{
    /**
     * @return list<ModulePackage|ModuleSourceProblem>
     */
    public function packages(): array;
}
