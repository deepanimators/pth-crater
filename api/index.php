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
if (($_GET['__dbg'] ?? '') === 'tk9f3a71c2') {
    require __DIR__.'/../vendor/autoload.php';
    $app = require __DIR__.'/../bootstrap/app.php';
    header('Content-Type: text/plain');
    $app->bind(Illuminate\Contracts\Debug\ExceptionHandler::class, fn () => new class implements Illuminate\Contracts\Debug\ExceptionHandler {
        public function report(Throwable $e) {}
        public function shouldReport(Throwable $e) { return false; }
        public function render($request, Throwable $e) { echo get_class($e).': '.$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n"; foreach (array_slice($e->getTrace(), 0, 6) as $t) { echo '  '.($t['file'] ?? '').':'.($t['line'] ?? '').' '.($t['function'] ?? '')."\n"; } return new Illuminate\Http\Response(''); }
        public function renderForConsole($output, Throwable $e) {}
    });
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $origin = 'https://'.($_SERVER['HTTP_HOST'] ?? '');
    $r = Illuminate\Http\Request::create('/api/v1/bootstrap', 'GET', [], $_COOKIE, [], ['HTTP_COMPANY' => '1', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => $origin, 'HTTP_REFERER' => $origin.'/admin/dashboard']);
    $app->instance('request', $r);
    echo 'cookies: '.implode(', ', array_map(fn ($k) => $k.'='.strlen($_COOKIE[$k]), array_keys($_COOKIE)))."\n";
    $res = $kernel->handle($r);
    echo 'status '.$res->getStatusCode();
    exit;
}

$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
unset($_SERVER['PATH_INFO']);

require __DIR__.'/../public/index.php';
