<?php

namespace Tests\Feature\Api;

use Carbon\Carbon;
use Crater\Models\Expense;
use Crater\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Presigned receipt upload (POST /uploads/presign, PUT to the bucket, POST /uploads/confirm). */
class PresignedUploadsApiTest extends ApiTestCase
{
    use ApiFixtures;

    private $a;
    private $ca;
    private $b;
    private $cb;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['mobile.uploads.disk' => 'local', 'mobile.uploads.allow_local_driver' => true]);

        $this->a = User::find(1);
        $this->ca = $this->a->companies()->first();
        [$this->b, $this->cb] = $this->makeTenant('Tenant B Co', 'b-owner@example.com');
    }

    private function expenseFor(User $u, $company): int
    {
        $h = $this->actAs($u, $company);
        $cat = $h->postJson('api/v1/categories', ['name' => 'Travel '.uniqid()])->assertSuccessful()->json('data.id');

        return $h->postJson('api/v1/expenses', ['expense_date' => '2026-12-03', 'expense_category_id' => $cat, 'amount' => 1500,
            'currency_id' => $this->companyCurrency($company), 'exchange_rate' => 1, 'notes' => 'cab'])->assertStatus(201)->json('data.id');
    }

    private function jpeg(int $bytes): string
    {
        return "\xFF\xD8\xFF\xE0".str_repeat('x', $bytes - 4);
    }

    private function presign(User $u, $company, int $size, string $type = 'image/jpeg', array $extra = [])
    {
        return $this->actAs($u, $company)->postJson('api/v1/uploads/presign', array_merge(['purpose' => 'expense_receipt', 'content_type' => $type, 'size' => $size, 'filename' => 'Lunch bill.jpg'], $extra));
    }

    /** PUT to the URL the presign call returned, like the app would. */
    private function putTo(array $presigned, string $body, ?string $contentType = null)
    {
        return $this->call('PUT', $presigned['url'], [], [], [], ['CONTENT_TYPE' => $contentType ?? $presigned['headers']['Content-Type']], $body);
    }

    public function test_guests_are_rejected(): void
    {
        $this->postJson('api/v1/uploads/presign', [])->assertStatus(401);
        $this->postJson('api/v1/uploads/confirm', [])->assertStatus(401);
    }

    public function test_presign_validates_type_size_and_purpose(): void
    {
        $h = $this->actAs($this->a, $this->ca);
        $h->postJson('api/v1/uploads/presign', [])->assertStatus(422);
        $this->presign($this->a, $this->ca, 1000, 'text/html')->assertStatus(422)->assertJsonValidationErrors(['content_type']);
        $this->presign($this->a, $this->ca, 1000, 'application/x-msdownload')->assertStatus(422);
        $this->presign($this->a, $this->ca, 0)->assertStatus(422)->assertJsonValidationErrors(['size']);
        $this->presign($this->a, $this->ca, config('mobile.uploads.max_bytes') + 1)->assertStatus(422)->assertJsonValidationErrors(['size']);
        $this->presign($this->a, $this->ca, 1000, 'image/jpeg', ['purpose' => 'avatar'])->assertStatus(422)->assertJsonValidationErrors(['purpose']);
        $this->assertSame(0, DB::table('upload_intents')->count());
    }

    public function test_a_member_without_expense_abilities_is_refused(): void
    {
        $nobody = User::create(['email' => 'nobody@example.com', 'name' => 'No Body', 'role' => 'user', 'password' => 'secret-pass-123']);
        $nobody->companies()->attach($this->ca->id);

        $this->presign($nobody, $this->ca, 1000)->assertStatus(403)->assertJson(['error' => 'forbidden']);
        $this->assertSame(0, DB::table('upload_intents')->count());
    }

    public function test_full_flow_attaches_the_receipt_and_is_idempotent(): void
    {
        $expense = $this->expenseFor($this->a, $this->ca);
        $p = $this->presign($this->a, $this->ca, 30000)->assertStatus(201)->json('data');

        $this->assertSame('PUT', $p['method']);
        $this->assertSame(300, $p['expires_in']);
        $this->assertSame('image/jpeg', $p['headers']['Content-Type']);

        $intent = DB::table('upload_intents')->where('id', $p['upload_id'])->first();
        $this->assertStringStartsWith('uploads/'.$this->ca->id.'/', $intent->object_key);   // per-company key prefix
        $this->assertSame('pending', $intent->status);

        $this->putTo($p, $this->jpeg(30000))->assertOk();
        $this->assertTrue(Storage::disk('local')->exists($intent->object_key));

        $r = $this->actAs($this->a, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $p['upload_id'], 'expense_id' => $expense])
            ->assertOk()->assertJsonPath('data.expense_id', $expense)->assertJsonPath('data.size', 30000)->assertJsonPath('data.mime_type', 'image/jpeg');
        $mediaId = $r->json('data.media_id');

        $this->assertSame(1, Expense::find($expense)->getMedia('receipts')->count());
        $this->assertFalse(Storage::disk('local')->exists($intent->object_key), 'the staged object is removed after attaching');

        // confirming again returns the same media without attaching a second copy
        $this->actAs($this->a, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $p['upload_id'], 'expense_id' => $expense])
            ->assertOk()->assertJsonPath('data.media_id', $mediaId);
        $this->assertSame(1, Expense::find($expense)->getMedia('receipts')->count());

        // ... but the same upload cannot be reused on another expense
        $other = $this->expenseFor($this->a, $this->ca);
        $this->actAs($this->a, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $p['upload_id'], 'expense_id' => $other])
            ->assertStatus(409)->assertJson(['error' => 'upload_already_used']);

        // the receipt is readable through the existing receipt endpoint
        $this->actAs($this->a, $this->ca)->get("api/v1/expenses/$expense/show/receipt")->assertOk();
    }

    public function test_replace_mode_swaps_the_existing_receipt(): void
    {
        $expense = $this->expenseFor($this->a, $this->ca);
        foreach ([2000, 3000] as $i => $size) {
            $p = $this->presign($this->a, $this->ca, $size)->json('data');
            $this->putTo($p, $this->jpeg($size));
            $this->actAs($this->a, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $p['upload_id'], 'expense_id' => $expense, 'mode' => 'replace'])->assertOk();
        }
        $media = Expense::find($expense)->getMedia('receipts');
        $this->assertCount(1, $media);
        $this->assertSame(3000, (int) $media->first()->size);
    }

    public function test_server_side_checks_reject_what_actually_landed(): void
    {
        $expense = $this->expenseFor($this->a, $this->ca);
        $confirm = function (array $p) use ($expense) {
            return $this->actAs($this->a, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $p['upload_id'], 'expense_id' => $expense]);
        };

        // nothing uploaded
        $p = $this->presign($this->a, $this->ca, 5000)->json('data');
        $confirm($p)->assertStatus(422)->assertJson(['error' => 'upload_missing']);

        // size differs from what was declared
        $p = $this->presign($this->a, $this->ca, 5000)->json('data');
        $this->putTo($p, $this->jpeg(4000));
        $key = DB::table('upload_intents')->where('id', $p['upload_id'])->value('object_key');
        $confirm($p)->assertStatus(422)->assertJson(['error' => 'upload_size_mismatch']);
        $this->assertFalse(Storage::disk('local')->exists($key), 'a rejected object is deleted');
        $confirm($p)->assertStatus(422)->assertJson(['error' => 'upload_rejected']);

        // declared a JPEG but the bytes are an HTML page
        $p = $this->presign($this->a, $this->ca, 600)->json('data');
        $this->putTo($p, '<html>'.str_repeat('a', 594));
        $confirm($p)->assertStatus(422)->assertJson(['error' => 'upload_type_mismatch']);

        // bigger than the server limit even though the declared size passed validation at the time
        config(['mobile.uploads.max_bytes' => 5000]);
        $p = $this->presign($this->a, $this->ca, 4000)->json('data');
        $this->putTo($p, $this->jpeg(4000));
        config(['mobile.uploads.max_bytes' => 3000]);
        $confirm($p)->assertStatus(422)->assertJson(['error' => 'upload_too_large']);

        $this->assertSame(0, Expense::find($expense)->getMedia('receipts')->count());
    }

    public function test_a_pdf_receipt_is_accepted(): void
    {
        $expense = $this->expenseFor($this->a, $this->ca);
        $p = $this->presign($this->a, $this->ca, 2000, 'application/pdf')->json('data');
        $this->putTo($p, '%PDF-1.4'.str_repeat('0', 1992));
        $this->actAs($this->a, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $p['upload_id'], 'expense_id' => $expense])
            ->assertOk()->assertJsonPath('data.mime_type', 'application/pdf');
    }

    public function test_an_expired_upload_cannot_be_confirmed(): void
    {
        $expense = $this->expenseFor($this->a, $this->ca);
        $p = $this->presign($this->a, $this->ca, 3000)->json('data');
        $this->putTo($p, $this->jpeg(3000));

        Carbon::setTestNow(now()->addMinutes(20));
        $this->actAs($this->a, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $p['upload_id'], 'expense_id' => $expense])
            ->assertStatus(410)->assertJson(['error' => 'upload_expired']);
        Carbon::setTestNow();
    }

    public function test_cross_tenant_denial(): void
    {
        $expenseA = $this->expenseFor($this->a, $this->ca);
        $expenseB = $this->expenseFor($this->b, $this->cb);
        $pa = $this->presign($this->a, $this->ca, 3000)->json('data');
        $this->putTo($pa, $this->jpeg(3000));

        // B cannot confirm A's upload, not even onto B's own expense
        $this->actAs($this->b, $this->cb)->postJson('api/v1/uploads/confirm', ['upload_id' => $pa['upload_id'], 'expense_id' => $expenseB])->assertStatus(404);
        // A cannot attach their upload to B's expense
        $this->actAs($this->a, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $pa['upload_id'], 'expense_id' => $expenseB])->assertStatus(404);
        // a colleague in the same company cannot use someone else's upload either
        $mate = User::create(['email' => 'mate@example.com', 'name' => 'Mate', 'role' => 'admin', 'password' => 'secret-pass-123']);
        $mate->companies()->attach($this->ca->id);
        \Silber\Bouncer\BouncerFacade::scope()->to($this->ca->id);
        $mate->assign('super admin');
        $this->actAs($mate, $this->ca)->postJson('api/v1/uploads/confirm', ['upload_id' => $pa['upload_id'], 'expense_id' => $expenseA])->assertStatus(404);

        // B's keys live under B's prefix
        $pb = $this->presign($this->b, $this->cb, 3000)->json('data');
        $this->assertStringStartsWith('uploads/'.$this->cb->id.'/', DB::table('upload_intents')->where('id', $pb['upload_id'])->value('object_key'));

        $this->assertSame(0, Expense::find($expenseA)->getMedia('receipts')->count());
        $this->assertSame(0, Expense::withoutGlobalScopes()->find($expenseB)->getMedia('receipts')->count());
    }

    public function test_s3_presign_returns_a_short_lived_put_url_under_the_company_prefix(): void
    {
        config([
            'filesystems.disks.r2test' => [
                'driver' => 's3', 'key' => 'AKIATESTKEY', 'secret' => 'test-secret', 'region' => 'auto', 'bucket' => 'pth-test',
                'endpoint' => 'https://acct123.r2.cloudflarestorage.com', 'use_path_style_endpoint' => true, 'root' => 'files',
            ],
            'mobile.uploads.disk' => 'r2test',
        ]);

        $p = $this->presign($this->a, $this->ca, 40000)->assertStatus(201)->json('data');
        $url = parse_url($p['url']);
        parse_str($url['query'], $q);

        $this->assertSame('acct123.r2.cloudflarestorage.com', $url['host']);
        $this->assertStringStartsWith('/pth-test/files/uploads/'.$this->ca->id.'/', $url['path']);
        $this->assertSame('300', $q['X-Amz-Expires']);
        $this->assertArrayHasKey('X-Amz-Signature', $q);
        // content type and size are NOT part of the signature (R2 cannot cap a presigned PUT): confirm re-checks both server-side
        $this->assertSame('host', $q['X-Amz-SignedHeaders']);
        $this->assertStringNotContainsString('test-secret', $p['url']);
        $this->assertSame('image/jpeg', $p['headers']['Content-Type']);
    }

    public function test_local_fallback_is_off_unless_allowed_and_requires_a_valid_signature(): void
    {
        $p = $this->presign($this->a, $this->ca, 1000)->json('data');

        // tampered signature
        $this->call('PUT', $p['url'].'x', [], [], [], ['CONTENT_TYPE' => 'image/jpeg'], $this->jpeg(1000))->assertStatus(403);
        // wrong content type
        $this->putTo($p, $this->jpeg(1000), 'text/plain')->assertStatus(415);

        config(['mobile.uploads.allow_local_driver' => false]);
        $this->putTo($p, $this->jpeg(1000))->assertStatus(404);
        $this->presign($this->a, $this->ca, 1000)->assertStatus(503)->assertJson(['error' => 'uploads_unavailable']);
    }

    public function test_presign_is_rate_limited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->presign($this->a, $this->ca, 1000)->assertStatus(201);
        }
        $this->presign($this->a, $this->ca, 1000)->assertStatus(429);
    }
}
