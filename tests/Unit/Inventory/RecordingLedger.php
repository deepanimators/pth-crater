<?php

namespace Tests\Unit\Inventory;

use Crater\Models\JournalEntry;
use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\LedgerService;

/** Test double: keeps the latest entry per source (like replaceForSource) and enforces "debits = credits". */
class RecordingLedger extends LedgerService
{
    /** @var array<string,array> "company:type:id" => entry */
    public $entries = [];

    public function replaceForSource(int $companyId, string $sourceType, int $sourceId, ?array $entryData): ?JournalEntry
    {
        $key = $companyId.':'.$sourceType.':'.$sourceId;
        unset($this->entries[$key]);

        if ($entryData === null) {
            return null;
        }

        $debit = array_sum(array_column($entryData['lines'], 'debit'));
        $credit = array_sum(array_column($entryData['lines'], 'credit'));
        if ($debit !== $credit || $debit <= 0 || count($entryData['lines']) < 2) {
            throw new LedgerException("Entry is not balanced: {$debit} vs {$credit}");
        }

        $this->entries[$key] = $entryData;

        return new JournalEntry();
    }

    /** Net balance (debit - credit) of an account code over all recorded entries of a company. */
    public function net(int $companyId, string $code): int
    {
        $sum = 0;
        foreach ($this->entries as $key => $entry) {
            if (strpos($key, $companyId.':') !== 0) {
                continue;
            }
            foreach ($entry['lines'] as $line) {
                if ($line['account_code'] === $code) {
                    $sum += $line['debit'] - $line['credit'];
                }
            }
        }

        return $sum;
    }
}
