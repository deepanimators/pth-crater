<?php

namespace Tests\Unit\Generated;

use Crater\Events\ModuleDisabledEvent;
use Crater\Events\ModuleEnabledEvent;
use Crater\Events\ModuleInstalledEvent;
use Crater\Events\UpdateFinished;
use Crater\Jobs\GenerateEstimatePdfJob;
use Crater\Jobs\GenerateInvoicePdfJob;
use Crater\Jobs\GeneratePaymentPdfJob;
use Crater\Listeners\Updates\Listener;
use Crater\Mail\TestMail;
use Crater\Models\Company;
use Crater\Models\Invoice;
use Crater\Models\User;
use Crater\Notifications\CustomerMailResetPasswordNotification;
use Crater\Notifications\MailResetPasswordNotification;
use Crater\Policies\InvoicePolicy;
use Crater\Policies\ModulesPolicy;
use Crater\Policies\OwnerPolicy;
use Illuminate\Support\Facades\Mail;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Support\SqliteTestCase;

/** Covers Policies (owner + Bouncer based), Events, Jobs, Listener base, Mail, Notifications */
class PoliciesAndEventsTest extends SqliteTestCase
{
    private function ownerAndCompany(): array
    {
        $uid = $this->row('users', ['name' => 'Owner', 'email' => 'o@x.com', 'password' => 'x']);
        $cid = $this->row('companies', ['name' => 'Co', 'slug' => 'co', 'owner_id' => $uid]);
        $this->row('user_company', ['user_id' => $uid, 'company_id' => $cid]);
        $other = $this->row('users', ['name' => 'Other', 'email' => 'p@x.com', 'password' => 'x']);

        return [User::find($uid), $cid, User::find($other)];
    }

    public function test_owner_and_module_policies_follow_company_owner(): void
    {
        [$owner, $cid, $other] = $this->ownerAndCompany();
        request()->headers->set('company', (string) $cid);
        $this->assertTrue((new OwnerPolicy())->managedByOwner($owner));
        $this->assertFalse((new OwnerPolicy())->managedByOwner($other));
        $this->assertTrue((new ModulesPolicy())->manageModules($owner));
        $this->assertFalse((new ModulesPolicy())->manageModules($other));
    }

    public function test_invoice_policy_requires_ability_and_company_membership(): void
    {
        [$owner, $cid, $other] = $this->ownerAndCompany();
        $inv = new Invoice(['company_id' => $cid, 'status' => 'DRAFT', 'paid_status' => 'UNPAID']);
        $inv->id = 1;
        $p = new InvoicePolicy();

        \Auth::setUser($owner);
        $this->assertFalse($p->viewAny($owner), 'no ability granted');
        $this->assertFalse($p->create($owner));

        Bouncer::allow($owner)->to('create-invoice', Invoice::class);
        Bouncer::allow($owner)->to('view-invoice', Invoice::class);
        Bouncer::allow($owner)->to('edit-invoice', Invoice::class);
        Bouncer::refresh();
        $this->assertTrue($p->create($owner));
        $this->assertTrue($p->viewAny($owner));
        $this->assertTrue($p->view($owner, $inv));
        $this->assertTrue($p->update($owner, $inv));
        $this->assertFalse($p->delete($owner, $inv), 'delete-invoice not granted');

        $foreign = new Invoice(['company_id' => $cid + 99, 'status' => 'DRAFT']);
        $foreign->id = 2;
        $this->assertFalse($p->view($owner, $foreign), 'tenant isolation: not a member of that company');
    }

    public function test_events_carry_payloads(): void
    {
        $e = new UpdateFinished('1.0.0', '2.0.0');
        $this->assertSame(['1.0.0', '2.0.0'], [$e->old, $e->new]);
        foreach ([ModuleEnabledEvent::class, ModuleDisabledEvent::class, ModuleInstalledEvent::class] as $cls) {
            $this->assertSame('blog', (new $cls('blog'))->module);
        }
    }

    public function test_update_listener_base_version_gate(): void
    {
        $l = new class() extends Listener {
            public const VERSION = '2.0.0';

            public function fired($e)
            {
                return $this->isListenerFired($e);
            }
        };
        $this->assertTrue($l->fired(new UpdateFinished('2.0.0', '2.1.0')), 'same version already applied');
        $this->assertTrue($l->fired(new UpdateFinished('3.0.0', '3.1.0')));
        $this->assertFalse($l->fired(new UpdateFinished('1.9.0', '2.0.0')), 'upgrading past VERSION must run');
    }

    public function test_pdf_jobs_call_generate_pdf_with_document_number(): void
    {
        $inv = \Mockery::mock(Invoice::class)->makePartial();
        $inv->invoice_number = 'INV-000001';
        $inv->shouldReceive('generatePDF')->once()->with('invoice', 'INV-000001', true);
        $this->assertSame(0, (new GenerateInvoicePdfJob($inv, true))->handle());

        $est = \Mockery::mock(\Crater\Models\Estimate::class)->makePartial();
        $est->estimate_number = 'EST-1';
        $est->shouldReceive('generatePDF')->once()->with('estimate', 'EST-1', false);
        $this->assertSame(0, (new GenerateEstimatePdfJob($est))->handle());

        $pay = \Mockery::mock(\Crater\Models\Payment::class)->makePartial();
        $pay->payment_number = 'PAY-1';
        $pay->shouldReceive('generatePDF')->once()->with('payment', 'PAY-1', false);
        $this->assertSame(0, (new GeneratePaymentPdfJob($pay))->handle());
    }

    public function test_test_mail_renders_subject_and_message(): void
    {
        $m = new TestMail('Hello subject', 'Body text here');
        $html = $m->render();
        $this->assertStringContainsString('Test Email from TUC Book', $html);
        $this->assertStringContainsString('Body text here', $html);
        $this->assertStringNotContainsString('Crater', $html);
        Mail::fake();
        Mail::to('a@b.com')->send($m);
        Mail::assertSent(TestMail::class, fn ($mail) => $mail->hasTo('a@b.com') && $mail->subject === 'Hello subject');
    }

    public function test_reset_password_notifications_build_mail_with_link(): void
    {
        foreach ([MailResetPasswordNotification::class, CustomerMailResetPasswordNotification::class] as $cls) {
            $n = new $cls('tok123');
            $notifiable = (object) ['company' => (object) ['slug' => 'acme']];
            $this->assertSame(['mail'], $n->via($notifiable));
            $mail = $n->toMail($notifiable);
            $this->assertNotEmpty($mail->subject);
            $this->assertStringContainsString('tok123', (string) $mail->actionUrl);
            if ($cls === CustomerMailResetPasswordNotification::class) {
                $this->assertStringContainsString('/acme/customer/reset/password/tok123', $mail->actionUrl);
            }
        }
    }
}
