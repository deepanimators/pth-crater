@extends('app.pdf.accounting.layout')
@section('range'){{ $d($data['from_date']) }} - {{ $d($data['to_date']) }}@endsection
@section('content')
@forelse ($data['accounts'] as $a)
    <table class="grid">
        <tr><th colspan="5">{{ $a['code'] }} {{ $a['name'] }}</th><th class="r">Balance</th></tr>
        <tr class="section"><td colspan="5">Opening balance</td><td class="r">{!! $m($a['opening_balance']) !!}</td></tr>
        <tr class="section"><td style="width:12%">Date</td><td style="width:14%">Entry</td><td>Memo</td><td class="r" style="width:14%">Debit</td><td class="r" style="width:14%">Credit</td><td class="r" style="width:16%"></td></tr>
        @foreach ($a['lines'] as $l)
            <tr>
                <td>{{ $d($l['date']) }}</td><td>{{ $l['number'] }}</td><td>{{ $l['memo'] }}</td>
                <td class="r">{!! $l['debit'] ? $m($l['debit']) : '' !!}</td>
                <td class="r">{!! $l['credit'] ? $m($l['credit']) : '' !!}</td>
                <td class="r">{!! $m($l['running_balance']) !!}</td>
            </tr>
        @endforeach
        <tr class="total"><td colspan="3">Closing balance</td><td class="r">{!! $m($a['period_debit'] ?? 0) !!}</td><td class="r">{!! $m($a['period_credit'] ?? 0) !!}</td><td class="r">{!! $m($a['closing_balance'] ?? 0) !!}</td></tr>
    </table>
@empty
    <p class="muted">No ledger activity in this period.</p>
@endforelse
@if ($data['has_more'])<p class="note">Showing {{ $data['limit'] }} lines of {{ $data['total_lines'] }}. Narrow the date range or choose an account.</p>@endif
@endsection
