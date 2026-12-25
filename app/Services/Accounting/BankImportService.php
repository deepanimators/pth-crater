<?php

namespace Crater\Services\Accounting;

use Crater\Models\BankAccount;
use Crater\Models\BankTransaction;
use Crater\Services\Accounting\Parsers\CsvParser;
use Crater\Services\Accounting\Parsers\Normalizer;
use Crater\Services\Accounting\Parsers\OfxParser;
use Illuminate\Support\Facades\DB;

class BankImportService
{
    public const MAX_ROWS = 500;

    public function __construct(protected CategorizationService $categorizer, protected BankMatchingService $matcher)
    {
    }

    /** Preview a pasted statement (CSV or OFX text): detected mapping, first rows, counts. Nothing is saved. */
    public function preview(string $text, ?string $format = null, ?array $mapping = null): array
    {
        $format = $format ?: (preg_match('/<OFX>|<STMTTRN>/i', $text) ? 'ofx' : 'csv');

        $parsed = $format === 'ofx' ? (new OfxParser)->parse($text) : (new CsvParser)->parse($text, $mapping);

        return [
            'format' => $format,
            'mapping' => $parsed['mapping'] ?? null,
            'headers' => $parsed['headers'] ?? null,
            'delimiter' => $parsed['delimiter'] ?? null,
            'header_line' => $parsed['header_line'] ?? null,
            'total_rows' => count($parsed['rows']),
            'skipped' => $parsed['skipped'],
            'errors' => array_slice($parsed['errors'], 0, 20),
            'closing_balance' => $parsed['closing_balance'],
            'closing_date' => $parsed['closing_date'],
            'sample' => array_slice($parsed['rows'], 0, 10),
            'rows' => $parsed['rows'], // normalised rows the browser can post back in <= 40 KB batches
        ];
    }

    /**
     * Normalise and store rows. Amounts in $rows are MAJOR units as printed by the bank ("1234.50", "1,234.50",
     * "(500)", "500 Dr") unless amount_minor is given; stored amounts are signed minor units.
     *
     * @return array{inserted:int,duplicates:int,errors:array,categorized:int,suggested:int,matched:int,ids:array}
     */
    public function import(BankAccount $account, array $rows, string $source = 'csv', ?int $userId = null, bool $apply = true): array
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new LedgerException('Send at most '.self::MAX_ROWS.' rows per request (and keep each request under 40 KB).');
        }

        $errors = [];
        $clean = [];
        $seen = [];

        foreach ($rows as $i => $row) {
            $row = (array) $row;
            $n = $i + 1;
            $date = Normalizer::parseDate($row['date'] ?? $row['txn_date'] ?? '');
            if ($date === null) {
                $errors[] = ['row' => $n, 'message' => 'Unrecognised date "'.($row['date'] ?? '').'".'];
                continue;
            }

            $amount = $this->amount($row);
            if ($amount === null) {
                $errors[] = ['row' => $n, 'message' => 'Missing amount (send amount, or debit/credit).'];
                continue;
            }
            if ($amount === 0) {
                $errors[] = ['row' => $n, 'message' => 'Zero amount ignored.'];
                continue;
            }

            $description = Normalizer::cleanDescription($row['description'] ?? $row['narration'] ?? '');
            $balance = isset($row['balance_minor']) ? (int) $row['balance_minor'] : Normalizer::parseMoney($row['balance'] ?? null);
            $externalId = isset($row['external_id']) && $row['external_id'] !== '' ? mb_substr((string) $row['external_id'], 0, 120) : null;

            // identical lines (same day, amount, text) are real: tell them apart by occurrence index
            $base = BankTransaction::fingerprint($date, $amount, $description, $account->id);
            $occurrence = isset($row['occurrence']) ? max(0, (int) $row['occurrence']) : ($seen[$base] = ($seen[$base] ?? -1) + 1);
            $fingerprint = $occurrence > 0 ? sha1($base.'|'.$occurrence) : $base;

            $clean[] = [
                'txn_date' => $date, 'description' => $description, 'amount' => $amount, 'balance' => $balance,
                'external_id' => $externalId, 'fingerprint' => $fingerprint,
                'raw' => json_encode(['source' => $source, 'row' => array_intersect_key($row, array_flip(['date', 'description', 'amount', 'debit', 'credit', 'balance', 'reference', 'external_id', 'line']))]),
            ];
        }

        $ids = [];
        foreach (array_chunk($clean, 100) as $chunk) {
            $ids = array_merge($ids, $this->insertChunk($account, $chunk));
        }

        $inserted = count($ids);
        $result = [
            'inserted' => $inserted,
            'duplicates' => count($clean) - $inserted,
            'errors' => $errors,
            'categorized' => 0,
            'suggested' => 0,
            'matched' => 0,
            'ids' => $ids,
        ];

        if ($apply && $ids) {
            $new = BankTransaction::where('company_id', $account->company_id)->whereIn('id', $ids)->orderBy('txn_date')->orderBy('id')->get();
            $new->each(function ($t) use ($account) {
                $t->setRelation('bankAccount', $account);
            });
            $applied = $this->categorizer->applyToUncategorized((int) $account->company_id, $new, $userId);
            $result['categorized'] = $applied['categorized'];
            $result['suggested'] = $applied['suggested'];
            foreach ($applied['errors'] as $e) {
                $result['errors'][] = ['row' => null, 'message' => 'Transaction '.$e['id'].': '.$e['message']];
            }
        }

        $account->update(['last_synced_at' => now()]);

        return $result;
    }

    /** Remember the statement's own closing balance for reconciliation. */
    public function setClosing(BankAccount $account, ?string $balance, ?string $date): void
    {
        $minor = Normalizer::parseMoney($balance);
        $day = Normalizer::parseDate((string) $date);
        if ($minor === null) {
            return;
        }
        if ($account->statement_closing_date && $day && $day < substr((string) $account->statement_closing_date, 0, 10)) {
            return; // an older statement must not overwrite a newer closing balance
        }
        $account->update(['statement_closing_balance' => $minor, 'statement_closing_date' => $day]);
    }

    protected function amount(array $row): ?int
    {
        if (isset($row['amount_minor'])) {
            return (int) $row['amount_minor'];
        }

        $d = Normalizer::parseMoney($row['debit'] ?? $row['withdrawal'] ?? null);
        $c = Normalizer::parseMoney($row['credit'] ?? $row['deposit'] ?? null);
        if ($d !== null || $c !== null) {
            return abs($c ?? 0) - abs($d ?? 0);
        }

        return Normalizer::parseMoney($row['amount'] ?? null);
    }

    /** INSERT ... ON CONFLICT DO NOTHING RETURNING id: duplicates (fingerprint or external id) are skipped silently. */
    protected function insertChunk(BankAccount $account, array $chunk): array
    {
        $now = now()->toDateTimeString();
        $values = [];
        $bindings = [];
        foreach ($chunk as $r) {
            $values[] = '(?,?,?,?,?,?,?,?,?,?::jsonb,?,?)';
            array_push($bindings, $account->company_id, $account->id, $r['txn_date'], $r['description'], $r['amount'], $r['balance'],
                $r['external_id'], $r['fingerprint'], 'uncategorized', $r['raw'], $now, $now);
        }

        $rows = DB::select(
            'insert into bank_transactions (company_id,bank_account_id,txn_date,description,amount,balance,external_id,fingerprint,status,raw,created_at,updated_at) values '
            .implode(',', $values).' on conflict do nothing returning id',
            $bindings
        );

        return array_map(function ($r) {
            return (int) $r->id;
        }, $rows);
    }

    /**
     * Rules first (journals), suggestions for the rest, then high-confidence matches to existing payments/expenses.
     * Never touches lines the user already decided.
     *
     * @return array{categorized:int,suggested:int,matched:int,errors:array,examined:int}
     */
    public function autoCategorize(int $companyId, ?int $bankAccountId = null, int $limit = 500, ?int $userId = null, bool $applyMatches = true): array
    {
        $txns = BankTransaction::with('bankAccount')
            ->where('company_id', $companyId)->where('status', 'uncategorized')
            ->when($bankAccountId, function ($q) use ($bankAccountId) {
                $q->where('bank_account_id', $bankAccountId);
            })
            ->orderBy('txn_date')->orderBy('id')->limit(max(1, min($limit, 1000)))->get();

        $applied = $this->categorizer->applyToUncategorized($companyId, $txns, $userId);

        $matched = 0;
        if ($applyMatches) {
            foreach ($txns->fresh() as $t) {
                if ($t->status !== 'uncategorized') {
                    continue;
                }
                $c = $this->matcher->candidates($t, 2);
                if ($c && $c[0]['score'] >= BankMatchingService::AUTO_THRESHOLD && (! isset($c[1]) || $c[0]['score'] - $c[1]['score'] >= 15)) {
                    try {
                        $this->matcher->match($t, $c[0]['type'], $c[0]['id'], $userId);
                        $matched++;
                    } catch (LedgerException $e) {
                        $applied['errors'][] = ['id' => $t->id, 'message' => $e->getMessage()];
                    }
                }
            }
        }

        return $applied + ['matched' => $matched, 'examined' => $txns->count()];
    }
}
