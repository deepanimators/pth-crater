@extends('app.pdf.accounting.layout')
@section('range'){{ $d($data['from_date']) }} - {{ $d($data['to_date']) }}@endsection
@php
    $cmp = ! empty($data['compare_from_date']);
    $cols = $cmp ? 3 : 2;
    $blocks = [
        ['Operating income', 'operating_income', 'total_operating_income'],
        ['Other income', 'other_income', 'total_other_income'],
        ['Cost of goods sold', 'cost_of_goods', 'total_cost_of_goods'],
        ['Operating expenses', 'operating_expenses', 'total_operating_expenses'],
    ];
@endphp
@section('content')
<table class="grid">
    <tr><th>Account</th><th class="r" style="width:22%">{{ $d($data['from_date']) }} - {{ $d($data['to_date']) }}</th>@if($cmp)<th class="r" style="width:22%">{{ $d($data['compare_from_date']) }} - {{ $d($data['compare_to_date']) }}</th>@endif</tr>
    @foreach ($blocks as [$label, $key, $totalKey])
        <tr class="section"><td colspan="{{ $cols }}">{{ $label }}</td></tr>
        @foreach ($data['sections'][$key] as $r)
            <tr><td style="padding-left:16px">{{ trim($r['code'].' '.$r['name']) }}</td><td class="r">{!! $m($r['amount']) !!}</td>@if($cmp)<td class="r">{!! $m($r['compare_amount'] ?? 0) !!}</td>@endif</tr>
        @endforeach
        <tr class="sub"><td>Total {{ strtolower($label) }}</td><td class="r">{!! $m($data[$totalKey]) !!}</td>@if($cmp)<td class="r">{!! $m($data['compare'][$totalKey] ?? 0) !!}</td>@endif</tr>
        @if ($key === 'cost_of_goods')
            <tr class="sub"><td>Gross profit</td><td class="r">{!! $m($data['gross_profit']) !!}</td>@if($cmp)<td class="r">{!! $m($data['compare']['gross_profit'] ?? 0) !!}</td>@endif</tr>
        @endif
    @endforeach
    <tr class="total"><td>Net income</td><td class="r">{!! $m($data['net_income']) !!}</td>@if($cmp)<td class="r">{!! $m($data['compare']['net_income'] ?? 0) !!}</td>@endif</tr>
</table>
@endsection
