<?php

namespace Modules\Inventory\Services;

use Crater\Models\Account;
use Crater\Services\Accounting\AccountResolver;
use Crater\Services\Accounting\LedgerService;
use Illuminate\Support\Facades\DB;

/**
 * Builds the ledger entry of a stock source (an invoice, a bill or one manual movement) from its movements and
 * posts it through the existing LedgerService (the only writer of journal tables), idempotently:
 *
 *   sale (invoice):        Dr COGS                 | Cr Inventory asset        (issue value)
 *   receipt (no bill):     Dr Inventory asset      | Cr GRNI                   (goods received not invoiced)
 *   receipt (from a bill): Dr Inventory asset      | Cr the expense account the bill debited (reclassification)
 *   adjustment:            Dr/Cr Inventory asset   | Cr/Dr adjustment account
 *   transfer:              no entry (same asset account)
 *
 * Account codes come from company settings (InventorySettings). Reversals carry the original counter account with
 * opposite signs, so a source's net journal is always the sum of all its movements.
 */
class InventoryPostingService
{
    /** @var array<int,bool> */
    protected static $ensured = [];

    protected $settings;

    public function __construct(InventorySettings $settings)
    {
        $this->settings = $settings;
    }

    /** @param string $kind grni|cogs|adjustment */
    public function counterCode(int $companyId, string $kind): string
    {
        $this->ensureAccounts($companyId);

        return (string) $this->settings->get($companyId, 'inventory_'.$kind.'_account');
    }

    public function assetCode(int $companyId): string
    {
        $this->ensureAccounts($companyId);

        return (string) $this->settings->get($companyId, 'inventory_asset_account');
    }

    /** Creates the default Inventory (1400) and GRNI (2150) accounts when the company does not have them yet. */
    public function ensureAccounts(int $companyId): void
    {
        if (isset(self::$ensured[$companyId])) {
            return;
        }

        $defaults = [
            '1400' => ['Inventory', 'asset', 'inventory', '1000'],
            '2150' => ['Goods Received Not Invoiced', 'liability', 'other_current_liability', '2000'],
        ];

        foreach (['asset', 'grni', 'cogs', 'adjustment'] as $kind) {
            $code = (string) $this->settings->get($companyId, 'inventory_'.$kind.'_account');
            if (Account::where('company_id', $companyId)->where('code', $code)->exists()) {
                continue;
            }
            if (! isset($defaults[$code])) {
                throw new InventoryException("Ledger account {$code} (inventory {$kind}) does not exist in this company's chart of accounts.");
            }
            if (! Account::where('company_id', $companyId)->where('code', $defaults[$code][3])->exists()) {
                AccountResolver::byCode($companyId, '1100');   // seeds the default chart (idempotent)
            }
            [$name, $type, $subtype, $parent] = $defaults[$code];
            Account::create([
                'company_id' => $companyId, 'parent_id' => Account::where('company_id', $companyId)->where('code', $parent)->value('id'),
                'code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $subtype, 'is_system' => false, 'is_active' => true,
            ]);
            AccountResolver::flush();
        }

        self::$ensured[$companyId] = true;
    }

    public static function forget(): void
    {
        self::$ensured = [];
    }

    /** Build + (re)post the journal of one stock source; removes it when the source nets to nothing. */
    public function syncSource(int $companyId, string $sourceType, int $sourceId): void
    {
        $entry = $this->buildEntry($companyId, $sourceType, $sourceId);

        if ($entry) {
            app(PeriodGuard::class)->assertOpen($companyId, $entry['date']);
        }

        app(LedgerService::class)->replaceForSource($companyId, 'inventory_'.$sourceType, $sourceId, $entry);
    }

    public function buildEntry(int $companyId, string $sourceType, int $sourceId): ?array
    {
        $rows = DB::table('inventory_movements')->where('company_id', $companyId)->where('source_type', $sourceType)->where('source_id', $sourceId)
            ->whereNotNull('counter_account_code')->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $counters = [];
        foreach ($rows as $r) {
            $counters[$r->counter_account_code] = ($counters[$r->counter_account_code] ?? 0) + (int) $r->value;
        }
        $net = array_sum($counters);

        $active = $rows->filter(function ($r) {
            return $r->type !== 'reversal' && ! $r->reversed_at;
        });
        $date = (string) ($active->isNotEmpty() ? $active->max('movement_date') : $rows->min('movement_date'));

        $memo = 'Inventory '.($sourceType === 'manual' ? 'movement #'.$sourceId : $sourceType.' #'.$sourceId);
        $lines = [];
        if ($net !== 0) {
            $lines[] = ['account_code' => $this->assetCode($companyId), 'debit' => max($net, 0), 'credit' => max(-$net, 0), 'memo' => $memo];
        }
        foreach ($counters as $code => $amount) {
            if ($amount !== 0) {
                $lines[] = ['account_code' => (string) $code, 'debit' => $amount < 0 ? -$amount : 0, 'credit' => $amount > 0 ? $amount : 0, 'memo' => $memo];
            }
        }

        if (count($lines) < 2) {
            return null;
        }

        return ['date' => $date, 'memo' => $memo, 'lines' => $lines];
    }
}
