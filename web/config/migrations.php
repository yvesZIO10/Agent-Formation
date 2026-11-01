<?php

declare(strict_types=1);

$driver = function_exists('env')
    ? (string) env('DB_DRIVER', 'mysql')
    : (string) (getenv('DB_DRIVER') ?: 'mysql');

$migrationsPaths = str_contains(strtolower($driver), 'sqlite')
    ? ['Migrations\Sqlite' => './migrations/sqlite']
    : ['Migrations\MySql' => './migrations/mysql'];

return [
    'table_storage' => [
        'table_name' => 'migration',
        'version_column_name' => 'version',
        'version_column_length' => 191,
        'executed_at_column_name' => 'executed_at',
        'execution_time_column_name' => 'execution_time',
    ],

    'migrations_paths' => $migrationsPaths,
];
