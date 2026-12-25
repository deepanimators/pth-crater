<?php

namespace Modules\Inventory\Services;

/** A business-rule failure (insufficient stock, locked period, bad input). Controllers map it to HTTP 422. */
class InventoryException extends \RuntimeException
{
}
