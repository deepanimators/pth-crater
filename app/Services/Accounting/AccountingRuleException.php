<?php

namespace Crater\Services\Accounting;

/** A business rule of the accounting module was broken (rendered as a 422, never a 500). */
class AccountingRuleException extends \RuntimeException
{
    public function render($request)
    {
        return response()->json(['success' => false, 'error' => 'accounting_rule', 'message' => $this->getMessage()], 422);
    }
}
