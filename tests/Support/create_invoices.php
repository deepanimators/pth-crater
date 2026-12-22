<?php
// Helper process of ServiceApiConcurrencyTest (not a test): creates invoices through InvoiceService, prints the numbers.
// usage: php create_invoices.php <company> <customerRef> <startAtMicrotime> <count> <tag>
[, $company, $customerRef, $startAt, $count, $tag] = $argv;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$host = (string) config('database.connections.pgsql.host');
if (strpos($host, 'ancient-cloud') === false && ! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "REFUSING: not the TEST branch nor a local database\n");
    exit(3);
}

while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

$svc = app(Crater\Services\ServiceApi\InvoiceService::class);
$user = Crater\Services\ServiceApi\ServiceUser::forCompany((int) $company);
$numbers = [];
for ($i = 0; $i < (int) $count; $i++) {
    $ref = 'hub:order:conc-'.$tag.'-'.$i.'-'.bin2hex(random_bytes(3));
    $invoice = $svc->create((int) $company, $user->id, $ref, [
        'external_ref' => $ref, 'customer_ref' => $customerRef, 'invoice_date' => date('Y-m-d'), 'currency' => 'INR', 'place_of_supply' => '33',
        'items' => [['name' => 'Concurrent', 'sac_hsn' => '998314', 'quantity' => 1, 'unit_price' => 1000, 'tax_rate_bp' => 1800]],
        'taxes' => [['kind' => 'CGST', 'rate_bp' => 900, 'amount' => 90], ['kind' => 'SGST', 'rate_bp' => 900, 'amount' => 90]],
        'sub_total' => 1000, 'tax_total' => 180, 'total' => 1180,
    ]);
    $numbers[] = $invoice->invoice_number;
}
echo json_encode($numbers);
