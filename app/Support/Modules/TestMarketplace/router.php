<?php

/*
 * Router script for `php artisan modules:test-marketplace` (PHP built-in server). Testing only.
 * Configuration arrives through environment variables set by the command (TEST_MP_*).
 */

use Crater\Support\Modules\TestKeys;
use Crater\Support\Modules\TestMarketplace\DummyMarketplace;

// Library deprecation notices must never leak into the response (they would also freeze the status line).
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');
ini_set('log_errors', '0');

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';

if (getenv('APP_ENV') === 'production' && getenv('MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION') !== 'true') {
    http_response_code(403);
    echo 'The dummy marketplace refuses to run in production.';

    return true;
}

$key = TestKeys::privateKey();

$server = new DummyMarketplace([
    'token' => getenv('MARKETPLACE_TEST_INSTALL_TOKEN') ?: null,
    'modules' => array_values(array_filter(explode(',', (string) getenv('TEST_MP_MODULES')))) ?: [],
    'status' => getenv('TEST_MP_STATUS') ?: 'active',
    'days' => (int) (getenv('TEST_MP_DAYS') ?: 30),
    'plan' => getenv('TEST_MP_PLAN') ?: 'pro',
    'issuer' => getenv('MARKETPLACE_ISSUER') ?: 'https://tucnow.in',
    'audience' => getenv('MARKETPLACE_AUDIENCE') ?: 'tucbook-installation',
    'key' => $key,
    'base' => getenv('TEST_MP_BASE') ?: 'http://127.0.0.1:8899',
]);

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (strpos($k, 'HTTP_') === 0) {
        $headers[str_replace('_', '-', substr($k, 5))] = $v;
    }
}

[$status, $out, $body] = $server->respond($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $headers, (string) file_get_contents('php://input'));

http_response_code($status);
foreach ($out as $name => $value) {
    header($name.': '.$value);
}
echo $body;

return true;
