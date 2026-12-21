<?php

namespace Crater\Services\ServiceApi;

use Crater\Services\Accounting\SalesNoteService;

/**
 * SalesNoteService with exact, precomputed figures: the service API splits a refund pro-rata of the original invoice
 * (line and tax amounts that add up to the refunded total to the paisa), so the tax types must not be re-applied
 * by percent (that would drift by rounding). Everything else — numbering under the company lock, GL posting, CDNR
 * columns — is the normal sales-note logic.
 */
class ServiceSalesNotes extends SalesNoteService
{
    protected function calculate(int $companyId, array $data): array
    {
        return $data['_precomputed'] ?? parent::calculate($companyId, $data);
    }
}
