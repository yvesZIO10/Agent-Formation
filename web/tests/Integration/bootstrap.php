<?php

/**
 * Bootstrap of the MySQL integration suite (US-058): the real application
 * container, connected to the database described by the DB_* variables.
 */

declare(strict_types=1);

use Tests\Integration\MySql\MySqlTestCase;

$root = dirname(__DIR__, 2);

$container = require $root . '/bootstrap/app.php';

foreach (glob($root . '/tests/Support/*.php') ?: [] as $file) {
    require_once $file;
}

require_once __DIR__ . '/MySql/MySqlTestCase.php';

MySqlTestCase::useContainer($container);
