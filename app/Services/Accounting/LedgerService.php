<?php

namespace Crater\Services\Accounting;

use Crater\Models\Account;
use Crater\Models\JournalEntry;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of journal tables. Every method runs in a database transaction; the
 * deferred constraint trigger on journal_lines is the last line of defence for debits = credits.
 */
class LedgerService
{
    /**
     * Post a balanced journal entry.
     *
     * @param array{date:string,memo?:?string,source_type?:?string,source_id?:?int,creator_id?:?int,
     *   rounding_tolerance?:int,lines:array<int,array{account_id?:int,account_code?:string,debit?:int,credit?:int,memo?:?string,customer_id?:?int}>} $data
     */
    public function post(int $companyId, array $data): JournalEntry
    {
        $entryDate = $data['date'] ?? $data['entry_date'] ?? now()->toDateString();
        PeriodLock::assertOpen($companyId, (string) $entryDate);

        return DB::transaction(function () use ($companyId, $data, $entryDate) {
            // serialise numbering per company
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            $lines = $this->normaliseLines($companyId, $data['lines'] ?? [], (int) ($data['rounding_tolerance'] ?? 0));
            $total = array_sum(array_column($lines, 'debit'));

            $entry = JournalEntry::create([
                'company_id' => $companyId,
                'entry_date' => $entryDate,
                'number' => $this->nextNumber($companyId),
                'memo' => $data['memo'] ?? null,
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                'status' => 'posted',
                'reverses_entry_id' => $data['reverses_entry_id'] ?? null,
                'creator_id' => $data['creator_id'] ?? null,
                'total_debit' => $total,
                'total_credit' => $total,
            ]);

            $now = now();
            $rows = [];
            foreach ($lines as $i => $line) {
                $rows[] = $line + [
                    'journal_entry_id' => $entry->id,
                    'company_id' => $companyId,
                    'line_no' => $i + 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('journal_lines')->insert($rows);

            return $entry->load('lines.account');
        });
    }

    /**
     * Idempotently (re)post the journal of a source document. History is never deleted: the live entry
     * of the source is neutralised by a REVERSAL entry (dated like the original, linked through
     * reverses_entry_id) and, if $entryData is given, a fresh entry is posted. Passing null only
     * reverses (draft / deleted document). If the live entry already has the same date, memo and lines
     * nothing is written, so retries and backfills do not create reversal churn. A locked period
     * (old or new date) raises PeriodLockedException and changes nothing.
     */
    public function replaceForSource(int $companyId, string $sourceType, int $sourceId, ?array $entryData): ?JournalEntry
    {
        return DB::transaction(function () use ($companyId, $sourceType, $sourceId, $entryData) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            $live = $this->liveEntries($companyId, $sourceType, $sourceId);

            if ($entryData !== null && $live->count() === 1) {
                $lines = $this->normaliseLines($companyId, $entryData['lines'] ?? [], (int) ($entryData['rounding_tolerance'] ?? 0));
                $date = (string) ($entryData['date'] ?? $entryData['entry_date'] ?? now()->toDateString());

                if ($this->sameContent($live->first(), $date, $entryData['memo'] ?? null, $lines)) {
                    return $live->first()->load('lines.account');
                }
            }

            foreach ($live as $old) {
                $this->reverse($old, $this->entryDate($old));
            }

            if ($entryData === null) {
                return null;
            }

            return $this->post($companyId, $entryData + [
                'source_type' => $sourceType,
                'source_id' => $sourceId,
            ]);
        });
    }

    /** Posted entries of a source that no posted reversal has neutralised yet. */
    public function liveEntries(int $companyId, string $sourceType, int $sourceId)
    {
        $posted = JournalEntry::where('company_id', $companyId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('status', 'posted')
            ->get();

        if ($posted->isEmpty()) {
            return $posted;
        }

        $reversed = JournalEntry::where('company_id', $companyId)
            ->whereIn('reverses_entry_id', $posted->pluck('id')->all())
            ->where('status', 'posted')
            ->pluck('reverses_entry_id')
            ->all();

        return $posted->reject(function ($e) use ($reversed) {
            return in_array($e->id, $reversed);
        })->values();
    }

    protected function entryDate(JournalEntry $entry): string
    {
        return substr((string) $entry->getRawOriginal('entry_date'), 0, 10);
    }

    protected function sameContent(JournalEntry $entry, string $date, ?string $memo, array $lines): bool
    {
        if ($this->entryDate($entry) !== substr($date, 0, 10) || (string) $entry->memo !== (string) $memo) {
            return false;
        }

        $sig = function ($l) {
            return implode('|', [(int) $l['account_id'], (int) $l['debit'], (int) $l['credit'], (int) ($l['customer_id'] ?? 0)]);
        };

        $old = $entry->lines()->get()->map($sig)->sort()->values()->all();
        $new = array_map($sig, $lines);
        sort($new);

        return $old === $new;
    }

    public function void(JournalEntry $entry): JournalEntry
    {
        if ($entry->status === 'void') {
            throw new LedgerException('This journal entry is already void.');
        }

        PeriodLock::assertOpen((int) $entry->company_id, $this->entryDate($entry));

        $entry->update(['status' => 'void']);

        return $entry->fresh('lines.account');
    }

    /**
     * Post an entry with debits and credits swapped, dated $date, linked to the original.
     */
    public function reverse(JournalEntry $entry, ?string $date = null, ?int $creatorId = null): JournalEntry
    {
        if ($entry->status === 'void') {
            throw new LedgerException('A void journal entry cannot be reversed.');
        }

        if (JournalEntry::where('reverses_entry_id', $entry->id)->where('status', 'posted')->exists()) {
            throw new LedgerException('This journal entry has already been reversed.');
        }

        $lines = $entry->lines()->get()->map(function ($line) {
            return [
                'account_id' => $line->account_id,
                'debit' => (int) $line->credit,
                'credit' => (int) $line->debit,
                'memo' => $line->memo,
                'customer_id' => $line->customer_id,
            ];
        })->all();

        return $this->post((int) $entry->company_id, [
            'date' => $date ?: now()->toDateString(),
            'memo' => 'Reversal of '.$entry->number.($entry->memo ? ' - '.$entry->memo : ''),
            'source_type' => 'manual',
            'source_id' => null,
            'reverses_entry_id' => $entry->id,
            'creator_id' => $creatorId,
            'lines' => $lines,
        ]);
    }

    protected function nextNumber(int $companyId): string
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            // portable path (sqlite unit tests): the Postgres regex below is not available there
            $max = DB::table('journal_entries')->where('company_id', $companyId)->where('number', 'like', 'JE-%')->pluck('number')
                ->map(function ($n) {
                    return ctype_digit(substr($n, 3)) ? (int) substr($n, 3) : 0;
                })->max();

            return 'JE-'.str_pad((string) ((int) $max + 1), 6, '0', STR_PAD_LEFT);
        }

        $max = DB::table('journal_entries')
            ->where('company_id', $companyId)
            ->whereRaw("number ~ '^JE-[0-9]+$'")
            ->selectRaw('max(cast(substring(number from 4) as bigint)) as n')
            ->value('n');

        return 'JE-'.str_pad((string) ((int) $max + 1), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Validate and normalise lines: resolve accounts (same company, active, postable), integer minor
     * units, one side per line, balanced (optionally with a small rounding line).
     *
     * @return array<int, array{account_id:int,debit:int,credit:int,memo:?string,customer_id:?int}>
     */
    protected function normaliseLines(int $companyId, array $rawLines, int $roundingTolerance): array
    {
        $ids = [];
        $codes = [];
        foreach ($rawLines as $line) {
            if (! empty($line['account_id'])) {
                $ids[] = (int) $line['account_id'];
            } elseif (! empty($line['account_code'])) {
                $codes[] = (string) $line['account_code'];
            }
        }

        $accounts = Account::where('company_id', $companyId)
            ->where(function ($q) use ($ids, $codes) {
                $q->whereIn('id', $ids ?: [0])->orWhereIn('code', $codes ?: ['']);
            })
            ->get();
        $byId = $accounts->keyBy('id');
        $byCode = $accounts->keyBy('code');

        // accounts that have sub-accounts are headers and not postable
        $headerIds = Account::where('company_id', $companyId)
            ->whereIn('parent_id', $accounts->pluck('id'))
            ->pluck('parent_id')
            ->flip();

        $lines = [];
        foreach ($rawLines as $i => $line) {
            $debit = (int) round((float) ($line['debit'] ?? 0));
            $credit = (int) round((float) ($line['credit'] ?? 0));

            if ($debit < 0 || $credit < 0) {
                throw new LedgerException('Line '.($i + 1).': amounts cannot be negative.');
            }
            if ($debit > 0 && $credit > 0) {
                throw new LedgerException('Line '.($i + 1).': a line cannot have both a debit and a credit.');
            }
            if ($debit === 0 && $credit === 0) {
                continue; // nothing to post
            }

            $account = ! empty($line['account_id'])
                ? $byId->get((int) $line['account_id'])
                : $byCode->get((string) ($line['account_code'] ?? ''));

            if (! $account) {
                throw new LedgerException('Line '.($i + 1).': account not found in this company.');
            }
            if (! $account->is_active) {
                throw new LedgerException('Line '.($i + 1).': account '.$account->code.' '.$account->name.' is inactive.');
            }
            if ($headerIds->has($account->id)) {
                throw new LedgerException('Line '.($i + 1).': '.$account->code.' '.$account->name.' is a group account; post to one of its sub-accounts.');
            }

            $lines[] = [
                'account_id' => $account->id,
                'debit' => $debit,
                'credit' => $credit,
                'memo' => $line['memo'] ?? null,
                'customer_id' => $line['customer_id'] ?? null,
            ];
        }

        $debits = array_sum(array_column($lines, 'debit'));
        $credits = array_sum(array_column($lines, 'credit'));
        $diff = $debits - $credits;

        if ($diff !== 0 && abs($diff) <= $roundingTolerance) {
            $rounding = AccountResolver::system($companyId, 'rounding');
            $lines[] = [
                'account_id' => $rounding->id,
                'debit' => $diff < 0 ? -$diff : 0,
                'credit' => $diff > 0 ? $diff : 0,
                'memo' => 'Rounding',
                'customer_id' => null,
            ];
            $debits = array_sum(array_column($lines, 'debit'));
            $credits = array_sum(array_column($lines, 'credit'));
        }

        if (count($lines) < 2) {
            throw new LedgerException('A journal entry needs at least two lines with an amount.');
        }
        if ($debits !== $credits) {
            throw new LedgerException('Entry is not balanced: debits '.number_format($debits / 100, 2).' vs credits '.number_format($credits / 100, 2).'.');
        }
        if ($debits <= 0) {
            throw new LedgerException('Entry total must be greater than zero.');
        }

        return $lines;
    }
}
