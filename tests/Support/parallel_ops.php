<?php

// Helper process of the service-API concurrency tests (LOCAL / TEST database only; same guard as create_invoices.php).
// usage: php parallel_ops.php <op> <company> <startAtMicrotime> <json-args>
//   op = credit_note | invoice
[, $op, $company, $startAt, $json] = $argv;
$args = json_decode($json, true);

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$host = (string) config('database.connections.pgsql.host');
if (strpos($host, 'ancient-cloud') === false && ! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "REFUSING: not the TEST branch nor a local database\n");
    exit(3);
}
config(['marketplace.grandfathered_company_ids' => []]);

while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

$user = Crater\Services\ServiceApi\ServiceUser::forCompany((int) $company);
$guard = app(Crater\Services\ServiceApi\ExternalRefGuard::class);

try {
    if ($op === 'credit_note') {
        $svc = app(Crater\Services\ServiceApi\CreditNoteService::class);
        [$state, $id] = $guard->run((int) $company, $args['external_ref'], 'credit_note', Crater\Services\ServiceApi\ExternalRefGuard::hash('credit_note', $args), null,
            function () use ($svc, $company, $user, $args) {
                return $svc->create((int) $company, $user->id, $args['external_ref'], $args)->id;
            });
    } else {
        $svc = app(Crater\Services\ServiceApi\InvoiceService::class);
        [$state, $id] = $guard->run((int) $company, $args['external_ref'], 'invoice', Crater\Services\ServiceApi\ExternalRefGuard::hash('invoice', $args), null,
            function () use ($svc, $company, $user, $args) {
                return $svc->create((int) $company, $user->id, $args['external_ref'], $args)->id;
            });
    }
    echo json_encode(['state' => $state, 'id' => $id]);
} catch (Crater\Services\ServiceApi\ServiceApiException $e) {
    echo json_encode(['error' => $e->errorCode, 'status' => $e->status]);
}
