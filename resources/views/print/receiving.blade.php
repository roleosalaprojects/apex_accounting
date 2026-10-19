@extends('print.layout', ['title' => 'RECEIVING REPORT', 'number' => $receipt->number ?? '—', 'date' => $receipt->receipt_date->format('M j, Y')])

@section('head-extra')
    <div>Purchase order: {{ $order->number ?? '—' }} ({{ $order->order_date->format('M j, Y') }})</div>
    @if ($receipt->vendor_reference)<div>Vendor's ref.: {{ $receipt->vendor_reference }}</div>@endif
@endsection

@section('body')
    <table class="box">
        <tr>
            <td style="width: 18%"><strong>Received from</strong></td>
            <td>
                {{ $vendor->name }}
                @if ($vendor->tin)<span class="muted">· TIN {{ $vendor->tin }}</span>@endif
                @if ($vendor->address)<br><span class="muted">{{ $vendor->address }}</span>@endif
            </td>
        </tr>
    </table>
    <br>
    <table class="lines">
        <thead>
            <tr><th style="width: 4%">#</th><th>Description</th><th class="right">Received</th><th class="right">Ordered</th><th class="right">Received to date</th></tr>
        </thead>
        <tbody>
            @foreach ($lines as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $row['description'] }}</td>
                    <td class="right"><strong>{{ $row['qty'] }}</strong></td>
                    <td class="right">{{ $row['ordered'] }}</td>
                    <td class="right">{{ $row['received_to_date'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($receipt->notes)
        <br>
        <div class="muted">{{ $receipt->notes }}</div>
    @endif
@endsection

@section('signatories')
    <td>Prepared by<br>{{ optional($receipt->createdBy)->name }}</td>
    <td class="gap"></td>
    <td>Checked by</td>
    <td class="gap"></td>
    <td>Received by<br>{{ $receipt->received_by ?? '' }}</td>
@endsection

@section('note')
    Quantities checked against the vendor's delivery. Prices and VAT are on the vendor's invoice / our bill.
@endsection
