@php
    $currency = $invoice->customer->currency;
    $hasTax = $invoice->tax_per_item === 'YES' && ! $isBillOfSupply;
    $hasDiscount = $invoice->discount_per_item === 'YES';
    $total = $invoice->total / 100;
    $words = null;
    if (extension_loaded('intl') && class_exists(\NumberFormatter::class)) {
        $fmt = new \NumberFormatter('en', \NumberFormatter::SPELLOUT);
        $whole = (int) floor($total);
        $minor = (int) round(($total - $whole) * 100);
        $unit = $currency->code === 'INR' ? 'Rupees' : $currency->code;
        $words = ucwords($fmt->format($whole)).' '.$unit;
        if ($minor) {
            $words .= ' and '.ucwords($fmt->format($minor)).' '.($currency->code === 'INR' ? 'Paise' : 'Cents');
        }
        $words .= ' Only';
    }
    $index = 1;
    $colspan = 5 + $customFields->count() + ($hasDiscount ? 1 : 0) + ($hasTax ? 1 : 0) - 1;
@endphp
<table width="100%" class="items-table" cellspacing="0" border="0">
    <thead>
    <tr class="item-table-heading-row">
        <th width="4%" class="text-left item-table-heading">#</th>
        <th class="text-left item-table-heading">@lang('pdf_items_label')</th>
        @foreach($customFields as $field)
            <th class="text-right item-table-heading">{{ $field->label }}</th>
        @endforeach
        <th class="text-right item-table-heading">@lang('pdf_quantity_label')</th>
        <th class="text-right item-table-heading">@lang('pdf_price_label')</th>
        @if($hasDiscount)
            <th class="text-right item-table-heading">@lang('pdf_discount_label')</th>
        @endif
        @if($hasTax)
            <th class="text-right item-table-heading">@lang('pdf_tax_label')</th>
        @endif
        <th class="text-right item-table-heading">@lang('pdf_amount_label')</th>
    </tr>
    </thead>
    @foreach ($invoice->items as $item)
        <tr class="item-row">
            <td class="item-cell text-left" style="vertical-align: top;">{{ $index++ }}</td>
            <td class="item-cell text-left" style="vertical-align: top;">
                <b>{{ $item->name }}</b>
            </td>
            @foreach($customFields as $field)
                <td class="item-cell text-right" style="vertical-align: top;">{{ $item->getCustomFieldValueBySlug($field->slug) }}</td>
            @endforeach
            <td class="item-cell text-right" style="vertical-align: top;">{{ $item->quantity + 0 }} @if($item->unit_name) {{ $item->unit_name }} @endif</td>
            <td class="item-cell text-right" style="vertical-align: top;">{!! format_money_pdf($item->price, $currency) !!}</td>
            @if($hasDiscount)
                <td class="item-cell text-right" style="vertical-align: top;">
                    @if($item->discount_type === 'fixed') {!! format_money_pdf($item->discount_val, $currency) !!} @else {{ $item->discount + 0 }}% @endif
                </td>
            @endif
            @if($hasTax)
                <td class="item-cell text-right" style="vertical-align: top;">{!! format_money_pdf($item->tax, $currency) !!}</td>
            @endif
            <td class="item-cell text-right" style="vertical-align: top;">{!! format_money_pdf($item->total, $currency) !!}</td>
        </tr>
        {{-- one row per description line so long descriptions can break across pages --}}
        @foreach (preg_split('/\r\n|\r|\n/', trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", (string) $item->description))))) as $line)
            @if (trim($line) !== '')
                <tr class="item-row">
                    <td></td>
                    <td class="item-description" colspan="{{ $colspan }}" style="padding: 0 8px 1px 8px;">{{ $line }}</td>
                </tr>
            @endif
        @endforeach
    @endforeach
</table>

<table width="100%" cellspacing="0" border="0" class="totals-table">
    <tr>
        <td width="55%"></td>
        <td class="total-label">@lang('pdf_subtotal')</td>
        <td class="total-value">{!! format_money_pdf($invoice->sub_total, $currency) !!}</td>
    </tr>
    @if($invoice->discount > 0 && $invoice->discount_per_item === 'NO')
        <tr>
            <td></td>
            <td class="total-label">@lang('pdf_discount_label') @if($invoice->discount_type === 'percentage') ({{ $invoice->discount + 0 }}%) @endif</td>
            <td class="total-value">{!! format_money_pdf($invoice->discount_val, $currency) !!}</td>
        </tr>
    @endif
    @foreach ($isBillOfSupply ? [] : ($hasTax ? $taxes : $invoice->taxes) as $tax)
        <tr>
            <td></td>
            <td class="total-label">{{ $tax->name.' ('.($tax->percent + 0).'%)' }}</td>
            <td class="total-value">{!! format_money_pdf($tax->amount, $currency) !!}</td>
        </tr>
    @endforeach
    <tr class="total-band">
        <td></td>
        <td class="total-label">@lang('pdf_total')</td>
        <td class="total-value">{!! format_money_pdf($invoice->total, $currency) !!}</td>
    </tr>
    <tr>
        <td></td>
        <td class="total-label">Amount Due</td>
        <td class="total-value">{!! format_money_pdf($invoice->due_amount, $currency) !!}</td>
    </tr>
</table>

@if($words)
    <p class="amount-words">With words: {{ $words }}</p>
@endif
