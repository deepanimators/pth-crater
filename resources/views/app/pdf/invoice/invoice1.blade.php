<!DOCTYPE html>
<html>

<head>
    <title>{{ $isBillOfSupply ? 'Bill of Supply' : __('pdf_invoice_label') }} - {{ $invoice->invoice_number }}</title>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />

    <style type="text/css">
        body { font-family: "DejaVu Sans"; font-size: 11px; color: #111; }
        html { margin: 0; padding: 0; margin-top: 30px; }
        .text-left { text-align: left; }
        .text-right { text-align: right; }
        .wrap { padding: 0 30px; }
        .logo { display: block; }
        .doc-title { font-size: 24px; font-weight: bold; margin: 0; }
        .doc-number { font-size: 12px; font-weight: bold; margin: 2px 0; }
        .status { font-size: 12px; text-transform: uppercase; }
        .status-UNPAID { color: #E5304B; }
        .status-PARTIALLY_PAID { color: #E08A00; }
        .status-PAID { color: #1E9E57; }
        .address { font-size: 11px; line-height: 15px; color: #444; }
        .party-name { font-size: 12px; font-weight: bold; }
        .meta { font-size: 11px; line-height: 16px; }
        .items-table { margin-top: 28px; page-break-before: avoid; }
        .items-table thead { display: table-header-group; }
        tr.item-table-heading-row th {
            background: #7312AE; color: #fff; font-size: 11px; font-weight: normal;
            padding: 9px 8px;
        }
        tr.item-row td { font-size: 11px; line-height: 15px; }
        .item-cell { padding: 8px 8px 4px 8px; }
        .item-description { color: #555; font-size: 10px; line-height: 14px; }
        .totals-table { margin-top: 24px; page-break-inside: avoid; }
        .total-label { text-align: right; font-weight: bold; padding: 7px 14px 7px 0; }
        .total-value { text-align: right; padding: 7px 8px; width: 110px; }
        tr.total-band td { background: #F0F0F0; }
        .amount-words { text-align: center; font-weight: bold; margin: 28px 0 18px 0; font-size: 12px; page-break-inside: avoid; }
        .notes { font-size: 11px; line-height: 15px; page-break-inside: avoid; }
        .notes-label { font-weight: bold; font-size: 12px; margin-bottom: 4px; }
        .signature { margin-top: 50px; font-size: 11px; }
    </style>

    @if (App::isLocale('th'))
        @include('app.pdf.locale.th')
    @endif
</head>

<body>
    @php
        $gstNo = $invoice->getCustomFieldValueBySlug('CUSTOM_INVOICE_GST_NO');
    @endphp
    <div class="wrap">
        <table width="100%" cellspacing="0">
            <tr>
                <td style="vertical-align: top;">
                    @if ($logo)
                        <img class="logo" {!! pdf_logo_attrs($logo) !!} src="{{ $logo }}" alt="Company Logo">
                    @elseif ($invoice->customer->company)
                        <div class="doc-title" style="color:#7312AE">{{ $invoice->customer->company->name }}</div>
                    @endif
                </td>
                <td class="text-right" style="vertical-align: top;">
                    <p class="doc-title">{{ $isBillOfSupply ? 'BILL OF SUPPLY' : strtoupper(__('pdf_invoice_label')) }}</p>
                    <p class="doc-number"># {{ $invoice->invoice_number }}</p>
                    <span class="status status-{{ $invoice->paid_status }}">{{ str_replace('_', ' ', $invoice->paid_status) }}</span>
                </td>
            </tr>
        </table>

        <table width="100%" cellspacing="0" style="margin-top: 40px;">
            <tr>
                <td width="45%" style="vertical-align: top;" class="address">
                    {!! $company_address !!}
                </td>
                <td width="55%" class="text-right address" style="vertical-align: top;">
                    @if ($billing_address && $billing_address !== '</br>')
                        <b>@lang('pdf_bill_to')</b><br>
                        {!! $billing_address !!}
                    @endif
                    @if ($shipping_address && $shipping_address !== '</br>')
                        <br><br><b>@lang('pdf_ship_to')</b><br>
                        {!! $shipping_address !!}
                    @endif
                    <br><br>
                    <div class="meta">
                        @lang('pdf_invoice_date'): {{ $invoice->formattedInvoiceDate }}<br>
                        @lang('pdf_invoice_due_date'): {{ $invoice->formattedDueDate }}<br>
                        @if ($gstNo) GST No: {{ $gstNo }} @endif
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <div class="wrap">
        @include('app.pdf.invoice.partials.table-pth')

        @if ($paymentDetails)
            <div class="notes" style="margin-bottom: 14px;">
                <div class="notes-label">Offline Payment:</div>
                {!! $paymentDetails !!}
            </div>
        @endif

        @if ($notes)
            <div class="notes">
                <div class="notes-label">@lang('pdf_notes')</div>
                {!! $notes !!}
            </div>
        @endif

        <div class="signature">Authorized Signature ___________________________</div>
    </div>
@include('app.pdf.invoice.partials.einvoice')
</body>

</html>
