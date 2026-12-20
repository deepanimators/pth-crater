<?php

namespace Crater\Services\Accounting;

use DomainException;

/**
 * Raised for business-rule violations in the ledger (unbalanced entry, inactive account, ...).
 * Controllers translate it to an HTTP 422.
 */
class LedgerException extends DomainException
{
}
