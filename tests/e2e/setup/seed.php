<?php
/**
 * E2E seed: runs ONLY against the isolated local Postgres (guarded). Invoked by setup/prepare.sh after migrate:fresh + db:seed.
 * Creates: user A (owner, company "Alpha Traders"), user B (owner, company "Beta Works"); profile_complete=COMPLETED.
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

use Crater\Models\Company;
use Crater\Models\Setting;
use Crater\Models\User;
use Silber\Bouncer\BouncerFacade;
use Vinkla\Hashids\Facades\Hashids;

$pw = 'E2e-Passw0rd!x';
$a = User::first();
$a->update(['email' => 'e2e-a@example.test', 'name' => 'Alice Owner', 'password' => $pw]);
Company::find(1)->update(['name' => 'Alpha Traders', 'slug' => 'alpha-traders']);

$b = User::create(['email' => 'e2e-b@example.test', 'name' => 'Bob Owner', 'role' => 'super admin', 'password' => $pw]);
$c = Company::create(['name' => 'Beta Works', 'owner_id' => $b->id, 'slug' => 'beta-works']);
$c->unique_hash = Hashids::connection(Company::class)->encode($c->id);
$c->save();
$c->setupDefaultData();
$b->companies()->attach($c->id);
BouncerFacade::scope()->to($c->id);
$b->assign('super admin');

Setting::setSetting('profile_complete', 'COMPLETED');
echo "seeded: A=e2e-a@example.test (company 1 alpha-traders), B=e2e-b@example.test (company 2 beta-works)\n";
