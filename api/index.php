<?php

// Vercel's filesystem is read-only except /tmp; point Laravel's writable paths there.
foreach (['app', 'framework/views', 'framework/cache', 'framework/sessions', 'logs'] as $dir) {
    if (! is_dir("/tmp/storage/$dir")) {
        mkdir("/tmp/storage/$dir", 0777, true);
    }
}

// The database is installed out-of-band on Vercel; Crater's installed-check looks for this file.
if (! file_exists('/tmp/storage/app/database_created')) {
    file_put_contents('/tmp/storage/app/database_created', 'database_created');
}

foreach ([
    'VIEW_COMPILED_PATH' => '/tmp/storage/framework/views',
    'APP_PACKAGES_CACHE' => '/tmp/packages.php',
    'APP_SERVICES_CACHE' => '/tmp/services.php',
    'APP_CONFIG_CACHE' => '/tmp/config.php',
    'APP_ROUTES_CACHE' => '/tmp/routes.php',
    'APP_EVENTS_CACHE' => '/tmp/events.php',
] as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}

// The function lives at /api/index.php, which would make Laravel strip "/api" from real /api/* URLs.
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
unset($_SERVER['PATH_INFO']);

require __DIR__.'/../public/index.php';
