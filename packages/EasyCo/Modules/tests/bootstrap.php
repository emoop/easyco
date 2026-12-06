<?php

spl_autoload_register(function (string $class): void {
    $prefixes = [
        'EasyCo\\Modules\\Tests\\' => __DIR__.'/',
        'EasyCo\\Modules\\' => __DIR__.'/../src/',
    ];

    foreach ($prefixes as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $path = $baseDir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require $path;
            }

            return;
        }
    }
});

require_once __DIR__.'/../../../../vendor/autoload.php';
