<?php

namespace Crater\Http\Controllers\V1\Admin\Purchases;

use Crater\Services\Purchases\PurchaseNumbers;
use Illuminate\Http\Request;

class PurchaseNextNumberController extends PurchasesController
{
    public function __invoke(Request $request)
    {
        $this->guard();

        $kind = $request->get('key', 'bill');

        if (! isset(PurchaseNumbers::DEFAULTS[$kind])) {
            return $this->fail('key must be one of: '.implode(', ', array_keys(PurchaseNumbers::DEFAULTS)));
        }

        [$number, $sequence] = PurchaseNumbers::next($kind, $this->companyId());

        return response()->json(['success' => true, 'nextNumber' => $number, 'sequence_number' => $sequence]);
    }
}
