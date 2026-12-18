<?php

/*
 * The module's tests run against a checkout of the core: its vendor/ gives PHPUnit and the core's own classes (the module API), this folder's `src/` is added to it.
 * The module is NOT in the core's composer.json; nothing of the core is changed to run this.
 *
 * Where the core is: the environment variable EASYCO_CORE, otherwise two folders above the module (the case for examples/module-skeleton inside the core).
 */

$core = rtrim((string) (getenv('EASYCO_CORE') ?: dirname(__DIR__, 3)), '/\\');

if (! is_file($core.'/vendor/autoload.php') || ! is_file($core.'/artisan')) {
    fwrite(STDERR, "No EasyCo core found at \"$core\". Set EASYCO_CORE to a checkout of the core with its vendor/ installed.\n");
    exit(1);
}

$loader = require $core.'/vendor/autoload.php';
$loader->addPsr4('Example\\Skeleton\\', dirname(__DIR__).'/src/');
$loader->addPsr4('Example\\Skeleton\\Tests\\', __DIR__.'/');

define('EASYCO_CORE_PATH', $core);
