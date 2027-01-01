<?php
/**
 * Database Configuration
 *
 * All of your system's database connection settings go in here. You can see a
 * list of the available settings in vendor/craftcms/cms/src/config/DbConfig.php.
 *
 * Existing installs set DB_DSN. DDEV sets CRAFT_DB_*. Either style works.
 * A non-empty DSN wins over the discrete server settings.
 *
 * @see craft\config\DbConfig
 */

use craft\helpers\App;

$env = static function (string $name): ?string {
    $value = App::env($name);
    if ($value === false || $value === null) {
        return null;
    }
    return (string)$value;
};

$first = static function (array $names) use ($env): ?string {
    foreach ($names as $name) {
        $value = $env($name);
        if ($value !== null && $value !== '') {
            return $value;
        }
    }
    return null;
};

return [
    'dsn' => $first(['CRAFT_DB_DSN', 'DB_DSN']),
    'driver' => $first(['CRAFT_DB_DRIVER', 'DB_DRIVER']),
    'server' => $first(['CRAFT_DB_SERVER', 'DB_SERVER']),
    'port' => $first(['CRAFT_DB_PORT', 'DB_PORT']),
    'database' => $first(['CRAFT_DB_DATABASE', 'DB_DATABASE']),
    'user' => $env('CRAFT_DB_USER') ?? $env('DB_USER'),
    'password' => $env('CRAFT_DB_PASSWORD') ?? $env('DB_PASSWORD'),
    'schema' => $env('CRAFT_DB_SCHEMA') ?? $env('DB_SCHEMA'),
    'tablePrefix' => $env('CRAFT_DB_TABLE_PREFIX') ?? $env('DB_TABLE_PREFIX'),
];
