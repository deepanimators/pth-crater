<?php

namespace Tests\Unit\Modules\Enterprise;

use Crater\Services\Accounting\PostingService;
use Crater\Services\Accounting\PurchasePostingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Modules\Approvals\Mail\ApprovalNotificationMail;
use Modules\Approvals\Services\ApprovalException;
use Modules\Approvals\Services\ApprovalGate;
use Modules\Approvals\Services\ApprovalService;

class ApprovalsTest extends EnterpriseTestCase
{
    /** @var ApprovalService */
    protected $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateModule('Approvals', '2026_12_27_200000_create_approval_tables.php', \CreateApprovalTables::class);
        $this->svc = app(ApprovalService::class);

        Schema::create('user_company', function ($t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->integer('company_id');
        });
        Schema::create('bills', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->integer('vendor_id')->nullable();
            $t->string('bill_number');
            $t->string('vendor_bill_number')->nullable();
            $t->date('bill_date');
            $t->string('status')->default('RECEIVED');
            $t->bigInteger('discount_val')->default(0);
            $t->bigInteger('sub_total')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('total')->default(0);
            $t->decimal('exchange_rate', 15, 6)->default(1);
            $t->integer('creator_id')->nullable();
            $t->timestamps();
        });
        Schema::create('bill_items', function ($t) {
            $t->increments('id');
            $t->integer('bill_id');
            $t->integer('expense_category_id')->nullable();
            $t->integer('account_id')->nullable();
            $t->bigInteger('total')->default(0);
        });
        Schema::create('bill_taxes', function ($t) {
            $t->increments('id');
            $t->integer('bill_id');
            $t->integer('bill_item_id')->nullable();
            $t->string('name')->nullable();
            $t->bigInteger('amount')->default(0);
            $t->boolean('itc_eligible')->default(true);
        });
        Schema::create('expense_categories', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->integer('company_id')->nullable();
        });
        Schema::create('expenses', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->date('expense_date');
            $t->bigInteger('amount');
            $t->bigInteger('base_amount')->nullable();
            $t->decimal('exchange_rate', 15, 6)->default(1);
            $t->integer('expense_category_id')->nullable();
            $t->integer('payment_method_id')->nullable();
            $t->integer('customer_id')->nullable();
            $t->text('notes')->nullable();
            $t->integer('creator_id')->nullable();
        });

        // company 1: owner 1, requester 10, approvers 11 / 12, finance role 13, delegate 14;  company 2: owner 2, finance 21
        $users = [[10, 'Requester', 'requester@c1.test', 'user'], [11, 'Approver A', 'a@c1.test', 'user'], [12, 'Approver B', 'b@c1.test', 'user'],
            [13, 'Finance', 'fin@c1.test', 'finance'], [14, 'Delegate', 'del@c1.test', 'user'], [21, 'Finance 2', 'fin@c2.test', 'finance']];
        foreach ($users as [$id, $name, $email, $role]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $email, 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([[1, 1], [10, 1], [11, 1], [12, 1], [13, 1], [14, 1], [2, 2], [21, 2]] as [$u, $c]) {
            DB::table('user_company')->insert(['user_id' => $u, 'company_id' => $c]);
        }
    }

    protected function rule(array $override = [], int $company = 1): array
    {
        return $this->svc->saveRule($company, 1, $override + [
            'name' => 'Bills over 500', 'document_type' => 'bill', 'min_amount' => 50000, 'mode' => 'sequential',
            'steps' => [['type' => 'user', 'ref' => '11'], ['type' => 'role', 'ref' => 'finance']],
        ]);
    }

    protected function bill(int $total, int $company = 1, int $creator = 10): int
    {
        $id = DB::table('bills')->insertGetId(['company_id' => $company, 'bill_number' => 'BILL-'.uniqid(), 'bill_date' => '2026-05-01', 'status' => 'RECEIVED', 'sub_total' => $total, 'total' => $total, 'creator_id' => $creator, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('bill_items')->insert(['bill_id' => $id, 'total' => $total]);

        return $id;
    }

    protected function sync(int $billId, int $company = 1): string
    {
        return app(PurchasePostingService::class)->syncBill($billId, $company);
    }

    protected function journalCount(int $company = 1): int
    {
        return $this->liveJournal($company)->count();
    }

    // ------------------------------------------------------------------------------------------

    public function test_rule_selection_uses_the_most_specific_band_and_company()
    {
        $this->rule(['name' => 'Small', 'min_amount' => 10000, 'max_amount' => 49999, 'mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '12']]]);
        $big = $this->rule(['name' => 'Big']);

        $this->assertNull($this->svc->ruleFor(1, 'bill', 9999));
        $this->assertSame('Small', $this->svc->ruleFor(1, 'bill', 20000)->name);
        $this->assertSame($big['id'], (int) $this->svc->ruleFor(1, 'bill', 50000)->id);
        $this->assertNull($this->svc->ruleFor(1, 'expense', 99999999));      // other document type
        $this->assertNull($this->svc->ruleFor(2, 'bill', 99999999));         // other company
        $this->assertSame([[1, 'user'], [2, 'role']], array_map(function ($s) {
            return [$s['step_no'], $s['approver_type']];
        }, $big['steps']));
    }

    public function test_rule_validation_rejects_bad_bands_and_foreign_users()
    {
        foreach ([['min_amount' => 500, 'max_amount' => 100], ['document_type' => 'invoice'], ['steps' => []], ['steps' => [['type' => 'user', 'ref' => '2']]]] as $bad) {
            try {
                $this->rule($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (ApprovalException $e) {
                $this->assertSame(422, $e->getCode());
            }
        }
    }

    public function test_bill_below_threshold_posts_above_threshold_waits_for_approval_and_then_posts_once()
    {
        $this->rule();

        $small = $this->bill(40000);
        $this->assertSame('posted', $this->sync($small));

        $big = $this->bill(120000);
        $this->assertSame('pending_approval', $this->sync($big));
        $this->assertSame(1, $this->journalCount());                                   // only the small bill
        $req = $this->svc->current(1, 'bill', $big);
        $this->assertSame(['pending', 1], [$req->status, (int) $req->current_step]);
        $this->assertSame('pending_approval', $this->sync($big));                       // re-sync never posts or duplicates
        $this->assertSame(1, DB::table('approval_requests')->count());

        $this->svc->approve(1, $req->id, 11, 'ok by A');
        $this->assertSame('pending_approval', $this->sync($big));                       // step 2 still open
        $this->svc->approve(1, $req->id, 13, 'ok by finance');

        $this->assertSame('approved', $this->svc->find(1, $req->id)->status);
        $this->assertSame(2, $this->journalCount());                                   // released into the ledger
        $this->assertSame('posted', $this->sync($big));
        $this->assertSame(2, $this->journalCount());                                   // idempotent
        [$d, $c] = $this->balanceOf(1);
        $this->assertSame($d, $c);
        $this->assertSame(160000, $d);

        // editing the amount after approval needs a new approval and pulls the bill out of the ledger again
        DB::table('bills')->where('id', $big)->update(['total' => 130000, 'sub_total' => 130000]);
        DB::table('bill_items')->where('bill_id', $big)->update(['total' => 130000]);
        $this->assertSame('pending_approval', $this->sync($big));
        $this->assertSame(1, $this->journalCount());
        $this->assertSame('superseded', $this->svc->find(1, $req->id)->status);
        $this->assertSame('pending', $this->svc->current(1, 'bill', $big)->status);
    }

    public function test_sequential_order_roles_and_segregation_of_duties()
    {
        $this->rule();
        $bill = $this->bill(100000);
        $this->sync($bill);
        $req = $this->svc->current(1, 'bill', $bill);

        foreach ([[13, 'not an approver'], [10, 'not an approver'], [12, 'not an approver']] as [$user]) {   // finance is step 2; others never
            try {
                $this->svc->approve(1, $req->id, $user);
                $this->fail("user $user approved out of turn");
            } catch (ApprovalException $e) {
                $this->assertSame(403, $e->getCode());
            }
        }

        $this->svc->approve(1, $req->id, 11);
        try {
            $this->svc->approve(1, $req->id, 11);          // A again at step 2: not finance
            $this->fail('double approval');
        } catch (ApprovalException $e) {
            $this->assertSame(403, $e->getCode());
        }

        // a second rule where one person is listed on both steps: still cannot approve twice
        $this->svc->saveRule(1, 1, ['name' => 'Exp', 'document_type' => 'expense', 'min_amount' => 1, 'steps' => [['type' => 'user', 'ref' => '11'], ['type' => 'user', 'ref' => '11']]]);
        $r2 = $this->svc->submit(1, 'expense', 77, 5000, 10);
        $this->svc->approve(1, $r2->id, 11);
        $this->expectException(ApprovalException::class);
        $this->expectExceptionMessage('already approved');
        $this->svc->approve(1, $r2->id, 11);
    }

    public function test_any_of_mode_needs_a_single_approval()
    {
        $this->rule(['mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '11'], ['type' => 'user', 'ref' => '12']]]);
        $bill = $this->bill(100000);
        $this->sync($bill);
        $req = $this->svc->current(1, 'bill', $bill);
        $this->assertSame(1, (int) $req->total_steps);

        $this->svc->approve(1, $req->id, 12);
        $this->assertSame('approved', $this->svc->find(1, $req->id)->status);
        $this->assertSame('posted', $this->sync($bill));
    }

    public function test_rejection_needs_a_comment_blocks_posting_and_can_be_resubmitted()
    {
        $this->rule(['mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '11']]]);
        $bill = $this->bill(100000);
        $this->sync($bill);
        $req = $this->svc->current(1, 'bill', $bill);

        try {
            $this->svc->reject(1, $req->id, 11, '  ');
            $this->fail('reject without a reason');
        } catch (ApprovalException $e) {
            $this->assertSame(422, $e->getCode());
        }

        $this->svc->reject(1, $req->id, 11, 'Wrong vendor');
        $this->assertSame('pending_approval', $this->sync($bill));        // rejected + same amount = stays blocked
        $this->assertSame(0, $this->journalCount());
        $this->assertSame(1, DB::table('approval_requests')->count());

        try {
            $this->svc->approve(1, $req->id, 11);
            $this->fail('decided request changed');
        } catch (ApprovalException $e) {
            $this->assertStringContainsString('already rejected', $e->getMessage());
        }

        $again = $this->svc->submit(1, 'bill', $bill, 100000, 10);        // explicit resubmission
        $this->assertNotSame((int) $req->id, (int) $again->id);
        $this->svc->approve(1, $again->id, 11);
        $this->assertSame('posted', $this->sync($bill));
    }

    public function test_no_self_approval_by_default_and_optional_per_rule()
    {
        $this->rule(['mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '11']]]);
        $bill = $this->bill(100000, 1, 11);                               // requester IS the approver
        $this->sync($bill);
        $req = $this->svc->current(1, 'bill', $bill);

        try {
            $this->svc->approve(1, $req->id, 11);
            $this->fail('self approval allowed');
        } catch (ApprovalException $e) {
            $this->assertStringContainsString('cannot approve a request you submitted', $e->getMessage());
        }

        $this->rule(['name' => 'self ok', 'document_type' => 'expense', 'min_amount' => 1, 'allow_self_approval' => true, 'mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '11']]]);
        $r = $this->svc->submit(1, 'expense', 5, 1000, 11);
        $this->assertSame('approved', $this->svc->approve(1, $r->id, 11)->status);
    }

    public function test_delegation_lets_a_delegate_act_inside_the_window_and_is_recorded()
    {
        $this->rule(['mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '11']]]);
        $bill = $this->bill(100000);
        $this->sync($bill);
        $req = $this->svc->current(1, 'bill', $bill);

        try {
            $this->svc->approve(1, $req->id, 14);                          // no delegation yet
            $this->fail('unauthorised');
        } catch (ApprovalException $e) {
            $this->assertSame(403, $e->getCode());
        }

        try {
            $this->svc->delegate(1, 12, 11, 14, now()->subHour()->toDateTimeString(), now()->addDay()->toDateTimeString());   // 12 cannot delegate 11's approvals
            $this->fail('delegated someone else approvals');
        } catch (ApprovalException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $expired = $this->svc->delegate(1, 11, 11, 14, now()->subDays(3)->toDateTimeString(), now()->subDay()->toDateTimeString());
        try {
            $this->svc->approve(1, $req->id, 14);                          // expired window
            $this->fail('expired delegation honoured');
        } catch (ApprovalException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $id = $this->svc->delegate(1, 11, 11, 14, now()->subHour()->toDateTimeString(), now()->addDay()->toDateTimeString());
        $this->svc->revokeDelegation(1, 11, $id);
        try {
            $this->svc->approve(1, $req->id, 14);                          // revoked
            $this->fail('revoked delegation honoured');
        } catch (ApprovalException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $this->svc->delegate(1, 11, 11, 14, now()->subHour()->toDateTimeString(), now()->addDay()->toDateTimeString());
        $this->svc->approve(1, $req->id, 14, 'covering for A');
        $this->assertSame('approved', $this->svc->find(1, $req->id)->status);

        $action = collect($this->svc->trail(1, $req->id))->firstWhere('action', 'approve');
        $this->assertSame([14, 11], [(int) $action['actor_id'], (int) $action['on_behalf_of']]);
        $this->assertNotNull($expired);
    }

    public function test_comments_cancel_and_the_full_audit_trail()
    {
        $this->rule(['mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '11']]]);
        $bill = $this->bill(100000);
        $this->sync($bill);
        $req = $this->svc->current(1, 'bill', $bill);

        $this->svc->comment(1, $req->id, 10, 'Invoice attached');
        $this->svc->comment(1, $req->id, 11, 'Looks fine');
        try {
            $this->svc->comment(1, $req->id, 14, 'let me in');             // uninvolved
            $this->fail('outsider commented');
        } catch (ApprovalException $e) {
            $this->assertSame(403, $e->getCode());
        }
        try {
            $this->svc->cancel(1, $req->id, 12);                           // not requester / owner
            $this->fail('outsider cancelled');
        } catch (ApprovalException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $this->svc->approve(1, $req->id, 11);
        $this->assertSame(['submit', 'comment', 'comment', 'approve', 'release'], array_column($this->svc->trail(1, $req->id), 'action'));

        $b2 = $this->bill(100000);
        $this->sync($b2);
        $cancelled = $this->svc->cancel(1, $this->svc->current(1, 'bill', $b2)->id, 10);
        $this->assertSame('cancelled', $cancelled->status);
    }

    public function test_notifications_go_to_current_approvers_then_the_requester_only()
    {
        Mail::fake();
        $this->rule();
        $bill = $this->bill(100000);
        $this->sync($bill);
        $req = $this->svc->current(1, 'bill', $bill);

        Mail::assertSent(ApprovalNotificationMail::class, 1);
        Mail::assertSent(ApprovalNotificationMail::class, function ($m) {
            return $m->hasTo('a@c1.test') && strpos($m->subjectLine, 'Approval needed') === 0;
        });

        $this->svc->approve(1, $req->id, 11);                               // step 2 -> finance role (user 13 only; 21 belongs to company 2)
        Mail::assertSent(ApprovalNotificationMail::class, function ($m) {
            return $m->hasTo('fin@c1.test');
        });
        Mail::assertNotSent(ApprovalNotificationMail::class, function ($m) {
            return $m->hasTo('fin@c2.test') || $m->hasTo('b@c1.test');
        });

        $this->svc->approve(1, $req->id, 13);
        Mail::assertSent(ApprovalNotificationMail::class, function ($m) {
            return $m->hasTo('requester@c1.test') && strpos($m->subjectLine, 'approved') !== false;
        });
    }

    public function test_manual_journal_entries_are_parked_and_posted_on_approval()
    {
        $this->svc->saveRule(1, 1, ['name' => 'JE', 'document_type' => 'journal_entry', 'min_amount' => 100000, 'mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '11']]]);
        $a1100 = $this->ledgerIds[1]['1100'];
        $a5900 = $this->ledgerIds[1]['5900'];
        $entry = fn (int $amount) => ['date' => '2026-05-02', 'memo' => 'Accrual', 'creator_id' => 10, 'lines' => [['account_id' => $a5900, 'debit' => $amount], ['account_id' => $a1100, 'credit' => $amount]]];

        $this->assertNull(ApprovalGate::holdJournal(1, 10, $entry(50000)));    // below threshold: post directly
        $id = ApprovalGate::holdJournal(1, 10, $entry(150000));
        $this->assertNotNull($id);
        $this->assertSame(0, $this->journalCount());

        $approved = $this->svc->approve(1, $id, 11);
        $this->assertSame('approved', $approved->status);
        $this->assertSame(1, $this->journalCount());
        $je = DB::table('journal_entries')->first();
        $this->assertSame([150000, 150000, 'manual', 10], [(int) $je->total_debit, (int) $je->total_credit, $je->source_type, (int) $je->creator_id]);
        $this->assertSame((int) $je->id, (int) $approved->result_ref);

        // an invalid (unbalanced) parked entry fails on approval and stays pending - nothing half-posted
        $bad = $entry(200000);
        $bad['lines'][1]['credit'] = 190000;
        $badId = ApprovalGate::holdJournal(1, 10, $bad);
        try {
            $this->svc->approve(1, $badId, 11);
            $this->fail('unbalanced entry posted');
        } catch (ApprovalException $e) {
            $this->assertStringContainsString('not balanced', $e->getMessage());
        }
        $this->assertSame('pending', $this->svc->find(1, $badId)->status);
        $this->assertSame(1, $this->journalCount());
    }

    public function test_expenses_are_gated_too()
    {
        $this->svc->saveRule(1, 1, ['name' => 'Exp', 'document_type' => 'expense', 'min_amount' => 100000, 'mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '12']]]);
        $mk = function (int $amount) {
            return DB::table('expenses')->insertGetId(['company_id' => 1, 'expense_date' => '2026-05-03', 'amount' => $amount, 'creator_id' => 10]);
        };
        $posting = app(PostingService::class);

        $this->assertSame('posted', $posting->syncExpense($mk(20000), 1));
        $big = $mk(300000);
        $this->assertSame('pending_approval', $posting->syncExpense($big, 1));
        $this->assertSame(1, $this->journalCount());

        $this->svc->approve(1, $this->svc->current(1, 'expense', $big)->id, 12);
        $this->assertSame(2, $this->journalCount());
        [$d, $c] = $this->balanceOf(1);
        $this->assertSame($d, $c);
    }

    public function test_bulk_backfill_path_honours_the_approval_gate()
    {
        $this->svc->saveRule(1, 1, ['name' => 'Exp', 'document_type' => 'expense', 'min_amount' => 100000, 'mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '12']]]);
        $mk = function (int $amount) {
            return DB::table('expenses')->insertGetId(['company_id' => 1, 'expense_date' => '2026-05-03', 'amount' => $amount, 'creator_id' => 10]);
        };
        $small = $mk(20000);
        $big = $mk(300000);
        $entry = function (int $a) {
            return ['date' => '2026-05-03', 'memo' => 'x', 'lines' => [['account_code' => '5000', 'debit' => $a], ['account_code' => '1110', 'credit' => $a]]];
        };
        $items = [
            ['source_type' => 'expense', 'source_id' => $small, 'entry' => $entry(20000)],
            ['source_type' => 'expense', 'source_id' => $big, 'entry' => $entry(300000)],
        ];

        $gated = app(PostingService::class)->gateByApprovals(1, $items);
        $this->assertNotNull($gated[0]['entry']);
        $this->assertNull($gated[1]['entry']);                                   // held, not posted
        $this->assertSame('pending', $this->svc->current(1, 'expense', $big)->status);

        $this->svc->approve(1, $this->svc->current(1, 'expense', $big)->id, 12);
        $this->assertNotNull(app(PostingService::class)->gateByApprovals(1, $items)[1]['entry']);   // approved: passes
        $this->assertNotNull(app(PostingService::class)->gateByApprovals(3, [$items[1]])[0]['entry']); // unlicensed company: never gated
    }

    public function test_tenants_are_isolated_and_unlicensed_companies_are_never_gated()
    {
        $this->rule();                                                      // company 1 only
        $b2 = $this->bill(900000, 2, 21);
        $this->assertSame('posted', $this->sync($b2, 2));                   // company 2 has no rule: unaffected by company 1's
        $this->assertSame(0, DB::table('approval_requests')->where('company_id', 2)->count());

        $bill = $this->bill(100000);
        $this->sync($bill);
        $req = $this->svc->current(1, 'bill', $bill);

        // company 2 users (even a 'finance' role holder or its owner) can neither see nor decide company 1 requests
        foreach ([21, 2] as $user) {
            try {
                $this->svc->approve(2, $req->id, $user);
                $this->fail('cross-tenant approve');
            } catch (ApprovalException $e) {
                $this->assertSame(404, $e->getCode());
            }
        }
        $this->assertSame([], $this->svc->visibleTo(2, 2));
        $own = $this->createOwnRequestInCompany2();
        $this->assertNotEmpty($this->svc->trail(2, $own));                 // its own trail is visible, company 1's is not (below)
        $this->expectException(ApprovalException::class);
        $this->svc->trail(2, $req->id);
    }

    protected function createOwnRequestInCompany2(): int
    {
        $this->rule(['document_type' => 'expense', 'min_amount' => 1, 'steps' => [['type' => 'role', 'ref' => 'finance']]], 2);

        return (int) $this->svc->submit(2, 'expense', 1, 100, 21)->id;
    }

    public function test_gate_is_inactive_for_unlicensed_company_even_with_rules_present()
    {
        DB::table('approval_rules')->insert(['company_id' => 3, 'name' => 'x', 'document_type' => 'bill', 'min_amount' => 0, 'mode' => 'any_of', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue(ApprovalGate::allowsPosting(3, 'bill', 1, 999999999, 3));
        $this->assertFalse(ApprovalGate::active(3));
        $this->assertSame(0, DB::table('approval_requests')->count());
    }

    public function test_http_endpoints_enforce_owner_only_rules_involvement_and_company()
    {
        Route::middleware('api')->prefix('api/v1')->group(base_path('Modules/Approvals/routes.php'));
        $as = function (int $userId, int $company) {
            return $this->actingAs(\Crater\Models\User::find($userId))->withHeaders(['company' => (string) $company]);
        };

        $payload = ['name' => 'API rule', 'document_type' => 'bill', 'min_amount' => 50000, 'mode' => 'any_of', 'steps' => [['type' => 'user', 'ref' => '11']]];
        $as(10, 1)->postJson('/api/v1/approvals/rules', $payload)->assertStatus(403);                // requester is not the owner
        $as(1, 1)->postJson('/api/v1/approvals/rules', $payload)->assertStatus(201)->assertJsonPath('document_type', 'bill');
        $as(3, 3)->postJson('/api/v1/approvals/rules', $payload)->assertStatus(402);                 // unlicensed

        $bill = $this->bill(100000);
        $this->sync($bill);
        $id = $this->svc->current(1, 'bill', $bill)->id;

        $as(12, 1)->getJson("/api/v1/approvals/requests/$id")->assertStatus(404);                    // uninvolved = not found
        $as(10, 1)->getJson("/api/v1/approvals/requests/$id")->assertOk()->assertJsonPath('request.status', 'pending');
        $as(2, 2)->getJson("/api/v1/approvals/requests/$id")->assertStatus(404);                     // other tenant
        $as(10, 1)->postJson("/api/v1/approvals/requests/$id/approve")->assertStatus(403);           // requester cannot approve
        $as(11, 1)->postJson("/api/v1/approvals/requests/$id/comments", ['comment' => 'checking'])->assertOk();
        $as(11, 1)->postJson("/api/v1/approvals/requests/$id/approve", ['comment' => 'ok'])->assertOk()->assertJsonPath('request.status', 'approved');
        $this->assertSame('posted', $this->sync($bill));

        // resubmission endpoint: below any rule -> not required
        $small = $this->bill(1000);
        $as(10, 1)->postJson('/api/v1/approvals/requests', ['document_type' => 'bill', 'document_id' => $small])->assertStatus(201)->assertJsonPath('required', false);
        $as(10, 2)->postJson('/api/v1/approvals/requests', ['document_type' => 'bill', 'document_id' => $bill])->assertStatus(404);   // bill of company 1 via company 2
    }

    // ---------------------------------------------------------------------------------- mobile push (approval requested)

    protected function pushTokens(): void
    {
        require_once base_path('database/migrations/2026_12_31_000100_create_device_tokens_and_push_tickets.php');
        (new \CreateDeviceTokensAndPushTickets())->up();
        foreach ([[11, 'AAAAAAAAAA'], [10, 'BBBBBBBBBB'], [21, 'CCCCCCCCCC']] as [$user, $suffix]) {
            DB::table('device_tokens')->insert(['user_id' => $user, 'platform' => 'ios', 'token' => "ExponentPushToken[$suffix]", 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_a_new_approval_request_pushes_to_its_approvers_only_when_enabled()
    {
        $this->pushTokens();
        \Illuminate\Support\Facades\Http::fake(['exp.host/*' => \Illuminate\Support\Facades\Http::response(['data' => [['status' => 'ok', 'id' => 'tkt-1']]])]);
        $this->rule();

        // disabled (default): nothing leaves the server
        $this->sync($this->bill(100000));
        \Illuminate\Support\Facades\Http::assertNothingSent();

        config(['mobile.push.enabled' => true]);
        $bill = $this->bill(100000);
        $this->sync($bill);

        \Illuminate\Support\Facades\Http::assertSentCount(1);
        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            $m = $request->data();

            return $request->url() === 'https://exp.host/--/api/v2/push/send' && count($m) === 1
                && $m[0]['to'] === 'ExponentPushToken[AAAAAAAAAA]'      // approver 11 only: not the requester, not another tenant's finance user
                && $m[0]['title'] === 'Approval needed' && $m[0]['data']['type'] === 'approval.requested' && $m[0]['data']['company_id'] === 1;
        });
        $this->assertSame(1, DB::table('push_tickets')->count());
    }

    public function test_push_is_skipped_for_a_company_without_the_approvals_licence()
    {
        $this->pushTokens();
        config(['mobile.push.enabled' => true]);
        \Illuminate\Support\Facades\Http::fake();

        \Crater\Services\Push\PushEvents::approvalRequested(3, 1, [11], 'Bill of 1.00');

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }
}
