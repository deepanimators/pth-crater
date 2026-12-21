<?php

namespace Crater\Services\Accounting;

use Crater\Models\Payment;
use Crater\Models\PaymentAdvance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer advances: the part of a payment that is not applied to an invoice (no invoice chosen, or
 * more than the invoice still owed). The payment journal (Dr bank, Cr AR for the whole amount) is
 * unchanged; the advance simply leaves a credit balance on the customer's AR that can later be applied
 * to an invoice (no journal) or refunded (Dr AR, Cr bank, see CreditSettlementService).
 */
class PaymentAdvanceService
{
    protected static $available;

    /** false until the migration created payment_advances (the app keeps working without it) */
    public static function available(): bool
    {
        if (self::$available === null) {
            try {
                self::$available = Schema::hasTable('payment_advances');
            } catch (\Throwable $e) {
                self::$available = false;
            }
        }

        return self::$available;
    }

    public static function forget(): void
    {
        self::$available = null;
    }

    public static function find(int $paymentId): ?PaymentAdvance
    {
        return self::available() ? PaymentAdvance::where('payment_id', $paymentId)->first() : null;
    }

    /** part of the payment that went to its invoice */
    public static function appliedToInvoice($payment): int
    {
        $advance = self::find((int) $payment->id);

        return max(0, (int) $payment->amount - ($advance ? (int) $advance->amount : 0));
    }

    /** refuse changes that would drop the advance below what was already applied or refunded */
    public static function assertCanShrinkTo(Payment $payment, int $newUnapplied): void
    {
        $advance = self::find((int) $payment->id);

        if ($advance && (int) $advance->settled_amount > $newUnapplied) {
            throw new AccountingRuleException('This payment has '.number_format($advance->settled_amount / 100, 2).' of its advance already applied or refunded. Undo those first.');
        }
    }

    public static function assertDeletable(Payment $payment): void
    {
        $advance = self::find((int) $payment->id);

        if ($advance && (int) $advance->settled_amount > 0) {
            throw new AccountingRuleException('This payment has an advance that was applied or refunded. Undo those first.');
        }
    }

    /** record/update the unapplied part of a payment (0 removes the row) */
    public static function sync(Payment $payment, int $unapplied): void
    {
        if (! self::available()) {
            return;
        }

        $row = PaymentAdvance::where('payment_id', $payment->id)->first();

        if ($unapplied <= 0) {
            if ($row) {
                $row->delete();
            }

            return;
        }

        if ($row) {
            $row->update(['amount' => $unapplied, 'customer_id' => $payment->customer_id]);

            return;
        }

        PaymentAdvance::create([
            'company_id' => $payment->company_id,
            'payment_id' => $payment->id,
            'customer_id' => $payment->customer_id,
            'amount' => $unapplied,
            'settled_amount' => 0,
        ]);
    }

    public static function recompute(int $paymentId): void
    {
        $settled = (int) DB::table('credit_settlements')->where('source_type', 'payment')->where('source_id', $paymentId)->sum('amount');
        DB::table('payment_advances')->where('payment_id', $paymentId)->update(['settled_amount' => $settled, 'updated_at' => now()]);
    }
}
