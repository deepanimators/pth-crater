<?php

namespace Tests\Feature\Api;

use Carbon\Carbon;
use Crater\Mail\AccountDeletionMail;
use Crater\Models\AccountDeletionRequest;
use Crater\Models\User;
use Crater\Models\UserMfa;
use Crater\Support\Security\Totp;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** In-app account deletion + personal data export (Apple 5.1.1(v) / Google Play). */
class AccountDeletionApiTest extends ApiTestCase
{
    private $owner;
    private $company;
    private $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mobile.account_deletion.grace_days' => 14]);

        $this->owner = User::find(1);
        $this->company = $this->owner->companies()->first();
        $this->member = User::create(['email' => 'member@example.com', 'name' => 'Member One', 'role' => 'admin', 'password' => 'secret-pass-123', 'phone' => '+911234567890']);
        $this->member->companies()->attach($this->company->id);
    }

    private function asMember()
    {
        return $this->actAs($this->member, $this->company);
    }

    public function test_guests_are_rejected(): void
    {
        $this->getJson('api/v1/me/export')->assertStatus(401);
        $this->getJson('api/v1/me/delete-request')->assertStatus(401);
        $this->postJson('api/v1/me/delete-request', ['password' => 'x'])->assertStatus(401);
        $this->postJson('api/v1/me/delete-request/cancel')->assertStatus(401);
    }

    public function test_password_is_required_and_checked(): void
    {
        $this->asMember()->postJson('api/v1/me/delete-request', [])->assertStatus(422);
        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'wrong'])
            ->assertStatus(422)->assertJson(['error' => 'invalid_password']);

        $this->assertSame(0, AccountDeletionRequest::count());
        $this->assertNotNull($this->member->fresh()->email);
    }

    public function test_request_schedules_deletion_sends_confirmation_and_is_idempotent(): void
    {
        $r = $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123'])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending')->assertJsonPath('data.already_requested', false);

        $scheduled = Carbon::parse($r->json('data.scheduled_for'));
        $this->assertEqualsWithDelta(14, now()->diffInDays($scheduled), 1);
        Mail::assertSent(AccountDeletionMail::class, function ($m) {
            return $m->hasTo('member@example.com') && strpos($m->body, 'will be erased') !== false;
        });

        // the account still works during the grace period
        $this->asMember()->getJson('api/v1/me/delete-request')->assertOk()->assertJsonPath('data.status', 'pending');

        // repeating the request does not create a second row or a second e-mail
        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123'])
            ->assertStatus(200)->assertJsonPath('data.already_requested', true);
        $this->assertSame(1, AccountDeletionRequest::count());
        Mail::assertSent(AccountDeletionMail::class, 1);
    }

    public function test_owner_of_a_company_gets_a_409_with_blockers(): void
    {
        $other = $this->member;
        $res = $this->actAs($this->owner, $this->company)->postJson('api/v1/me/delete-request', ['password' => 'crater@123'])
            ->assertStatus(409)->assertJson(['error' => 'account_deletion_blocked']);

        $b = $res->json('blockers.0');
        $this->assertSame('owned_company', $b['type']);
        $this->assertSame($this->company->id, $b['company_id']);
        $this->assertContains('transfer_ownership', $b['resolutions']); // another member exists
        $this->assertSame(0, AccountDeletionRequest::count());
        $this->assertNotNull($other->fresh()->email);
    }

    public function test_sole_member_of_only_company_is_told_to_contact_support(): void
    {
        [$solo] = $this->makeTenant('Solo Co', 'solo@example.com');
        $res = $this->actAs($solo, $solo->companies()->first())->postJson('api/v1/me/delete-request', ['password' => 'crater@123'])
            ->assertStatus(409);
        $this->assertSame(['contact_support'], $res->json('blockers.0.resolutions'));
    }

    public function test_cancel(): void
    {
        $this->asMember()->postJson('api/v1/me/delete-request/cancel')->assertStatus(404)->assertJson(['error' => 'no_pending_request']);

        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123'])->assertStatus(202);
        $this->asMember()->postJson('api/v1/me/delete-request/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertNull((new \Crater\Services\Account\AccountDeletionService())->pending($this->member->id));
        Mail::assertSent(AccountDeletionMail::class, 2); // requested + cancelled

        // a cancelled request is never executed
        Carbon::setTestNow(now()->addDays(30));
        $this->artisan('account:process-deletions')->assertExitCode(0);
        Carbon::setTestNow();
        $this->assertSame('member@example.com', $this->member->fresh()->email);
    }

    public function test_totp_is_required_when_mfa_is_enrolled(): void
    {
        $secret = Totp::generateSecret();
        UserMfa::create(['user_id' => $this->member->id, 'secret' => Crypt::encryptString($secret), 'confirmed_at' => now()]);

        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123'])
            ->assertStatus(422)->assertJson(['error' => 'mfa_required']);
        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123', 'otp' => '000000'])
            ->assertStatus(422)->assertJson(['error' => 'invalid_otp']);
        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123', 'otp' => Totp::code($secret, Totp::currentStep())])
            ->assertStatus(202);
    }

    public function test_after_the_grace_period_the_account_is_anonymised_and_the_books_stay(): void
    {
        $this->member->createToken('phone');
        DB::table('device_tokens')->insert(['user_id' => $this->member->id, 'company_id' => $this->company->id, 'platform' => 'ios',
            'token' => 'ExponentPushToken[abcdefgh12345678]', 'created_at' => now(), 'updated_at' => now()]);
        $customerId = DB::table('customers')->insertGetId(['name' => 'Kept Customer', 'company_id' => $this->company->id, 'creator_id' => $this->member->id,
            'created_at' => now(), 'updated_at' => now()]);
        $auditBefore = DB::table('audit_logs')->count();

        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123'])->assertStatus(202);
        $this->artisan('account:process-deletions')->assertExitCode(0); // not due yet
        $this->assertSame('member@example.com', $this->member->fresh()->email);

        Carbon::setTestNow(now()->addDays(15));
        $this->artisan('account:process-deletions')->assertExitCode(0);
        Carbon::setTestNow();

        $u = DB::table('users')->where('id', $this->member->id)->first();
        $this->assertSame('Deleted user #'.$this->member->id, $u->name);
        $this->assertNull($u->email);
        $this->assertNull($u->phone);
        $this->assertNull($u->password);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->member->id)->count());
        $this->assertSame(0, DB::table('device_tokens')->where('user_id', $this->member->id)->count());
        $this->assertSame(0, DB::table('user_company')->where('user_id', $this->member->id)->count());

        // books and audit trail stay: the customer row still points at the (anonymised) creator; audit rows were only appended to
        $this->assertSame($this->member->id, (int) DB::table('customers')->where('id', $customerId)->value('creator_id'));
        $this->assertGreaterThanOrEqual($auditBefore, DB::table('audit_logs')->count());
        $this->assertSame('completed', AccountDeletionRequest::first()->status);
        Mail::assertSent(AccountDeletionMail::class, function ($m) {
            return $m->hasTo('member@example.com') && strpos($m->subjectLine, 'was deleted') !== false;
        });
    }

    public function test_immediate_erasure_when_grace_is_zero(): void
    {
        config(['mobile.account_deletion.grace_days' => 0]);
        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123'])->assertStatus(202)->assertJsonPath('data.status', 'completed');
        $this->assertNull(DB::table('users')->where('id', $this->member->id)->value('email'));
    }

    public function test_a_user_who_became_owner_during_the_grace_period_is_not_erased(): void
    {
        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123'])->assertStatus(202);
        DB::table('companies')->where('id', $this->company->id)->update(['owner_id' => $this->member->id]);

        Carbon::setTestNow(now()->addDays(15));
        $this->artisan('account:process-deletions')->assertExitCode(0);
        Carbon::setTestNow();

        $this->assertSame('blocked', AccountDeletionRequest::first()->status);
        $this->assertSame('member@example.com', $this->member->fresh()->email);
    }

    public function test_each_company_privacy_register_records_the_erasure(): void
    {
        include_once base_path('Modules/Privacy/Database/Migrations/2026_12_27_110000_create_privacy_module_tables.php');
        (new \CreatePrivacyModuleTables())->up();

        config(['mobile.account_deletion.grace_days' => 0]);
        $this->asMember()->postJson('api/v1/me/delete-request', ['password' => 'secret-pass-123'])->assertStatus(202);

        $row = DB::table('privacy_requests')->where('company_id', $this->company->id)->where('subject_type', 'user')->where('subject_id', $this->member->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('ERASURE', $row->type);
        $this->assertSame('completed', $row->status);
        $this->assertStringNotContainsString('member@example.com', json_encode($row));
    }

    public function test_export_contains_own_data_only_and_no_secrets(): void
    {
        $this->member->createToken('phone');
        DB::table('device_tokens')->insert(['user_id' => $this->member->id, 'company_id' => $this->company->id, 'platform' => 'android',
            'token' => 'ExponentPushToken[zzzzzzzz99999999]', 'app_version' => '6.0.3', 'created_at' => now(), 'updated_at' => now()]);
        [$b] = $this->makeTenant('Tenant B Co', 'b-owner@example.com');

        $res = $this->asMember()->getJson('api/v1/me/export')->assertOk();
        $res->assertHeader('Content-Disposition');
        $json = $res->json();

        $this->assertSame('member@example.com', $json['profile']['email']);
        $this->assertSame([$this->company->id], array_column($json['companies'], 'id'));
        $this->assertSame('android', $json['devices'][0]['platform']);
        $this->assertSame(1, count($json['sessions']));

        $raw = $res->getContent();
        foreach (['secret-pass-123', 'password', 'ExponentPushToken', 'b-owner@example.com', 'Tenant B Co'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $raw, $forbidden);
        }

        // another user's export never contains this member
        $other = $this->actAs($b, $b->companies()->first())->getJson('api/v1/me/export')->assertOk()->getContent();
        $this->assertStringNotContainsString('member@example.com', $other);
        $this->assertStringNotContainsString('Member One', $other);
    }

    public function test_export_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->asMember()->getJson('api/v1/me/export')->assertOk();
        }
        $this->asMember()->getJson('api/v1/me/export')->assertStatus(429);
    }
}
