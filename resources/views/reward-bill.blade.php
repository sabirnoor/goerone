{{-- A5 positions align with the cropped receipt artwork in reward-bill-frame.svg.
     mPDF scales text down inside each box for long names, addresses and totals. --}}
@php
    $store = trim($sale->store_name);
    $initial = mb_strtoupper(mb_substr($store, 0, 1));
    $billNumber = 'RCPT-'.str_pad((string) $sale->redemption_id, 7, '0', STR_PAD_LEFT);
    $contact = collect([
        $sale->phone ? 'Phone  '.$sale->phone : null,
        trim((string) $sale->gst_number) ? 'GSTIN  '.$sale->gst_number : null,
    ])->filter()->implode('    ·    ');
@endphp
<style>
    @page { background-color: #eef2ff; }
    body { font-family: dejavusans; color: #0f172a; }
    div { line-height: 1.15; }
    .center { text-align: center; }
    .right { text-align: right; font-weight: bold; }
    .muted { color: #64748b; }
    .paid { color: #059669; font-weight: bold; letter-spacing: 0.8pt; text-align: center; }
</style>
<div class="center" style="position:absolute;overflow:auto;left:14.09mm;top:18.54mm;width:13.33mm;height:8.13mm;color:white;font-size:18.2pt"><b>{{ $initial }}</b></div>
<div style="position:absolute;overflow:auto;left:30.67mm;top:16.67mm;width:80.49mm;height:7.32mm;color:white;font-size:14.1pt"><b>{{ $store }}</b></div>
<div style="position:absolute;overflow:auto;left:30.67mm;top:24.32mm;width:77.23mm;height:4.06mm;color:#c7d2fe;letter-spacing:1.3pt;font-size:7pt">PAYMENT RECEIPT</div>
<div class="paid" style="position:absolute;overflow:auto;left:121.24mm;top:20.17mm;width:10.57mm;height:4.06mm;font-size:7.9pt">PAID</div>

<div class="center muted" style="position:absolute;overflow:auto;left:13.11mm;top:57.32mm;width:121.95mm;height:4.06mm;font-size:7pt;letter-spacing:1.7pt">AMOUNT PAID</div>
<div class="center" style="position:absolute;overflow:auto;left:13.11mm;top:60.17mm;width:121.95mm;height:14.63mm;font-size:33.9pt"><b>₹{{ $amount }}</b></div>
<div class="center muted" style="position:absolute;overflow:auto;left:13.11mm;top:74.4mm;width:121.95mm;height:4.88mm;font-size:7.4pt">Inclusive of GST where applicable</div>

@foreach(['Bill number' => $billNumber, 'Date issued' => now()->format('d M Y'), 'Payment status' => 'PAID', 'Amount paid' => '₹'.$amount] as $label => $value)
    @php($top = 89.03 + 10.33 * $loop->index)
    <div class="muted" style="position:absolute;overflow:auto;left:15.22mm;top:{{ $top }}mm;width:52.84mm;height:5.69mm;font-size:8.3pt">{{ $label }}</div>
    @if($label === 'Payment status')
        <div class="paid" style="position:absolute;overflow:auto;left:119.78mm;top:109.84mm;width:13.01mm;height:4.06mm;font-size:7pt">PAID</div>
    @else
        <div class="right" style="position:absolute;overflow:auto;left:67.58mm;top:{{ $top }}mm;width:65.37mm;height:5.69mm;font-size:{{ $loop->last ? 10 : 9 }}pt">{{ $value }}</div>
    @endif
@endforeach

<div style="position:absolute;overflow:auto;left:18.64mm;top:140.66mm;width:109.75mm;height:3.25mm;font-size:6.6pt;color:#284cf6;letter-spacing:1.2pt"><b>MERCHANT</b></div>
<div style="position:absolute;overflow:auto;left:18.64mm;top:144.72mm;width:109.75mm;height:4.88mm;font-size:9.5pt"><b>{{ $store }}</b></div>
<div class="muted" style="position:absolute;overflow:auto;left:18.64mm;top:150mm;width:109.75mm;height:7.32mm;font-size:7.4pt;line-height:1.3">{{ $sale->address }}</div>
<div style="position:absolute;overflow:auto;left:18.64mm;top:158.13mm;width:109.75mm;height:4.88mm;font-size:7.9pt"><b>{{ $contact }}</b></div>

<div class="center" style="position:absolute;overflow:auto;left:17.17mm;top:175.61mm;width:113.82mm;height:5.69mm;font-size:9.9pt"><b>Thank you for your purchase.</b></div>
<div class="center muted" style="position:absolute;overflow:auto;left:17.17mm;top:182.52mm;width:113.82mm;height:4.06mm;font-size:6.6pt;letter-spacing:1.2pt"><b>SYSTEM-GENERATED BILL</b></div>
<div class="center muted" style="position:absolute;overflow:auto;left:17.17mm;top:187mm;width:113.82mm;height:8.94mm;font-size:7pt;line-height:1.4">
    For the original bill or GST invoice, please contact the store directly. This payment receipt is not a tax invoice.
</div>
