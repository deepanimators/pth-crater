<?php

namespace Tests\Unit\Ledger;

use Crater\Models\JournalEntry;
use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\LedgerService;
use Crater\Services\Accounting\PeriodLock;
use Crater\Services\Accounting\PeriodLockedException;
use Crater\Services\Accounting\PostingOutbox;
use Crater\Services\Accounting\PostingQueue;
use Crater\Services\Accounting\PostingService;
use Crater\Support\RequestMemo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SqliteTestCase;

/**
 * Ledger hardening (P2-1/P2-2) on sqlite :memory:. The journal tables are created here in a minimal portable
 * form because the production migration is Postgres-only. Postgres-only parts (immutability triggers,
 * bulkReplace maintenance flag, pgsql numbering) need the Neon TEST branch: see docs/general-ledger/09-ledger-hardening.md.
 */
class LedgerHardeningTest extends SqliteTestCase
{
    private const CO = 7;

    protected function setUp(): void
    {
        parent::setUp();

        config(['accounting.gate_posting' => false]);

        if (! Schema::hasTable('journal_entries')) {
            Schema::create('journal_entries', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('company_id');
                $t->date('entry_date');
                $t->string('number', 30);
                $t->text('memo')->nullable();
                $t->string('source_type', 30)->nullable();
                $t->unsignedBigInteger('source_id')->nullable();
                $t->string('status', 10)->default('posted');
                $t->unsignedBigInteger('reverses_entry_id')->nullable();
                $t->unsignedInteger('creator_id')->nullable();
                $t->bigInteger('total_debit')->default(0);
                $t->bigInteger('total_credit')->default(0);
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('journal_lines')) {
            Schema::create('journal_lines', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('journal_entry_id');
                $t->unsignedInteger('company_id');
                $t->unsignedBigInteger('account_id');
                $t->bigInteger('debit')->default(0);
                $t->bigInteger('credit')->default(0);
                $t->text('memo')->nullable();
                $t->unsignedBigInteger('customer_id')->nullable();
                $t->smallInteger('line_no')->default(1);
                $t->timestamps();
            });
        }

        foreach (['1200' => 'asset', '4100' => 'income', '2200' => 'liability'] as $code => $type) {
            DB::table('accounts')->insert(['company_id' => self::CO, 'code' => $code, 'name' => 'A'.$code, 'type' => $type, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function setting(string $key, string $value, int $company = self::CO): void
    {
        DB::table('company_settings')->updateOrInsert(['company_id' => $company, 'option' => $key], ['value' => $value]);
        RequestMemo::forget('company_setting.'.$company.'.'.$key);
    }

    private function entry(string $date, int $amount = 1000, string $memo = 'Invoice 1'): array
    {
        return ['date' => $date, 'memo' => $memo, 'lines' => [
            ['account_code' => '1200', 'debit' => $amount, 'credit' => 0],
            ['account_code' => '4100', 'debit' => 0, 'credit' => $amount],
        ]];
    }

    /** net debit of AR over all posted entries */
    private function arBalance(): int
    {
        $ar = DB::table('accounts')->where('company_id', self::CO)->where('code', '1200')->value('id');

        return (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.status', 'posted')->where('journal_lines.account_id', $ar)
            ->selectRaw('coalesce(sum(debit),0) - coalesce(sum(credit),0) as b')->value('b');
    }

    // ---- period lock -------------------------------------------------------------------------

    public function test_lock_comparison_is_inclusive_and_null_safe(): void
    {
        $this->assertTrue(PeriodLock::isLockedAgainst('2026-03-31', '2026-03-31'));
        $this->assertTrue(PeriodLock::isLockedAgainst('2026-03-31', '2026-01-01 10:00:00'));
        $this->assertFalse(PeriodLock::isLockedAgainst('2026-03-31', '2026-04-01'));
        $this->assertFalse(PeriodLock::isLockedAgainst(null, '2020-01-01'));
    }

    public function test_effective_lock_is_the_later_of_soft_and_hard_and_ignores_garbage(): void
    {
        $this->assertNull(PeriodLock::lockedUntil(self::CO));
        $this->setting(PeriodLock::SETTING, '2026-03-31');
        $this->setting(PeriodLock::HARD_SETTING, '2026-06-30');
        $this->assertSame('2026-06-30', PeriodLock::lockedUntil(self::CO));

        $this->setting(PeriodLock::SETTING, 'not-a-date', 8);
        $this->assertNull(PeriodLock::lockedUntil(8), 'a malformed value must not lock everything');
    }

    public function test_post_inside_locked_period_is_rejected_and_after_it_allowed(): void
    {
        $this->setting(PeriodLock::SETTING, '2026-03-31');
        $ledger = new LedgerService();

        try {
            $ledger->post(self::CO, $this->entry('2026-03-15'));
            $this->fail('expected lock');
        } catch (PeriodLockedException $e) {
            $this->assertSame('Period is locked until 31/03/2026', $e->getMessage());
            $this->assertInstanceOf(LedgerException::class, $e, 'controllers map LedgerException to 422');
        }

        $this->assertSame(0, JournalEntry::count());
        $this->assertSame('JE-000001', $ledger->post(self::CO, $this->entry('2026-04-01'))->number);
    }

    // ---- repost = reversal ---------------------------------------------------------------------

    public function test_repost_reverses_instead_of_deleting_and_books_net_to_the_new_amount(): void
    {
        $ledger = new LedgerService();
        $first = $ledger->replaceForSource(self::CO, 'invoice', 5, $this->entry('2026-05-01', 1000));
        $second = $ledger->replaceForSource(self::CO, 'invoice', 5, $this->entry('2026-05-01', 1500));

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(3, JournalEntry::count(), 'original + reversal + new; nothing deleted');
        $this->assertNotNull(JournalEntry::find($first->id), 'history kept');
        $rev = JournalEntry::where('reverses_entry_id', $first->id)->first();
        $this->assertNotNull($rev);
        $this->assertSame('posted', $rev->status);
        $this->assertSame(1500, $this->arBalance(), 'AR nets to the current invoice only');
        $this->assertCount(1, $ledger->liveEntries(self::CO, 'invoice', 5));
        $this->assertSame($second->id, $ledger->liveEntries(self::CO, 'invoice', 5)->first()->id);
    }

    public function test_identical_repost_is_a_noop(): void
    {
        $ledger = new LedgerService();
        $a = $ledger->replaceForSource(self::CO, 'invoice', 6, $this->entry('2026-05-01', 1000));
        $b = $ledger->replaceForSource(self::CO, 'invoice', 6, $this->entry('2026-05-01', 1000));

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_removal_reverses_and_is_idempotent(): void
    {
        $ledger = new LedgerService();
        $ledger->replaceForSource(self::CO, 'invoice', 9, $this->entry('2026-05-01', 700));
        $this->assertNull($ledger->replaceForSource(self::CO, 'invoice', 9, null));
        $this->assertNull($ledger->replaceForSource(self::CO, 'invoice', 9, null));

        $this->assertSame(2, JournalEntry::count());
        $this->assertSame(0, $this->arBalance());
        $this->assertCount(0, $ledger->liveEntries(self::CO, 'invoice', 9));
    }

    public function test_repost_into_a_locked_period_changes_nothing(): void
    {
        $ledger = new LedgerService();
        $ledger->replaceForSource(self::CO, 'invoice', 11, $this->entry('2026-02-10', 1000));
        $this->setting(PeriodLock::SETTING, '2026-03-31');

        foreach ([$this->entry('2026-02-10', 2000), null] as $change) {
            try {
                $ledger->replaceForSource(self::CO, 'invoice', 11, $change);
                $this->fail('expected lock');
            } catch (PeriodLockedException $e) {
                $this->assertStringContainsString('31/03/2026', $e->getMessage());
            }
        }

        $this->assertSame(1, JournalEntry::count());
        $this->assertSame(1000, $this->arBalance());
    }

    public function test_void_respects_the_lock(): void
    {
        $ledger = new LedgerService();
        $e = $ledger->post(self::CO, $this->entry('2026-02-10'));
        $this->setting(PeriodLock::SETTING, '2026-03-31');

        $this->expectException(PeriodLockedException::class);
        $ledger->void($e);
    }

    // ---- GST account by mapping -----------------------------------------------------------------

    public function test_tax_account_prefers_explicit_mapping_then_component_then_legacy_name(): void
    {
        $this->setting('accounting_tax_account_map', json_encode(['42' => '2220']));
        $svc = new PostingService();

        $this->assertSame('2220', $svc->taxAccountCode('GST 18%', self::CO, 42), 'combined type mapped explicitly');
        $this->assertSame('2200', $svc->taxAccountCode('Output tax', self::CO, 99, 'CGST'), 'row component');
        $this->assertSame('2210', $svc->taxAccountCode('SGST 9%', self::CO, 99), 'legacy name fallback');
        $this->assertSame('2240', $svc->taxAccountCode('GST 18%', self::CO, 99), 'unmapped combined stays in Other Taxes');
        $this->assertSame('2240', $svc->taxAccountCode('GST 18%'), 'old one-argument signature still works');
        $this->assertSame('2240', $svc->taxAccountCode('GST 18%', 8, 42), 'mapping is per company');
    }

    // ---- outbox -----------------------------------------------------------------------------------

    public function test_backoff_doubles_and_caps(): void
    {
        $this->assertSame([60, 120, 240, 480], array_map([PostingOutbox::class, 'backoff'], [1, 2, 3, 4]));
        $this->assertSame(21600, PostingOutbox::backoff(30));
    }

    private function fakePosting(array $behaviour): void
    {
        $fake = new class($behaviour) extends PostingService {
            public $behaviour;
            public $calls = [];

            public function __construct($b)
            {
                $this->behaviour = $b;
            }

            public function enabled(int $companyId): bool
            {
                return true;
            }

            public function syncInvoice(int $id, int $companyId, ?array &$notes = null): string
            {
                $this->calls[] = $id;
                $b = $this->behaviour[$id] ?? 'ok';
                if ($b instanceof \Throwable) {
                    throw $b;
                }

                return 'posted';
            }
        };
        $this->app->instance(PostingService::class, $fake);
    }

    public function test_enqueue_dedupes_per_source_and_reset_on_reenqueue(): void
    {
        PostingOutbox::enqueue(self::CO, 'invoice', 1, 'boom');
        PostingOutbox::enqueue(self::CO, 'invoice', 1, 'boom again');

        $this->assertSame(1, DB::table('posting_outbox')->count());
        $this->assertSame('boom again', DB::table('posting_outbox')->value('last_error'));
    }

    public function test_drain_success_retry_blocked_and_dead(): void
    {
        $this->fakePosting([2 => new \RuntimeException('db down'), 3 => new PeriodLockedException('2026-03-31'), 4 => new \RuntimeException('still down')]);
        foreach ([1, 2, 3, 4] as $id) {
            PostingOutbox::enqueue(self::CO, 'invoice', $id, 'initial');
        }
        // id 4 has already burned its attempts
        DB::table('posting_outbox')->where('source_id', 4)->update(['attempts' => PostingOutbox::MAX_ATTEMPTS - 1]);

        $r = (new PostingOutbox())->drain(5);

        $this->assertSame(['done' => 1, 'retry' => 1, 'blocked' => 1, 'dead' => 1], array_intersect_key($r, array_flip(['done', 'retry', 'blocked', 'dead'])));
        $rows = DB::table('posting_outbox')->get()->keyBy('source_id');
        $this->assertNull($rows->get(1), 'successful row removed');
        $this->assertSame('pending', $rows[2]->status);
        $this->assertSame(1, (int) $rows[2]->attempts);
        $this->assertGreaterThan(now()->toDateTimeString(), $rows[2]->available_at, 'backed off into the future');
        $this->assertSame('blocked', $rows[3]->status);
        $this->assertSame('dead', $rows[4]->status);

        // a backed-off row is not due, parked rows are never picked up again
        $again = (new PostingOutbox())->drain(5);
        $this->assertSame(0, $again['done'] + $again['retry'] + $again['blocked'] + $again['dead']);
    }

    public function test_claim_is_exclusive(): void
    {
        PostingOutbox::enqueue(self::CO, 'invoice', 1);
        $box = new PostingOutbox();

        $this->assertCount(1, $box->claim(10));
        $this->assertCount(0, $box->claim(10), 'a claimed row is leased for CLAIM_SECONDS');
    }

    // ---- module gate ------------------------------------------------------------------------------

    public function test_module_gate_fails_open_and_has_a_kill_switch(): void
    {
        config(['accounting.gate_posting' => false]);
        PostingQueue::reset();
        $this->assertTrue(PostingQueue::moduleAllows(self::CO));

        // enabled: an unentitled company is gated; removal events still queue
        config(['accounting.gate_posting' => true]);
        PostingQueue::reset();
        $allowed = PostingQueue::moduleAllows(self::CO);
        $ref = new \ReflectionProperty(PostingQueue::class, 'pending');
        $ref->setAccessible(true);
        PostingQueue::touch('invoice', 1, self::CO);
        $queuedSave = count($ref->getValue()['invoice']);
        PostingQueue::reset();
        PostingQueue::touch('invoice', 1, self::CO, true);
        $queuedRemoval = count($ref->getValue()['invoice']);
        PostingQueue::reset();

        $this->assertSame($allowed ? 1 : 0, $queuedSave, 'save is queued only when the module allows writes');
        $this->assertSame(1, $queuedRemoval, 'removal is never gated');
    }
}
