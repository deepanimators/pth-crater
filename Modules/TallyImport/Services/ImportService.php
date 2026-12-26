<?php

namespace Modules\TallyImport\Services;

use Crater\Models\Account;
use Crater\Models\Customer;
use Crater\Models\Item;
use Crater\Models\Vendor;
use Crater\Services\Accounting\AccountResolver;
use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\LedgerService;
use Crater\Services\Accounting\PurchasePostingService;
use Crater\Services\Audit\AuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\TallyImport\Support\ImportException;
use Modules\TallyImport\Support\TallyParser;

/**
 * Tally -> TUC Book importer. Every query is scoped by company_id; every call takes the company explicitly
 * (never trusts a record id on its own). Vouchers are posted through LedgerService (debits = credits is
 * enforced there and by the deferred database trigger) as source_type 'tally_voucher'.
 *
 * Flow:  createBatch -> addChunk* (<= 40 KB each) -> parse -> [setMapping] -> dryRun -> run* (bounded batches) -> errors
 * Re-import is idempotent: tally_external_ids maps (company, kind, external id) to the target row; an unchanged
 * payload hash is skipped, a changed one updates the target (vouchers: journal replaced for its source).
 */
class ImportService
{
    public const MAX_CHUNK_BYTES = 40000;
    public const MAX_DRY_RUN_RECORDS = 5000;
    public const VOUCHER_TYPES = ['sales', 'purchase', 'receipt', 'payment', 'journal', 'contra', 'credit note', 'debit note'];
    /** Tally voucher types that carry no ledger postings (stock / order documents): always skipped, always reported. */
    public const NON_ACCOUNTING_TYPES = ['stock journal', 'delivery note', 'receipt note', 'rejections in', 'rejections out', 'sales order', 'purchase order', 'physical stock', 'manufacturing journal', 'material in', 'material out'];

    /** system account keys a Tally Duties & Taxes / round-off ledger may be mapped onto (AccountResolver::KEYS) */
    public const TAX_TARGETS = ['cgst_payable', 'sgst_payable', 'igst_payable', 'tds_payable', 'other_tax_payable', 'input_gst', 'rounding'];
    public const VOUCHER_SOURCE = 'tally_voucher';
    public const OPENING_SOURCE = 'tally_opening';

    /** Tally reserved (primary / default) groups -> account type */
    public const RESERVED = [
        'current assets' => 'asset', 'fixed assets' => 'asset', 'investments' => 'asset', 'misc. expenses (asset)' => 'asset',
        'bank accounts' => 'asset', 'cash-in-hand' => 'asset', 'deposits (asset)' => 'asset', 'loans & advances (asset)' => 'asset',
        'stock-in-hand' => 'asset', 'sundry debtors' => 'asset',
        'current liabilities' => 'liability', 'loans (liability)' => 'liability', 'bank od a/c' => 'liability',
        'duties & taxes' => 'liability', 'provisions' => 'liability', 'secured loans' => 'liability',
        'unsecured loans' => 'liability', 'sundry creditors' => 'liability', 'suspense a/c' => 'liability',
        'capital account' => 'equity', 'reserves & surplus' => 'equity',
        'sales accounts' => 'income', 'direct incomes' => 'income', 'indirect incomes' => 'income',
        'purchase accounts' => 'expense', 'direct expenses' => 'expense', 'indirect expenses' => 'expense',
    ];

    protected $ledger;
    protected $parser;

    public function __construct(LedgerService $ledger, TallyParser $parser)
    {
        $this->ledger = $ledger;
        $this->parser = $parser;
    }

    // ------------------------------------------------------------------------------ upload

    public function createBatch(int $companyId, ?int $userId, ?string $format = null, ?string $content = null): int
    {
        $id = (int) DB::table('tally_import_batches')->insertGetId([
            'company_id' => $companyId,
            'user_id' => $userId,
            'source_format' => $format,
            'status' => 'uploading',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($content !== null && $content !== '') {
            $this->addChunk($companyId, $id, 0, $content);
        }

        return $id;
    }

    public function addChunk(int $companyId, int $batchId, int $index, string $data): void
    {
        $batch = $this->batch($companyId, $batchId);

        if ($batch->status !== 'uploading') {
            throw new ImportException('This batch is already parsed; start a new batch to upload another file.');
        }
        if ($index < 0 || $index > 100000) {
            throw new ImportException('Invalid chunk index.');
        }
        if (strlen($data) > self::MAX_CHUNK_BYTES) {
            throw new ImportException('A chunk may be at most '.self::MAX_CHUNK_BYTES.' bytes; split the file into smaller parts.');
        }

        DB::table('tally_import_chunks')->updateOrInsert(
            ['batch_id' => $batchId, 'idx' => $index],
            ['company_id' => $companyId, 'data' => $data, 'created_at' => now(), 'updated_at' => now()]
        );
    }

    // ------------------------------------------------------------------------------ parse

    /** Assemble the chunks, parse, store one record per Tally object. Returns the summary. */
    public function parse(int $companyId, int $batchId): array
    {
        $batch = $this->batch($companyId, $batchId);

        $chunks = DB::table('tally_import_chunks')->where('batch_id', $batchId)->where('company_id', $companyId)->orderBy('idx')->get();
        if ($chunks->isEmpty()) {
            throw new ImportException('Nothing uploaded yet.');
        }
        foreach ($chunks->values() as $i => $chunk) {
            if ((int) $chunk->idx !== $i) {
                throw new ImportException('Chunk '.$i.' is missing; upload chunks 0..n without gaps.');
            }
        }

        $parsed = $this->parser->parse($chunks->pluck('data')->implode(''), $batch->source_format);

        DB::transaction(function () use ($companyId, $batchId, $parsed, $batch) {
            DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)->delete();
            $this->storeRecords($companyId, $batchId, $parsed);
            DB::table('tally_import_chunks')->where('batch_id', $batchId)->where('company_id', $companyId)->delete();
            DB::table('tally_import_batches')->where('id', $batchId)->where('company_id', $companyId)->update([
                'status' => 'parsed',
                'source_format' => $parsed['format'],
                'mapping' => $this->withBooksFrom($batch->mapping, $parsed['books_from'] ?? null),
                'total_records' => DB::table('tally_import_records')->where('batch_id', $batchId)->count(),
                'updated_at' => now(),
            ]);
        });

        return $this->summary($companyId, $batchId);
    }

    protected function storeRecords(int $companyId, int $batchId, array $parsed): void
    {
        $rows = [];
        $seen = [];
        $seq = 0;
        $push = function (string $kind, string $externalId, array $payload) use (&$rows, &$seen, &$seq, $companyId, $batchId) {
            $key = $kind.'|'.$externalId;
            if (isset($seen[$key])) {
                $seen[$key]++;
                if ($kind !== 'voucher') {
                    return; // Tally names are unique; a repeat in the file adds nothing
                }
                $externalId .= '#'.$seen[$key];
            } else {
                $seen[$key] = 1;
            }

            $rows[] = [
                'batch_id' => $batchId,
                'company_id' => $companyId,
                'seq' => ++$seq,
                'kind' => $kind,
                'external_id' => mb_substr($externalId, 0, 191),
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE)),
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        };

        // groups parents-first
        $parents = [];
        foreach ($parsed['groups'] as $g) {
            $parents[$this->key($g['name'])] = $this->key($g['parent']);
        }
        $depth = function ($name) use ($parents) {
            $d = 0;
            $name = $this->key($name);
            while (isset($parents[$name]) && $parents[$name] !== '' && $d < 30) {
                $name = $parents[$name];
                $d++;
            }

            return $d;
        };
        $groups = $parsed['groups'];
        usort($groups, function ($a, $b) use ($depth) {
            return $depth($a['name']) <=> $depth($b['name']);
        });

        foreach ($groups as $g) {
            $push('group', $this->key($g['name']), $g);
        }
        foreach ($parsed['ledgers'] as $l) {
            $push('ledger', $this->key($l['name']), $l);
        }
        foreach ($parsed['stock_items'] as $s) {
            $push('stock_item', $this->key($s['name']), $s);
        }
        $vouchers = $parsed['vouchers'];
        usort($vouchers, function ($a, $b) {
            return strcmp((string) $a['date'], (string) $b['date']);
        });
        foreach ($vouchers as $v) {
            $id = $v['guid'] !== '' ? $v['guid'] : strtolower($v['type'].'|'.$v['number'].'|'.$v['date']);
            $push('voucher', $id, $v);
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('tally_import_records')->insert($chunk);
        }
    }

    public function setMapping(int $companyId, int $batchId, array $mapping): array
    {
        $this->batch($companyId, $batchId);

        $clean = [
            'group_types' => [],
            'party_kinds' => [],
            'post_opening_balances' => ! empty($mapping['post_opening_balances']),
            'opening_date' => null,
            'tax_map' => [],
            'books_from' => (json_decode($this->batch($companyId, $batchId)->mapping ?: '{}', true) ?: [])['books_from'] ?? null,
        ];
        foreach ((array) ($mapping['tax_map'] ?? []) as $ledger => $target) {
            if ($target === 'none' || in_array($target, self::TAX_TARGETS, true)) {
                $clean['tax_map'][$this->key((string) $ledger)] = $target;
            }
        }
        foreach ((array) ($mapping['group_types'] ?? []) as $group => $type) {
            if (in_array($type, Account::TYPES, true)) {
                $clean['group_types'][$this->key((string) $group)] = $type;
            }
        }
        foreach ((array) ($mapping['party_kinds'] ?? []) as $ledger => $kind) {
            if (in_array($kind, ['customer', 'vendor', 'account'], true)) {
                $clean['party_kinds'][$this->key((string) $ledger)] = $kind;
            }
        }
        if (! empty($mapping['opening_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $mapping['opening_date'])) {
            $clean['opening_date'] = (string) $mapping['opening_date'];
        }

        DB::table('tally_import_batches')->where('id', $batchId)->where('company_id', $companyId)
            ->update(['mapping' => json_encode($clean), 'updated_at' => now()]);

        return $clean;
    }

    // ------------------------------------------------------------------------------ run

    /**
     * @param  bool  $dry  plan only: nothing is written (records keep their status)
     * @return array{dry:bool,processed:int,remaining:int,counts:array,results:array,truncated:bool}
     */
    public function run(int $companyId, int $batchId, bool $dry = false, int $limit = 200, bool $retryErrors = false, int $budgetSeconds = 20): array
    {
        $batch = $this->batch($companyId, $batchId);

        if ($batch->status === 'uploading') {
            throw new ImportException('Parse the uploaded file first.');
        }

        if (! $dry && $retryErrors) {
            DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)
                ->where('status', 'error')->update(['status' => 'pending', 'error' => null]);
        }

        if (! $dry) {
            DB::table('tally_import_batches')->where('id', $batchId)->where('company_id', $companyId)->update(['status' => 'running', 'updated_at' => now()]);
        }

        $ctx = $this->context($companyId, $batch);
        $limit = $dry ? self::MAX_DRY_RUN_RECORDS : max(1, min($limit, 1000));

        $query = DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)
            ->whereIn('status', $dry ? ['pending', 'error'] : ['pending'])->orderBy('seq');
        $records = $query->limit($limit)->get();

        $started = microtime(true);
        $counts = [];
        $results = [];
        $processed = 0;
        $truncated = false;

        foreach ($records as $rec) {
            if (microtime(true) - $started > $budgetSeconds) {
                $truncated = true;
                break;
            }

            $payload = json_decode($rec->payload, true) ?: [];
            $update = ['error' => null, 'note' => null];
            try {
                $outcome = $dry
                    ? $this->handle($companyId, $rec, $payload, $ctx, true)
                    : DB::transaction(function () use ($companyId, $rec, $payload, $ctx) {
                        return $this->handle($companyId, $rec, $payload, $ctx, false);
                    });
                $status = $outcome['action'] === 'unchanged' ? 'unchanged' : ($outcome['action'] === 'skipped' ? 'skipped' : 'imported');
                $update = array_merge($update, [
                    'status' => $status, 'action' => $outcome['action'],
                    'target_type' => $outcome['target_type'] ?? null, 'target_id' => $outcome['target_id'] ?? null,
                    'note' => $outcome['note'] ?? null,
                ]);
            } catch (\Throwable $e) {
                $status = 'error';
                $update = array_merge($update, ['status' => 'error', 'action' => null, 'error' => $this->safeMessage($e)]);
            }

            $processed++;
            $key = $rec->kind.':'.$status;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if (count($results) < 100 || $status === 'error') {
                $results[] = ['kind' => $rec->kind, 'external_id' => $rec->external_id, 'status' => $status,
                    'action' => $update['action'] ?? null, 'error' => $update['error'] ?? null, 'note' => $update['note'] ?? null];
            }

            if (! $dry) {
                DB::table('tally_import_records')->where('id', $rec->id)->where('company_id', $companyId)->update($update + ['updated_at' => now()]);
            }
        }

        $remaining = DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)->where('status', 'pending')->count();

        $extra = $dry ? ['preview' => $this->preview($companyId, $batchId, $ctx)] : [];
        $extra['skipped'] = $this->skippedReport($companyId, $batchId);

        if (! $dry) {
            $errors = DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)->where('status', 'error')->count();
            $status = $remaining > 0 ? 'running' : ($errors > 0 ? 'completed_with_errors' : 'completed');
            DB::table('tally_import_batches')->where('id', $batchId)->where('company_id', $companyId)
                ->update(['status' => $status, 'summary' => json_encode($this->summary($companyId, $batchId)), 'updated_at' => now()]);

            AuditService::event('tally_import', $companyId, 'TallyImportBatch', $batchId, 'Tally import #'.$batchId, null, [
                'processed' => $processed, 'remaining' => $remaining, 'status' => $status,
            ]);
        }

        return ['dry' => $dry, 'processed' => $processed, 'remaining' => $remaining, 'counts' => $counts, 'results' => $results, 'truncated' => $truncated] + $extra;
    }

    public function summary(int $companyId, int $batchId): array
    {
        $rows = DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)
            ->selectRaw('kind, status, count(*) as n')->groupBy('kind', 'status')->get();

        $out = [];
        foreach ($rows as $r) {
            $out[$r->kind][$r->status] = (int) $r->n;
        }

        return $out;
    }

    /** Records that failed or were skipped, with the reason (for the error report). */
    public function errorReport(int $companyId, int $batchId): array
    {
        $this->batch($companyId, $batchId);

        return DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)
            ->where(function ($q) {
                $q->where('status', 'error')->orWhere(function ($q) {
                    $q->where('status', 'skipped');
                });
            })
            ->orderBy('seq')->get(['seq', 'kind', 'external_id', 'status', 'error', 'note'])
            ->map(function ($r) {
                return ['seq' => (int) $r->seq, 'kind' => $r->kind, 'external_id' => $r->external_id, 'status' => $r->status, 'message' => $r->error ?: $r->note];
            })->all();
    }

    public function batch(int $companyId, int $batchId)
    {
        $batch = DB::table('tally_import_batches')->where('id', $batchId)->where('company_id', $companyId)->first();

        if (! $batch) {
            throw new ImportException('Import batch not found.', 404);
        }

        return $batch;
    }

    // ------------------------------------------------------------------------------ record handlers

    protected function context(int $companyId, $batch): array
    {
        $mapping = json_decode($batch->mapping ?: '{}', true) ?: [];
        $groups = [];
        $ledgers = [];

        foreach (DB::table('tally_import_records')->where('batch_id', $batch->id)->where('company_id', $companyId)->whereIn('kind', ['group', 'ledger'])->get(['kind', 'external_id', 'payload']) as $r) {
            $p = json_decode($r->payload, true) ?: [];
            if ($r->kind === 'group') {
                $groups[$r->external_id] = $this->key($p['parent'] ?? '');
            } else {
                $ledgers[$r->external_id] = $p;
            }
        }

        return [
            'groups' => $groups,
            'ledgers' => $ledgers,
            'group_types' => $mapping['group_types'] ?? [],
            'party_kinds' => $mapping['party_kinds'] ?? [],
            'tax_map' => $mapping['tax_map'] ?? [],
            'post_opening' => ! empty($mapping['post_opening_balances']),
            'opening_date' => $mapping['opening_date'] ?? $mapping['books_from'] ?? now()->toDateString(),
            'user_id' => $batch->user_id ? (int) $batch->user_id : null,
        ];
    }

    protected function handle(int $companyId, $rec, array $p, array $ctx, bool $dry): array
    {
        if (! empty($p['parse_error'])) {
            throw new ImportException($p['parse_error']);
        }
        if (trim((string) ($p['name'] ?? ($rec->kind === 'voucher' ? 'x' : ''))) === '') {
            throw new ImportException('The '.$rec->kind.' has no name.');
        }

        switch ($rec->kind) {
            case 'group':
                return $this->handleGroup($companyId, $rec, $p, $ctx, $dry);
            case 'ledger':
                return $this->handleLedger($companyId, $rec, $p, $ctx, $dry);
            case 'stock_item':
                return $this->handleStockItem($companyId, $rec, $p, $ctx, $dry);
            default:
                return $this->handleVoucher($companyId, $rec, $p, $ctx, $dry);
        }
    }

    protected function handleGroup(int $companyId, $rec, array $p, array $ctx, bool $dry): array
    {
        $key = $this->key($p['name']);

        if (isset(self::RESERVED[$key])) {
            return ['action' => 'skipped', 'note' => 'Tally primary group; no account is created.'];
        }

        $ext = $this->ext($companyId, 'group', $key);
        if ($ext && $ext->payload_hash === $rec->payload_hash && $ext->target_id) {
            return ['action' => 'unchanged', 'target_type' => 'account', 'target_id' => (int) $ext->target_id];
        }

        $type = $this->chainType($p['parent'], $ctx);
        if (! $type) {
            throw new ImportException("Cannot tell the account type of group '".$p['name']."' (parent chain does not reach a Tally primary group); set it under mapping.group_types.");
        }

        $parentId = $this->groupAccountId($companyId, $p['parent'], $ctx);
        $account = $ext && $ext->target_id ? Account::where('company_id', $companyId)->find($ext->target_id) : $this->accountByName($companyId, $p['name']);
        $action = $account ? 'update' : 'create';

        if ($dry) {
            return ['action' => $action, 'target_type' => 'account', 'target_id' => $account ? (int) $account->id : null];
        }

        if (! $account) {
            $account = $this->createAccount($companyId, $p['name'], $type, $parentId);
        }

        $this->putExt($companyId, 'group', $key, 'account', $account->id, $rec->payload_hash);

        return ['action' => $action, 'target_type' => 'account', 'target_id' => (int) $account->id];
    }

    protected function handleLedger(int $companyId, $rec, array $p, array $ctx, bool $dry): array
    {
        $key = $this->key($p['name']);
        $taxKey = $this->taxTarget($p, $ctx);
        $kind = $taxKey ? 'account' : $this->classify($p, $ctx);

        if ($kind === 'unknown') {
            throw new ImportException("Cannot tell what ledger '".$p['name']."' is (its group chain does not reach a Tally primary group); set mapping.party_kinds or mapping.group_types.");
        }

        $ext = $this->ext($companyId, 'ledger', $key);
        $unchanged = $ext && $ext->payload_hash === $rec->payload_hash && $ext->target_id;
        if ($unchanged) {
            return ['action' => 'unchanged', 'target_type' => $ext->target_type, 'target_id' => (int) $ext->target_id];
        }

        if ($kind === 'customer' || $kind === 'vendor') {
            return $this->handleParty($companyId, $rec, $p, $ctx, $dry, $kind, $ext);
        }

        if ($taxKey) {
            // Duties & Taxes / round-off ledger -> the company's system account (never a plain liability copy)
            $system = $dry ? null : AccountResolver::system($companyId, $taxKey);
            if ($dry) {
                return ['action' => 'update', 'target_type' => 'account', 'target_id' => null, 'note' => 'Mapped to system account '.AccountResolver::KEYS[$taxKey].' ('.$taxKey.').'];
            }
            $this->putExt($companyId, 'ledger', $key, 'account', $system->id, $rec->payload_hash);
            $this->postOpening($companyId, $ctx, $key, $system, (int) ($p['opening_dr'] ?? 0));

            return ['action' => 'update', 'target_type' => 'account', 'target_id' => (int) $system->id, 'note' => 'Mapped to system account '.$system->code.' '.$system->name.'.'];
        }

        $type = $ctx['group_types'][$this->key($p['parent'])] ?? $this->chainType($p['parent'], $ctx);
        if (! $type) {
            throw new ImportException("Cannot tell the account type of ledger '".$p['name']."'.");
        }

        $account = $ext && $ext->target_id ? Account::where('company_id', $companyId)->find($ext->target_id) : $this->accountByName($companyId, $p['name']);
        $action = $account ? 'update' : 'create';

        if ($dry) {
            return ['action' => $action, 'target_type' => 'account', 'target_id' => $account ? (int) $account->id : null];
        }

        if (! $account) {
            $account = $this->createAccount($companyId, $p['name'], $type, $this->groupAccountId($companyId, $p['parent'], $ctx));
        }

        $this->putExt($companyId, 'ledger', $key, 'account', $account->id, $rec->payload_hash);
        $note = $this->postOpening($companyId, $ctx, $key, $account, (int) ($p['opening_dr'] ?? 0));

        return ['action' => $action, 'target_type' => 'account', 'target_id' => (int) $account->id, 'note' => $note];
    }

    protected function handleParty(int $companyId, $rec, array $p, array $ctx, bool $dry, string $kind, $ext): array
    {
        $class = $kind === 'customer' ? Customer::class : Vendor::class;
        $existing = $ext && $ext->target_id
            ? $class::where('company_id', $companyId)->find($ext->target_id)
            : $class::where('company_id', $companyId)->whereRaw('lower(name) = ?', [$this->key($p['name'])])->first();
        $action = $existing ? 'update' : 'create';

        if ($dry) {
            return ['action' => $action, 'target_type' => $kind, 'target_id' => $existing ? (int) $existing->id : null];
        }

        $fields = array_filter([
            'email' => $p['email'] ?? '',
            'phone' => $p['phone'] ?? '',
            'gstin' => $p['gstin'] ?? '',
        ], function ($v) {
            return $v !== '';
        });
        if ($kind === 'vendor' && ! Schema::hasColumn('vendors', 'gstin')) {
            unset($fields['gstin']);
        }
        if ($kind === 'customer' && ! Schema::hasColumn('customers', 'gstin')) {
            unset($fields['gstin']);
        }

        if ($existing) {
            if ($fields) {
                $existing->update($fields);
            }
        } else {
            $existing = $class::create($fields + ['company_id' => $companyId, 'name' => $p['name'], 'creator_id' => $ctx['user_id']]);
        }

        $this->putExt($companyId, 'ledger', $this->key($p['name']), $kind, $existing->id, $rec->payload_hash);
        $note = $this->postPartyOpening($companyId, $ctx, $kind, $existing, $p);

        return ['action' => $action, 'target_type' => $kind, 'target_id' => (int) $existing->id, 'note' => $note];
    }

    protected function handleStockItem(int $companyId, $rec, array $p, array $ctx, bool $dry): array
    {
        $key = $this->key($p['name']);
        $ext = $this->ext($companyId, 'stock_item', $key);
        if ($ext && $ext->payload_hash === $rec->payload_hash && $ext->target_id) {
            return ['action' => 'unchanged', 'target_type' => 'item', 'target_id' => (int) $ext->target_id];
        }

        $item = $ext && $ext->target_id
            ? Item::where('company_id', $companyId)->find($ext->target_id)
            : Item::where('company_id', $companyId)->whereRaw('lower(name) = ?', [$key])->first();
        $action = $item ? 'update' : 'create';

        if ($dry) {
            return ['action' => $action, 'target_type' => 'item', 'target_id' => $item ? (int) $item->id : null];
        }

        $fields = ['price' => (int) ($p['rate'] ?? 0)];
        if (($p['description'] ?? '') !== '') {
            $fields['description'] = $p['description'];
        }
        if (($p['hsn'] ?? '') !== '' && Schema::hasColumn('items', 'hsn_sac')) {
            $fields['hsn_sac'] = mb_substr($p['hsn'], 0, 10);
        }
        if (($p['unit'] ?? '') !== '' && Schema::hasTable('units')) {
            $unit = DB::table('units')->where('company_id', $companyId)->whereRaw('lower(name) = ?', [$this->key($p['unit'])])->value('id');
            if ($unit) {
                $fields['unit_id'] = $unit;
            }
        }

        if ($item) {
            $item->update($fields);
        } else {
            $item = Item::create($fields + ['company_id' => $companyId, 'name' => $p['name'], 'creator_id' => $ctx['user_id']]);
        }

        $this->putExt($companyId, 'stock_item', $key, 'item', $item->id, $rec->payload_hash);

        return ['action' => $action, 'target_type' => 'item', 'target_id' => (int) $item->id];
    }

    protected function handleVoucher(int $companyId, $rec, array $p, array $ctx, bool $dry): array
    {
        $type = strtolower(trim((string) ($p['type'] ?? '')));
        if (! in_array($type, self::VOUCHER_TYPES, true)) {
            $why = in_array($type, self::NON_ACCOUNTING_TYPES, true) ? 'it is a stock/order document with no ledger postings' : 'the type is not supported';

            return ['action' => 'skipped', 'note' => "Voucher type '".($p['type'] ?? '')."' skipped: ".$why.' (supported: '.implode(', ', self::VOUCHER_TYPES).').'];
        }
        if (empty($p['date'])) {
            throw new ImportException('The voucher has no valid date.');
        }

        $ext = $this->ext($companyId, 'voucher', $rec->external_id);
        if ($ext && $ext->payload_hash === $rec->payload_hash && $ext->target_id) {
            return ['action' => 'unchanged', 'target_type' => 'journal_entry', 'target_id' => (int) $ext->target_id];
        }

        $entries = $p['entries'] ?? [];
        if (count($entries) < 2) {
            throw new ImportException('A voucher needs at least two ledger entries.');
        }

        $debit = 0;
        $credit = 0;
        $lines = [];
        $parts = [];
        $noteKind = null;
        foreach ($entries as $e) {
            $res = $this->resolveLedger($companyId, $e['ledger'], $ctx);
            if (! $res) {
                throw new ImportException("Ledger '".$e['ledger']."' is not in this import or a previous one; import the masters first.");
            }
            $amount = (int) $e['amount'];
            $isDebit = $e['side'] === 'Dr';
            $debit += $isDebit ? $amount : 0;
            $credit += $isDebit ? 0 : $amount;

            $line = ['debit' => $isDebit ? $amount : 0, 'credit' => $isDebit ? 0 : $amount, 'memo' => $p['narration'] !== '' ? mb_substr($p['narration'], 0, 200) : null];
            if ($res['kind'] === 'account') {
                $line['account_id'] = $res['id'];
            } else {
                $line['party'] = $res['kind'];   // resolved to the AR / AP system account below (not in a dry run)
                $line['customer_id'] = $res['kind'] === 'customer' ? $res['id'] : null;
                if (in_array($type, ['credit note', 'debit note'], true)) {
                    $noteKind = $this->noteKind($type, $res['kind'], $isDebit);
                }
            }
            $lines[] = $line;
            $parts[] = ['ledger' => $this->key($e['ledger']), 'kind' => $res['kind'], 'id' => $res['id'], 'amount' => $isDebit ? $amount : -$amount, 'entry' => $e];
        }

        if ($debit !== $credit) {
            throw new ImportException('Voucher is not balanced: debits '.number_format($debit / 100, 2).' vs credits '.number_format($credit / 100, 2).'.');
        }
        if ($debit <= 0) {
            throw new ImportException('Voucher total must be greater than zero.');
        }

        $action = $ext ? 'update' : 'create';
        if ($dry) {
            return ['action' => $action, 'target_type' => 'journal_entry', 'target_id' => $ext && $ext->target_id ? (int) $ext->target_id : null, 'note' => $noteKind];
        }

        foreach ($lines as $i => $line) {
            if (isset($line['party'])) {
                // the same resolver every other posting service uses (AR / AP system accounts)
                $lines[$i]['account_id'] = AccountResolver::system($companyId, $line['party'] === 'customer' ? 'ar' : 'ap')->id;
                unset($lines[$i]['party']);
                continue;
            }
            if (isset($line['account_id']) && ! $line['account_id']) {
                throw new ImportException('A ledger of this voucher has not been imported yet; run the batch again.');
            }
        }
        foreach ($parts as $part) {
            if ($part['kind'] !== 'account' && ! $part['id']) {
                throw new ImportException('A party of this voucher has not been imported yet; run the batch again.');
            }
        }

        // the external-id row id is the stable source id of the journal -> replaceForSource makes re-import idempotent
        $extId = $this->putExt($companyId, 'voucher', $rec->external_id, 'journal_entry', null, $rec->payload_hash);

        try {
            $entry = $this->ledger->replaceForSource($companyId, self::VOUCHER_SOURCE, $extId, [
                'date' => $p['date'],
                'memo' => trim(ucfirst($type).' '.$p['number'].' (Tally)'.($p['narration'] !== '' ? ': '.mb_substr($p['narration'], 0, 120) : '')),
                'creator_id' => $ctx['user_id'],
                'lines' => $lines,
            ]);
        } catch (LedgerException $e) {
            throw new ImportException($e->getMessage());
        }

        DB::table('tally_external_ids')->where('id', $extId)->update(['target_id' => $entry->id, 'updated_at' => now()]);

        $rows = [];
        foreach ($parts as $part) {
            $target = $part['kind'];
            if ($part['kind'] === 'account') {
                $rows[] = $this->lineRow($part['ledger'], 'account', $part['id'], $p['date'], $part['amount']);
                continue;
            }
            foreach ($this->billRows($part['entry'], $part['amount'], $p['date']) as $b) {
                $rows[] = $this->lineRow($part['ledger'], $target, $part['id'], $p['date'], $b['amount'], $b['ref'], $b['type'], $b['due']);
            }
        }
        $this->recordLines($companyId, $extId, 'voucher', $rows, (int) $entry->id);

        return ['action' => $action, 'target_type' => 'journal_entry', 'target_id' => (int) $entry->id, 'note' => $noteKind];
    }

    // ------------------------------------------------------------------------------ helpers

    /** @return array{kind:string,id:?int}|null */
    protected function resolveLedger(int $companyId, string $name, array $ctx): ?array
    {
        $key = $this->key($name);
        $ext = $this->ext($companyId, 'ledger', $key);

        if ($ext && $ext->target_id) {
            return ['kind' => $ext->target_type, 'id' => (int) $ext->target_id];
        }
        if (isset($ctx['ledgers'][$key])) {
            $kind = $this->classify($ctx['ledgers'][$key], $ctx);

            return $kind === 'unknown' ? null : ['kind' => $kind, 'id' => null];
        }

        return null;
    }

    protected function classify(array $ledger, array $ctx): string
    {
        $key = $this->key($ledger['name']);
        if (isset($ctx['party_kinds'][$key])) {
            return $ctx['party_kinds'][$key];
        }

        $parent = $this->key($ledger['parent'] ?? '');
        for ($i = 0; $i < 30 && $parent !== ''; $i++) {
            if ($parent === 'sundry debtors') {
                return 'customer';
            }
            if ($parent === 'sundry creditors') {
                return 'vendor';
            }
            $parent = $ctx['groups'][$parent] ?? '';
        }

        return $this->chainType($ledger['parent'] ?? '', $ctx) || isset($ctx['group_types'][$this->key($ledger['parent'] ?? '')]) ? 'account' : 'unknown';
    }

    protected function chainType(?string $group, array $ctx): ?string
    {
        $name = $this->key((string) $group);
        for ($i = 0; $i < 30 && $name !== ''; $i++) {
            if (isset($ctx['group_types'][$name])) {
                return $ctx['group_types'][$name];
            }
            if (isset(self::RESERVED[$name])) {
                return self::RESERVED[$name];
            }
            $name = $ctx['groups'][$name] ?? '';
        }

        return null;
    }

    protected function groupAccountId(int $companyId, ?string $parent, array $ctx): ?int
    {
        $key = $this->key((string) $parent);
        if ($key === '' || isset(self::RESERVED[$key])) {
            return null;
        }
        $ext = $this->ext($companyId, 'group', $key);

        return $ext && $ext->target_id ? (int) $ext->target_id : null;
    }

    protected function accountByName(int $companyId, string $name): ?Account
    {
        return Account::where('company_id', $companyId)->whereRaw('lower(name) = ?', [$this->key($name)])->first();
    }

    protected function createAccount(int $companyId, string $name, string $type, ?int $parentId): Account
    {
        $max = 0;
        foreach (Account::where('company_id', $companyId)->where('code', 'like', 'T%')->pluck('code') as $code) {
            if (preg_match('/^T(\d+)$/', $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return Account::create([
            'company_id' => $companyId,
            'parent_id' => $parentId,
            'code' => 'T'.str_pad((string) ($max + 1), 5, '0', STR_PAD_LEFT),
            'name' => mb_substr($name, 0, 255),
            'type' => $type,
            'is_system' => false,
            'is_active' => true,
            'description' => 'Imported from Tally',
        ]);
    }

    /** Optional opening balance: Dr/Cr the ledger against Opening Balance Equity (3900). */
    protected function postOpening(int $companyId, array $ctx, string $key, Account $account, int $openingDr): ?string
    {
        $extId = $this->putExt($companyId, 'opening', $key, 'journal_entry', null, null);

        if (! $ctx['post_opening'] || $openingDr === 0) {
            $this->ledger->replaceForSource($companyId, self::OPENING_SOURCE, $extId, null);
            $this->recordLines($companyId, $extId, 'opening', [], null);

            return null;
        }

        $equity = AccountResolver::system($companyId, 'opening_balance_equity');
        $amount = abs($openingDr);
        $entry = $this->ledger->replaceForSource($companyId, self::OPENING_SOURCE, $extId, [
            'date' => $ctx['opening_date'],
            'memo' => 'Opening balance of '.$account->name.' (Tally)',
            'creator_id' => $ctx['user_id'],
            'lines' => [
                ['account_id' => $account->id, 'debit' => $openingDr > 0 ? $amount : 0, 'credit' => $openingDr < 0 ? $amount : 0],
                ['account_id' => $equity->id, 'debit' => $openingDr < 0 ? $amount : 0, 'credit' => $openingDr > 0 ? $amount : 0],
            ],
        ]);
        DB::table('tally_external_ids')->where('id', $extId)->update(['target_id' => $entry->id]);
        $this->recordLines($companyId, $extId, 'opening', [$this->lineRow($key, 'account', (int) $account->id, $ctx['opening_date'], $openingDr)], (int) $entry->id);

        return null;
    }

    /**
     * Opening balance of a customer / vendor ledger as opening AR / AP: one journal (party line on the AR / AP system
     * account, customer tagged, against Opening Balance Equity) dated at the books' opening date, plus one
     * tally_ledger_lines row per bill (BILLALLOCATIONS.LIST) so the bill references reach the aging reports.
     * Vendor credit balances without bill-wise detail keep the earlier route (vendors.opening_balance).
     */
    protected function postPartyOpening(int $companyId, array $ctx, string $kind, $party, array $p): ?string
    {
        $key = $this->key($p['name']);
        $extId = $this->putExt($companyId, 'opening', $key, 'journal_entry', null, null);
        $bills = $p['bills'] ?? [];
        $opening = (int) ($p['opening_dr'] ?? 0);

        if (! $ctx['post_opening'] || ($opening === 0 && ! $bills)) {
            $this->ledger->replaceForSource($companyId, self::OPENING_SOURCE, $extId, null);
            $this->recordLines($companyId, $extId, 'opening', [], null);

            return null;
        }

        if ($opening === 0) {
            $opening = (int) array_sum(array_column($bills, 'amount_dr'));   // bills only: Tally requires them to add up to the opening
        }

        if ($kind === 'vendor' && $opening < 0 && ! $bills) {
            $this->ledger->replaceForSource($companyId, self::OPENING_SOURCE, $extId, null);
            $party->update(['opening_balance' => -$opening, 'opening_balance_date' => $ctx['opening_date']]);
            app(PurchasePostingService::class)->safely('vendor_opening', (int) $party->id, $companyId);
            $this->recordLines($companyId, $extId, 'opening', [$this->lineRow($key, 'vendor', (int) $party->id, $ctx['opening_date'], $opening, null, 'legacy')], null);

            return null;
        }

        $control = AccountResolver::system($companyId, $kind === 'customer' ? 'ar' : 'ap');
        $equity = AccountResolver::system($companyId, 'opening_balance_equity');
        $amount = abs($opening);
        $entry = $this->ledger->replaceForSource($companyId, self::OPENING_SOURCE, $extId, [
            'date' => $ctx['opening_date'],
            'memo' => 'Opening balance of '.$party->name.' (Tally)',
            'creator_id' => $ctx['user_id'],
            'lines' => [
                ['account_id' => $control->id, 'debit' => $opening > 0 ? $amount : 0, 'credit' => $opening < 0 ? $amount : 0,
                    'customer_id' => $kind === 'customer' ? $party->id : null, 'memo' => 'Opening balance'],
                ['account_id' => $equity->id, 'debit' => $opening < 0 ? $amount : 0, 'credit' => $opening > 0 ? $amount : 0],
            ],
        ]);
        DB::table('tally_external_ids')->where('id', $extId)->update(['target_id' => $entry->id]);

        $rows = [];
        $sum = 0;
        foreach ($bills as $b) {
            $date = $b['date'] ?: $ctx['opening_date'];
            $due = isset($b['credit_days']) ? Carbon::parse($date)->addDays((int) $b['credit_days'])->toDateString() : ($b['date'] ?: null);
            $rows[] = $this->lineRow($key, $kind, (int) $party->id, $ctx['opening_date'], (int) $b['amount_dr'], $b['ref'], 'Opening', $due);
            $sum += (int) $b['amount_dr'];
        }
        if ($sum !== $opening) {
            $rows[] = $this->lineRow($key, $kind, (int) $party->id, $ctx['opening_date'], $opening - $sum, null, 'On Account');   // un-referenced remainder
        }
        $this->recordLines($companyId, $extId, 'opening', $rows, (int) $entry->id);

        return null;
    }

    // ------------------------------------------------------------------------------ party lines, tax mapping, reports

    protected function lineRow(string $ledgerKey, string $targetType, ?int $targetId, string $date, int $amount, ?string $ref = null, ?string $type = null, ?string $due = null): array
    {
        return ['ledger_key' => mb_substr($ledgerKey, 0, 191), 'target_type' => $targetType, 'target_id' => $targetId, 'entry_date' => $date, 'amount' => $amount,
            'bill_ref' => $ref !== null && $ref !== '' ? mb_substr($ref, 0, 191) : null, 'bill_type' => $type, 'due_date' => $due];
    }

    /** Replace the tally_ledger_lines of one voucher / opening (idempotent per external id). */
    protected function recordLines(int $companyId, int $extId, string $source, array $rows, ?int $entryId): void
    {
        if (! Schema::hasTable('tally_ledger_lines')) {
            return;
        }
        DB::table('tally_ledger_lines')->where('company_id', $companyId)->where('ext_id', $extId)->delete();
        foreach ($rows as $r) {
            DB::table('tally_ledger_lines')->insert($r + ['company_id' => $companyId, 'ext_id' => $extId, 'source' => $source,
                'journal_entry_id' => $entryId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Bill rows of a party entry: Tally BILLALLOCATIONS.LIST (New Ref / Agst Ref / Advance / On Account), each with the
     * sign of its entry; whatever the allocations do not cover is an un-referenced "On Account" row.
     *
     * @return array<int, array{ref:?string,type:?string,amount:int,due:?string}>
     */
    protected function billRows(array $entry, int $signed, string $date): array
    {
        $rows = [];
        $sum = 0;
        foreach ($entry['bills'] ?? [] as $b) {
            $type = strtolower(trim((string) ($b['type'] ?? '')));
            $onAccount = $type === 'on account' || trim((string) $b['name']) === '';
            $due = ! $onAccount && $type === 'new ref' && isset($b['credit_days']) ? Carbon::parse($date)->addDays((int) $b['credit_days'])->toDateString() : null;
            $label = $onAccount ? 'On Account' : ($type === 'new ref' ? 'New Ref' : ($type === 'agst ref' ? 'Agst Ref' : ($type === 'advance' ? 'Advance' : $b['type'])));
            $rows[] = ['ref' => $onAccount ? null : $b['name'], 'type' => $label, 'amount' => (int) $b['amount_dr'], 'due' => $due];
            $sum += (int) $b['amount_dr'];
        }
        if ($sum !== $signed || ! $rows) {
            $rows[] = ['ref' => null, 'type' => $rows ? 'On Account' : null, 'amount' => $signed - $sum, 'due' => null];
        }

        return $rows;
    }

    protected function noteKind(string $type, string $partyKind, bool $partyIsDebit): string
    {
        if ($type === 'credit note') {
            return $partyKind === 'customer' && ! $partyIsDebit
                ? "Credit note = sales return: Dr sales / tax, Cr customer (same as the app's sales credit note)."
                : 'Credit note posted as written (unusual direction for this party).';
        }

        return $partyKind === 'vendor' && $partyIsDebit
            ? 'Debit note = purchase return: Dr vendor, Cr purchases / tax.'
            : 'Debit note posted as written (unusual direction for this party).';
    }

    /**
     * Which TUC Book system account a Tally Duties & Taxes (or round-off) ledger maps to, or null for a plain account.
     * Override per ledger with mapping.tax_map {ledger name: system key | 'none'}.
     */
    protected function taxTarget(array $ledger, array $ctx): ?string
    {
        $key = $this->key($ledger['name']);
        if (isset($ctx['party_kinds'][$key])) {
            return null;
        }
        if (isset($ctx['tax_map'][$key])) {
            return $ctx['tax_map'][$key] === 'none' ? null : $ctx['tax_map'][$key];
        }

        return $this->suggestTaxTarget($ledger, $ctx);
    }

    public function suggestTaxTarget(array $ledger, array $ctx): ?string
    {
        $name = $this->key($ledger['name']);
        if (preg_match('/round(ing)?[\s._-]*off|rounding/', $name)) {
            return 'rounding';
        }

        $inDuties = false;
        $parent = $this->key($ledger['parent'] ?? '');
        for ($i = 0; $i < 30 && $parent !== ''; $i++) {
            if ($parent === 'duties & taxes') {
                $inDuties = true;
                break;
            }
            $parent = $ctx['groups'][$parent] ?? '';
        }
        if (! $inDuties) {
            return null;
        }

        $head = $this->key($ledger['duty_head'] ?? '');
        $type = $this->key($ledger['tax_type'] ?? '');
        $input = (bool) preg_match('/\binput\b|\bitc\b/', $name);

        if ($type === 'tds' || preg_match('/\btds\b/', $name)) {
            return preg_match('/receivable|advance/', $name) ? null : 'tds_payable';
        }
        if ($type === 'tcs' || preg_match('/\btcs\b/', $name)) {
            return 'other_tax_payable';
        }

        $component = null;
        if ($head === 'central tax' || preg_match('/cgst|central/', $name)) {
            $component = 'cgst_payable';
        } elseif ($head === 'state tax' || $head === 'state/ut tax' || preg_match('/sgst|utgst|state/', $name)) {
            $component = 'sgst_payable';
        } elseif ($head === 'integrated tax' || preg_match('/igst|integrated/', $name)) {
            $component = 'igst_payable';
        } elseif ($head === 'cess' || preg_match('/cess/', $name)) {
            $component = 'other_tax_payable';
        }

        if ($component === null) {
            return null;
        }

        return $input ? 'input_gst' : $component;
    }

    /** What the import will do, from the parsed records alone (writes nothing): opening totals, bill-wise, tax mapping, voucher mix. */
    protected function preview(int $companyId, int $batchId, array $ctx): array
    {
        $zero = ['count' => 0, 'dr' => 0, 'cr' => 0, 'bills' => 0, 'bills_dr' => 0, 'bills_cr' => 0, 'on_account' => 0];
        $out = [
            'opening_date' => $ctx['opening_date'], 'post_opening_balances' => $ctx['post_opening'],
            'opening' => ['customers' => $zero, 'vendors' => $zero, 'accounts' => ['count' => 0, 'dr' => 0, 'cr' => 0]],
            'tax_mapping' => [], 'vouchers' => [], 'note_vouchers' => ['credit note' => 0, 'debit note' => 0],
        ];

        foreach (DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)->whereIn('kind', ['ledger', 'voucher'])->get(['kind', 'payload']) as $r) {
            $p = json_decode($r->payload, true) ?: [];

            if ($r->kind === 'voucher') {
                $type = strtolower(trim((string) ($p['type'] ?? '')));
                $out['vouchers'][$type] = ($out['vouchers'][$type] ?? 0) + 1;
                if (isset($out['note_vouchers'][$type])) {
                    $out['note_vouchers'][$type]++;
                }
                continue;
            }

            $suggest = $this->suggestTaxTarget($p, $ctx);
            $taxKey = $this->taxTarget($p, $ctx);
            if ($taxKey || $suggest) {
                $out['tax_mapping'][] = ['ledger' => $p['name'], 'suggested' => $suggest, 'effective' => $taxKey,
                    'account_code' => $taxKey ? AccountResolver::KEYS[$taxKey] : null];
            }
            $kind = $taxKey ? 'account' : $this->classify($p, $ctx);
            $bucket = $kind === 'customer' ? 'customers' : ($kind === 'vendor' ? 'vendors' : ($kind === 'account' ? 'accounts' : null));
            $bills = $p['bills'] ?? [];
            $opening = (int) ($p['opening_dr'] ?? 0) ?: (int) array_sum(array_column($bills, 'amount_dr'));
            if (! $bucket || $opening === 0) {
                continue;
            }
            $out['opening'][$bucket]['count']++;
            $out['opening'][$bucket][$opening > 0 ? 'dr' : 'cr'] += abs($opening);
            if ($bucket !== 'accounts') {
                $sum = 0;
                foreach ($bills as $b) {
                    $out['opening'][$bucket]['bills']++;
                    $out['opening'][$bucket][$b['amount_dr'] > 0 ? 'bills_dr' : 'bills_cr'] += abs((int) $b['amount_dr']);
                    $sum += (int) $b['amount_dr'];
                }
                $out['opening'][$bucket]['on_account'] += $opening - $sum;
            }
        }

        $out['skipped'] = $this->skippedReport($companyId, $batchId);

        return $out;
    }

    /** Voucher types the importer will not post, with counts (never silently dropped). */
    public function skippedReport(int $companyId, int $batchId): array
    {
        $out = [];
        foreach (DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)->where('kind', 'voucher')->get(['payload']) as $r) {
            $type = strtolower(trim((string) ((json_decode($r->payload, true) ?: [])['type'] ?? '')));
            if (! in_array($type, self::VOUCHER_TYPES, true)) {
                $out[$type] = ($out[$type] ?? 0) + 1;
            }
        }
        ksort($out);

        return $out;
    }

    protected function withBooksFrom(?string $mapping, ?string $booksFrom): ?string
    {
        if (! $booksFrom) {
            return $mapping;
        }
        $m = json_decode($mapping ?: '{}', true) ?: [];
        $m['books_from'] = $booksFrom;

        return json_encode($m);
    }

    // ------------------------------------------------------------------------------ tie-out

    /**
     * Trial-balance tie-out per Tally ledger: what the Tally file says (opening + voucher entries the importer posts,
     * Dr positive) against what the importer recorded for that ledger, plus a GL check of the journal lines themselves per
     * target account (AR / AP control accounts for the parties). Differences are listed, never plugged.
     */
    public function tieOut(int $companyId, int $batchId): array
    {
        $batch = $this->batch($companyId, $batchId);
        $ctx = $this->context($companyId, $batch);
        $expected = [];
        $unposted = [];

        foreach ($ctx['ledgers'] as $key => $l) {
            $opening = (int) ($l['opening_dr'] ?? 0) ?: (int) array_sum(array_column($l['bills'] ?? [], 'amount_dr'));
            $expected[$key] = ['ledger' => $l['name'], 'kind' => $this->taxTarget($l, $ctx) ? 'account' : $this->classify($l, $ctx),
                'tally_balance' => $ctx['post_opening'] ? $opening : 0, 'tally_closing' => $l['closing_dr'] ?? null, 'unposted_vouchers' => 0];
        }
        foreach (DB::table('tally_import_records')->where('batch_id', $batchId)->where('company_id', $companyId)->where('kind', 'voucher')->get(['payload', 'status']) as $r) {
            $v = json_decode($r->payload, true) ?: [];
            $type = strtolower(trim((string) ($v['type'] ?? '')));
            foreach ($v['entries'] ?? [] as $e) {
                $k = $this->key($e['ledger']);
                if (! isset($expected[$k])) {
                    continue;
                }
                if (in_array($type, self::VOUCHER_TYPES, true) && $r->status !== 'error') {
                    $expected[$k]['tally_balance'] += $e['side'] === 'Dr' ? (int) $e['amount'] : -(int) $e['amount'];
                } else {
                    $expected[$k]['unposted_vouchers']++;
                    $unposted[$type] = true;
                }
            }
        }

        $imported = [];
        $groups = [];
        if (Schema::hasTable('tally_ledger_lines')) {
            foreach (DB::table('tally_ledger_lines')->where('company_id', $companyId)->get(['ledger_key', 'target_type', 'target_id', 'amount', 'journal_entry_id']) as $r) {
                $imported[$r->ledger_key] = ($imported[$r->ledger_key] ?? 0) + (int) $r->amount;
                if ($r->journal_entry_id) {   // legacy vendor openings live in vendors.opening_balance, outside the tally journals
                    $g = $r->target_type === 'account' ? 'account:'.$r->target_id : $r->target_type;
                    $groups[$g] = ($groups[$g] ?? 0) + (int) $r->amount;
                }
            }
        }

        $rows = [];
        $differences = [];
        $totals = ['tally' => 0, 'imported' => 0];
        foreach ($expected as $key => $e) {
            if ($e['kind'] === 'unknown') {
                continue;
            }
            $row = $e + ['imported_balance' => $imported[$key] ?? 0];
            $row['difference'] = $row['tally_balance'] - $row['imported_balance'];
            $row['closing_vs_computed'] = $e['tally_closing'] === null ? null : $e['tally_closing'] - $e['tally_balance'];
            $totals['tally'] += $row['tally_balance'];
            $totals['imported'] += $row['imported_balance'];
            $rows[] = $row;
            if ($row['difference'] !== 0) {
                $differences[] = $row;
            }
        }

        $reversed = DB::table('journal_entries')->where('company_id', $companyId)->where('status', 'posted')->whereNotNull('reverses_entry_id')->select('reverses_entry_id');
        $glChecks = [];
        foreach ($groups as $g => $sum) {
            $accountId = $g === 'customer' ? AccountResolver::system($companyId, 'ar')->id : ($g === 'vendor' ? AccountResolver::system($companyId, 'ap')->id : (int) substr($g, 8));
            $gl = (int) DB::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
                ->where('je.company_id', $companyId)->where('jl.account_id', $accountId)->where('je.status', 'posted')
                ->whereNull('je.reverses_entry_id')->whereIn('je.source_type', [self::VOUCHER_SOURCE, self::OPENING_SOURCE])
                ->whereNotIn('je.id', $reversed)->selectRaw('coalesce(sum(jl.debit - jl.credit), 0) as b')->value('b');
            $glChecks[] = ['target' => $g, 'account_id' => (int) $accountId, 'imported_lines' => $sum, 'gl_balance' => $gl, 'difference' => $gl - $sum];
        }

        return [
            'totals' => $totals + ['difference' => $totals['tally'] - $totals['imported']],
            'ledgers' => $rows,
            'differences' => $differences,
            'gl_checks' => $glChecks,
            'gl_difference_count' => count(array_filter($glChecks, function ($c) {
                return $c['difference'] !== 0;
            })),
            'unposted_voucher_types' => array_keys($unposted),
            'note' => 'Balances are signed minor units, debit positive. Opening is included only when post_opening_balances is on.',
        ];
    }

    protected function ext(int $companyId, string $kind, string $externalId)
    {
        return DB::table('tally_external_ids')->where('company_id', $companyId)->where('kind', $kind)->where('external_id', mb_substr($externalId, 0, 191))->first();
    }

    protected function putExt(int $companyId, string $kind, string $externalId, ?string $targetType, ?int $targetId, ?string $hash): int
    {
        $externalId = mb_substr($externalId, 0, 191);
        $row = $this->ext($companyId, $kind, $externalId);

        if ($row) {
            DB::table('tally_external_ids')->where('id', $row->id)->update(array_filter([
                'target_type' => $targetType, 'target_id' => $targetId, 'payload_hash' => $hash, 'updated_at' => now(),
            ], function ($v) {
                return $v !== null;
            }));

            return (int) $row->id;
        }

        return (int) DB::table('tally_external_ids')->insertGetId([
            'company_id' => $companyId, 'kind' => $kind, 'external_id' => $externalId, 'target_type' => $targetType,
            'target_id' => $targetId, 'payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function key(?string $name): string
    {
        return mb_strtolower(trim((string) $name));
    }

    protected function safeMessage(\Throwable $e): string
    {
        // only our own validation messages reach the user verbatim; anything else is logged and generalised
        if ($e instanceof ImportException || $e instanceof LedgerException) {
            return $e->getMessage();
        }
        \Log::channel('stderr')->error('tally import record failed', ['error' => $e->getMessage()]);

        return 'Unexpected error while importing this record.';
    }
}
