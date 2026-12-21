<?php

use Crater\Models\EmailLog;
use Crater\Models\Invoice;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
});

test('public customer links expire after link_expiry_days when the company setting is on', function () {
    $invoice = Invoice::factory()->create();
    $log = EmailLog::create([
        'from' => 'a@example.com', 'to' => 'b@example.com', 'subject' => 's', 'body' => 'b',
        'mailable_type' => Invoice::class, 'mailable_id' => $invoice->id, 'token' => 'tok-'.uniqid(),
    ]);
    expect($log->fresh()->isExpired())->toBeFalse();

    $log->forceFill(['created_at' => now()->subDays(30)])->save();
    expect($log->fresh()->isExpired())->toBeTrue();

    \Crater\Models\CompanySetting::setSettings(['automatically_expire_public_links' => 'NO'], $invoice->company_id);
    expect($log->fresh()->isExpired())->toBeFalse();
});
