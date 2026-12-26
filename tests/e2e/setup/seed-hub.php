<?php
/**
 * E2E seed #2 (isolated local Postgres only): gives the installation a hub identity so hub-signed scheduler calls
 * (X-Signature v2, app/Support/Cron/HubSignedRequest.php) can be exercised. Invoked by prepare.sh after seed.php; idempotent.
 */
$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = config('database.connections.'.config('database.default'));
if (! in_array($db['host'], ['127.0.0.1', 'localhost'], true) || stripos($db['database'], 'e2e') === false
    || preg_match('/neon|pthapp|prod|amazonaws/i', $db['host'].$db['database'])) {
    fwrite(STDERR, "REFUSING to seed: unsafe DB target {$db['host']}/{$db['database']}\n");
    exit(2);
}

$s = app(Crater\Support\Modules\MarketplaceSettings::class);
$s->set('marketplace_installation_id', 'ins_e2e0123456789abcdef');
$s->setInstallSecret('e2e-hub-install-secret');
echo "seeded hub identity ins_e2e0123456789abcdef\n";

// service API key (hub -> Book contract) for company 1, secret written to the gitignored .auth dir; never printed
$issued = app(Crater\Services\ServiceApi\KeyManager::class)->create(1, 'e2e hub', config('service_api.scopes'));
@mkdir(__DIR__.'/../.auth', 0777, true);
file_put_contents(__DIR__.'/../.auth/service-key.txt', $issued['token']);
echo "service key #{$issued['key']->id} written to tests/e2e/.auth/service-key.txt\n";
