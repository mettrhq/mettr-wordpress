<?php

declare(strict_types=1);

// The plugin's classes load as the tests first use them (Composer's class
// map), so the guard at the top of each file runs under coverage.
require dirname(__DIR__) . '/vendor/autoload.php';

define('ABSPATH', __DIR__ . '/');
define('METTR_VERSION', '0.1.0');
define('METTR_FILE', dirname(__DIR__) . '/mettr.php');
