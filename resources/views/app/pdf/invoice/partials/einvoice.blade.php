{{-- E-invoice (GST IRN + signed QR). Rendered only when the gst-compliance module stored a generated IRN for this invoice.
     The QR is an SVG data URI (dompdf draws it as vector; no GD / JPEG needed). --}}
@php
    $einv = class_exists(\Modules\GstCompliance\EInvoice\EInvoicePdf::class)
        ? \Modules\GstCompliance\EInvoice\EInvoicePdf::forInvoice($invoice->company_id, $invoice->id)
        : null;
@endphp
@if ($einv)
    <div style="padding: 0 30px; margin-top: 16px; page-break-inside: avoid;">
        <table width="100%" cellspacing="0" style="border-top: 1px solid #bbb;">
            <tr>
                @if ($einv['qr'])
                    <td width="112" style="vertical-align: top; padding-top: 8px;">
                        <img src="{{ $einv['qr'] }}" width="104" height="104" alt="E-invoice QR">
                    </td>
                @endif
                <td style="vertical-align: top; padding-top: 8px; font-size: 9px; line-height: 13px; color: #333;">
                    <div style="font-weight: bold; font-size: 10px;">E-Invoice (GST)</div>
                    <div>IRN: {{ $einv['irn'] }}</div>
                    <div>Ack No: {{ $einv['ack_no'] }} &nbsp; Ack Date: {{ $einv['ack_date'] }}</div>
                </td>
            </tr>
        </table>
    </div>
@endif
