<?php

namespace Modules\Privacy\Http\Controllers;

use Modules\Privacy\Services\PrincipalData;
use Modules\Privacy\Services\PrivacyAudit;

class PrincipalsController extends PrivacyController
{
    /** Direct export of one principal's data, without a request (e.g. the owner answers an e-mailed question). Audit-logged. */
    public function export(string $type, int $id, PrincipalData $data)
    {
        $this->guard('export');

        return $this->attempt(function () use ($type, $id, $data) {
            $export = $data->export($this->companyId(), $type, $id);
            PrivacyAudit::log('privacy.export', $this->companyId(), ucfirst($type), $id, 'Personal data export', ['row_counts' => $export['row_counts']]);

            return response()->json($export);
        });
    }
}
