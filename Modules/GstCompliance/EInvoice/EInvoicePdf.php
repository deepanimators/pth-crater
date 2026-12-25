<?php

namespace Modules\GstCompliance\EInvoice;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\GstCompliance\Qr\QrRenderer;

/**
 * Data for the IRN / QR block on the invoice PDF. Shown whenever a generated IRN exists (never paywalled: it is the customer's
 * own legal data). dompdf in the Vercel runtime has no GD, so the QR is an SVG data URI that dompdf draws as vector graphics.
 * Never throws: a failing QR must not break invoice PDFs; the IRN text is shown anyway.
 */
class EInvoicePdf
{
    /** @return array{irn:string,ack_no:string,ack_date:string,qr:?string}|null */
    public static function forInvoice($companyId, $invoiceId): ?array
    {
        try {
            if (! $companyId || ! $invoiceId || ! Schema::hasTable('gst_einvoices')) {
                return null;
            }

            $row = DB::table('gst_einvoices')->where('company_id', $companyId)->where('invoice_id', $invoiceId)->where('status', 'generated')->first();
            if (! $row || ! $row->irn) {
                return null;
            }

            $qr = null;
            if ($row->signed_qr) {
                try {
                    $qr = QrRenderer::dataUri($row->signed_qr);
                } catch (\Throwable $e) {
                    $qr = null;
                }
            }

            return ['irn' => $row->irn, 'ack_no' => (string) $row->ack_no, 'ack_date' => (string) $row->ack_date, 'qr' => $qr];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
