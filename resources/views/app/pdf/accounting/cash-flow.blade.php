@extends('app.pdf.accounting.layout')
@section('range'){{ $d($data['from_date']) }} - {{ $d($data['to_date']) }}@endsection
@section('content')
<table class="grid">
    <tr><th>Cash flow (indirect method)</th><th class="r" style="width:24%">Amount</th></tr>
    <tr class="section"><td colspan="2">Operating activities</td></tr>
    <tr><td style="padding-left:16px">Net income</td><td class="r">{!! $m($data['net_income']) !!}</td></tr>
    @foreach ($data['operating_adjustments'] as $r)
        <tr><td style="padding-left:16px">{{ $r['amount'] >= 0 ? 'Decrease / add-back:' : 'Increase / deduction:' }} {{ $r['name'] }}</td><td class="r">{!! $m($r['amount']) !!}</td></tr>
    @endforeach
    <tr class="sub"><td>Net cash from operating activities</td><td class="r">{!! $m($data['net_operating']) !!}</td></tr>
    <tr class="section"><td colspan="2">Investing activities</td></tr>
    @foreach ($data['investing'] as $r)
        <tr><td style="padding-left:16px">{{ $r['name'] }}</td><td class="r">{!! $m($r['amount']) !!}</td></tr>
    @endforeach
    <tr class="sub"><td>Net cash from investing activities</td><td class="r">{!! $m($data['net_investing']) !!}</td></tr>
    <tr class="section"><td colspan="2">Financing activities</td></tr>
    @foreach ($data['financing'] as $r)
        <tr><td style="padding-left:16px">{{ $r['name'] }}</td><td class="r">{!! $m($r['amount']) !!}</td></tr>
    @endforeach
    <tr class="sub"><td>Net cash from financing activities</td><td class="r">{!! $m($data['net_financing']) !!}</td></tr>
    <tr class="sub"><td>Net change in cash</td><td class="r">{!! $m($data['net_change']) !!}</td></tr>
    <tr><td>Opening cash</td><td class="r">{!! $m($data['opening_cash']) !!}</td></tr>
    <tr class="total"><td>Closing cash</td><td class="r">{!! $m($data['closing_cash']) !!}</td></tr>
</table>
<p class="check">Closing cash per ledger (cash + bank accounts): {!! $m($data['ledger_closing_cash']) !!} &middot; difference {!! $m($data['check_difference']) !!}
    <span class="{{ $data['balanced'] ? 'ok' : 'bad' }}">{{ $data['balanced'] ? 'Reconciled' : 'NOT reconciled' }}</span></p>
@endsection
