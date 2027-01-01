<?php
/**
 * Shared bootstrap file, used by web/index.php and the `craft` executable
 */

// Define path constants
define('CRAFT_BASE_PATH', __DIR__);
define('CRAFT_VENDOR_PATH', CRAFT_BASE_PATH . '/vendor');

// Load Composer's autoloader
require_once CRAFT_VENDOR_PATH . '/autoload.php';

// Load dotenv. The "unsafe" repository also calls putenv(), which getenv() in config/ relies on.
if (class_exists(Dotenv\Dotenv::class)) {
    Dotenv\Dotenv::createUnsafeImmutable(CRAFT_BASE_PATH)->safeLoad();
}

// CRAFT_ENVIRONMENT is the name Craft reads itself; ENVIRONMENT is what existing .env files use
define('CRAFT_ENVIRONMENT', getenv('CRAFT_ENVIRONMENT') ?: getenv('ENVIRONMENT') ?: 'production');
