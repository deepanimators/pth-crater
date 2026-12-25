<?php

namespace Modules\Inventory\Services;

use Crater\Models\CompanySetting;

/**
 * Per-company inventory settings (stored in company settings, keys prefixed `inventory_`).
 * Account settings hold chart-of-accounts CODES (the ledger resolves codes per company).
 */
class InventorySettings
{
    public const DEFAULTS = [
        'inventory_valuation_method' => 'WEIGHTED_AVG',   // WEIGHTED_AVG | FIFO
        'inventory_negative_stock' => 'block',            // block | allow
        'inventory_auto_post' => 'YES',                   // post stock + COGS when invoices / bills are saved
        'inventory_asset_account' => '1400',
        'inventory_cogs_account' => '5100',
        'inventory_grni_account' => '2150',
        'inventory_adjustment_account' => '5100',
        'inventory_default_warehouse_id' => null,
    ];

    public const ENUMS = [
        'inventory_valuation_method' => ['WEIGHTED_AVG', 'FIFO'],
        'inventory_negative_stock' => ['block', 'allow'],
        'inventory_auto_post' => ['YES', 'NO'],
    ];

    public function get(int $companyId, string $key)
    {
        $value = CompanySetting::getSetting($key, $companyId);

        return ($value === null || $value === '') ? (self::DEFAULTS[$key] ?? null) : $value;
    }

    public function all(int $companyId): array
    {
        $out = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            $out[$key] = $this->get($companyId, $key);
        }

        return $out;
    }

    public function method(int $companyId): string
    {
        return $this->get($companyId, 'inventory_valuation_method') === 'FIFO' ? 'FIFO' : 'WEIGHTED_AVG';
    }

    public function allowNegative(int $companyId): bool
    {
        return $this->get($companyId, 'inventory_negative_stock') === 'allow';
    }

    public function autoPost(int $companyId): bool
    {
        return $this->get($companyId, 'inventory_auto_post') !== 'NO';
    }

    /** @return array<string,mixed> the validated values actually stored */
    public function update(int $companyId, array $values): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::DEFAULTS)) {
                continue;
            }
            if (isset(self::ENUMS[$key]) && ! in_array($value, self::ENUMS[$key], true)) {
                throw new InventoryException("Invalid value for {$key}.");
            }
            if (substr($key, -8) === '_account' && ! preg_match('/^[0-9A-Za-z\-.]{1,20}$/', (string) $value)) {
                throw new InventoryException("Invalid account code for {$key}.");
            }
            $clean[$key] = $value === null ? '' : (string) $value;
        }

        CompanySetting::setSettings($clean, $companyId);

        return $clean;
    }
}
