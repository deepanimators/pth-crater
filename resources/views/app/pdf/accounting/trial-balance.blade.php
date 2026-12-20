@extends('app.pdf.accounting.layout')
@section('range')As of {{ $d($data['as_of']) }}@endsection
@section('content')
<table class="grid">
    <tr><th style="width:12%">Code</th><th>Account</th><th class="r" style="width:20%">Debit</th><th class="r" style="width:20%">Credit</th></tr>
    @foreach ($data['rows'] as $r)
        <tr>
            <td>{{ $r['code'] }}</td>
            <td style="padding-left: {{ 8 + $r['level'] * 12 }}px">{{ $r['name'] }}</td>
            <td class="r">{!! $r['debit'] ? $m($r['debit']) : '' !!}</td>
            <td class="r">{!! $r['credit'] ? $m($r['credit']) : '' !!}</td>
        </tr>
    @endforeach
    <tr class="total"><td></td><td>Total</td><td class="r">{!! $m($data['total_debit']) !!}</td><td class="r">{!! $m($data['total_credit']) !!}</td></tr>
</table>
<p class="check">Debits equal credits: <span class="{{ $data['balanced'] ? 'ok' : 'bad' }}">{{ $data['balanced'] ? 'Yes' : 'NO — out of balance' }}</span></p>
@endsection
