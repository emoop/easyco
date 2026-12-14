<?php

require __DIR__.'/../vendor/autoload.php';

// PERF-T1: pins the test database for every run; a ParaTest worker also gets its own database, storage and temp folder.
Tests\Support\ProcessIsolation::boot(str_replace('\\', '/', dirname(__DIR__)));
