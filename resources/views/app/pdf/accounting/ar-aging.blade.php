@extends('app.pdf.accounting.layout')
@section('range')As of {{ $d($data['as_of']) }}@endsection
@section('content')
<table class="grid">
    <tr><th>Customer</th><th class="r">0-30</th><th class="r">31-60</th><th class="r">61-90</th><th class="r">90+</th><th class="r">Total</th></tr>
    @foreach ($data['customers'] as $r)
        <tr><td>{{ $r['customer_name'] }}</td>
            <td class="r">{!! $r['bucket_0_30'] ? $m($r['bucket_0_30']) : '' !!}</td>
            <td class="r">{!! $r['bucket_31_60'] ? $m($r['bucket_31_60']) : '' !!}</td>
            <td class="r">{!! $r['bucket_61_90'] ? $m($r['bucket_61_90']) : '' !!}</td>
            <td class="r">{!! $r['bucket_90_plus'] ? $m($r['bucket_90_plus']) : '' !!}</td>
            <td class="r">{!! $m($r['total']) !!}</td></tr>
    @endforeach
    <tr class="total"><td>Total</td>
        <td class="r">{!! $m($data['totals']['bucket_0_30']) !!}</td><td class="r">{!! $m($data['totals']['bucket_31_60']) !!}</td>
        <td class="r">{!! $m($data['totals']['bucket_61_90']) !!}</td><td class="r">{!! $m($data['totals']['bucket_90_plus']) !!}</td>
        <td class="r">{!! $m($data['totals']['total']) !!}</td></tr>
</table>
<p class="check">Accounts receivable per ledger: {!! $m($data['ledger_ar_balance']) !!} &middot; difference {!! $m($data['difference']) !!}
    <span class="{{ $data['reconciled'] ? 'ok' : 'bad' }}">{{ $data['reconciled'] ? 'Reconciled' : 'Not reconciled (ledger posting may be incomplete)' }}</span></p>
<p class="note">{{ $data['note'] }}</p>
@endsection
