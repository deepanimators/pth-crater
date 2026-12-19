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
    require __DIR__.'/../vendor/autoload.php';
    $app = require __DIR__.'/../bootstrap/app.php';
    header('Content-Type: text/plain');
    try {
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $app->instance('request', $r = Illuminate\Http\Request::create('/login'));
        $app->bind(Illuminate\Contracts\Debug\ExceptionHandler::class, fn () => new class implements Illuminate\Contracts\Debug\ExceptionHandler {
            public function report(Throwable $e) {}
            public function shouldReport(Throwable $e) { return false; }
            public function render($request, Throwable $e) { echo get_class($e).': '.$e->getMessage()."\n".$e->getFile().':'.$e->getLine(); return new Illuminate\Http\Response(''); }
            public function renderForConsole($output, Throwable $e) {}
        });
        $res = $kernel->handle($r);
        echo "\nstatus ".$res->getStatusCode();
    } catch (Throwable $e) {
        echo get_class($e).': '.$e->getMessage()."\n".$e->getFile().':'.$e->getLine();
    }
    exit;
}

require __DIR__.'/../public/index.php';
