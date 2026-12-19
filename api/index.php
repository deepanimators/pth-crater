<?php

// Vercel's filesystem is read-only except /tmp; point Laravel's writable paths there.
foreach (['app', 'framework/views', 'framework/cache', 'framework/sessions', 'logs'] as $dir) {
    if (! is_dir("/tmp/storage/$dir")) {
        mkdir("/tmp/storage/$dir", 0777, true);
    }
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

if (($_GET['__dbg'] ?? '') === 'tk9f3a71c2') {
    header('Content-Type: text/plain');
    foreach (['REQUEST_URI','PATH_INFO','SCRIPT_NAME','SCRIPT_FILENAME','PHP_SELF','QUERY_STRING','REQUEST_METHOD'] as $k) { echo $k.'='.($_SERVER[$k] ?? '-')."\n"; }
    exit;
}

require __DIR__.'/../public/index.php';
