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
        // Stays on so local dev works when CRAFT_DEV_MODE is unset.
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
        // ineg.si runs as staging. Off when CRAFT_DEV_MODE is unset or falsy.
        // On only for a truthy value (true, 1, on, yes). App::env() already
        // casts "true"/"false" to booleans and "1"/"0" to integers.
        'devMode' => App::normalizeBooleanValue(App::env('CRAFT_DEV_MODE')) ?? false,
        'allowAdminChanges' => false,
    ],

    // Production environment settings
    'production' => [
        // Hard off when CRAFT_DEV_MODE is unset. A set CRAFT_DEV_MODE still
        // wins for every environment in Craft's bootstrap, so leave it unset
        // or false on a production host.
        'devMode' => false,
        'allowAdminChanges' => false,
    ],
];
