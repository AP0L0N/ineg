<?php
/**
 * General Configuration
 *
 * All of your system's general configuration settings go in here. You can see a
 * list of the available settings in vendor/craftcms/cms/src/config/GeneralConfig.php.
 *
 * @see \craft\config\GeneralConfig
 */

use craft\helpers\App;

return [
    // Global settings
    '*' => [
        // Default Week Start Day (0 = Sunday, 1 = Monday...)
        'defaultWeekStartDay' => 1,

        // Whether generated URLs should omit "index.php"
        'omitScriptNameInUrls' => true,

        // Control Panel trigger word
        'cpTrigger' => 'admin',

        // The secure key Craft will use for hashing and encrypting data
        'securityKey' => App::env('CRAFT_SECURITY_KEY') ?: App::env('SECURITY_KEY'),

        'enableCsrfProtection' => false,
    ],

    // Dev environment settings
    'dev' => [
        'devMode' => true,
        'allowAdminChanges' => true,
        // The site base URL is '@web' in project config. Craft 4 removed siteUrl.
        // Only the dev environment pins it, so staging and production keep the request host.
        'aliases' => array_filter([
            '@web' => App::env('DEFAULT_SITE_URL') ?: App::env('PRIMARY_SITE_URL') ?: null,
        ]),
    ],

    // Staging environment settings
    'staging' => [
        // devMode can be switched off via CRAFT_DEV_MODE=false in .env (ineg.si production
        // shares this install and runs as 'staging'); defaults to true when unset.
        // App::env() casts the string "false" to boolean false, so compare with null
        // (unset) rather than repeating the Craft 3 getenv() === false check.
        'devMode' => App::env('CRAFT_DEV_MODE') === null ? true : filter_var(App::env('CRAFT_DEV_MODE'), FILTER_VALIDATE_BOOLEAN),
        'allowAdminChanges' => false,
    ],

    // Production environment settings
    'production' => [
        'devMode' => false,
        'allowAdminChanges' => false,
    ],
];
