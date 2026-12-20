@extends('app.pdf.accounting.layout')
@section('range')As of {{ $d($data['as_of']) }}@endsection
@php
    $cmp = ! empty($data['compare_as_of']);
    $titles = [
        'current_assets' => 'Current assets', 'fixed_assets' => 'Fixed assets',
        'current_liabilities' => 'Current liabilities', 'long_term_liabilities' => 'Long-term liabilities',
        'equity' => 'Equity',
    ];
    $sum = function ($rows, $key) { return array_sum(array_column($rows, $key)); };
@endphp
@section('content')
<table class="grid">
    <tr><th>Account</th><th class="r" style="width:22%">{{ $d($data['as_of']) }}</th>@if($cmp)<th class="r" style="width:22%">{{ $d($data['compare_as_of']) }}</th>@endif</tr>
    @foreach ([['Assets', ['current_assets','fixed_assets'], 'total_assets'], ['Liabilities', ['current_liabilities','long_term_liabilities'], 'total_liabilities'], ['Equity', ['equity'], 'total_equity']] as [$group, $keys, $totalKey])
        <tr class="section"><td colspan="{{ $cmp ? 3 : 2 }}">{{ $group }}</td></tr>
        @foreach ($keys as $key)
            @if (count($data['sections'][$key]))
                @if (count($keys) > 1)<tr><td colspan="{{ $cmp ? 3 : 2 }}" class="muted">{{ $titles[$key] }}</td></tr>@endif
                @foreach ($data['sections'][$key] as $r)
                    <tr><td style="padding-left:16px">{{ trim($r['code'].' '.$r['name']) }}</td><td class="r">{!! $m($r['balance']) !!}</td>@if($cmp)<td class="r">{!! $m($r['compare_balance'] ?? 0) !!}</td>@endif</tr>
                @endforeach
            @endif
        @endforeach
        <tr class="sub"><td>Total {{ strtolower($group) }}</td><td class="r">{!! $m($data[$totalKey]) !!}</td>@if($cmp)<td class="r">{!! $m($data['compare'][$totalKey] ?? 0) !!}</td>@endif</tr>
    @endforeach
    <tr class="total"><td>Total liabilities and equity</td><td class="r">{!! $m($data['total_liabilities_and_equity']) !!}</td>@if($cmp)<td class="r">{!! $m($data['compare']['total_liabilities_and_equity'] ?? 0) !!}</td>@endif</tr>
</table>
<p class="check">Assets = Liabilities + Equity: <span class="{{ $data['balanced'] ? 'ok' : 'bad' }}">{{ $data['balanced'] ? 'Yes' : 'NO — out of balance' }}</span></p>
<p class="note">Current year earnings run from {{ $d($data['fiscal_year_start']) }} to the report date; earlier years roll into retained earnings automatically.</p>
@endsection
