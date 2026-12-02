<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Order update</title>
</head>
<body style="margin:0;background:#f3f6f8;color:#202b38;font-family:Arial,sans-serif;line-height:1.5">
    <div style="max-width:640px;margin:24px auto;padding:28px;background:#fff;border:1px solid #e5eaf0;border-radius:12px">
        <p style="margin:0 0 6px;color:#23869c;font-weight:bold">{{ $restaurantName ?: 'Restaurant' }}</p>
        <h1 style="margin:0 0 12px;font-size:24px">{{ $decision === 'accept' ? 'Your order is confirmed' : 'Your order was declined' }}</h1>
        <p>Order <strong>{{ $order->order_number }}</strong></p>
        @if ($decision === 'reject' && $reason)
            <p><strong>Reason:</strong> {{ $reason }}</p>
        @elseif ($decision === 'accept')
            <p>The restaurant has accepted your order and sent it to the kitchen.</p>
        @endif

        <h2 style="margin:24px 0 8px;font-size:18px">Order details</h2>
        <table style="width:100%;border-collapse:collapse">
            <thead><tr><th style="padding:8px 0;text-align:left;border-bottom:1px solid #e5eaf0">Menu item</th><th style="padding:8px 0;text-align:center;border-bottom:1px solid #e5eaf0">Qty</th><th style="padding:8px 0;text-align:right;border-bottom:1px solid #e5eaf0">Amount</th></tr></thead>
            <tbody>
            @foreach ($order->items as $item)
                <tr>
                    <td style="padding:8px 0;border-bottom:1px solid #edf0f3">
                        {{ $item->item_name }}@if ($item->variant_name) ({{ $item->variant_name }})@endif
                        @if ($item->addons->isNotEmpty())<br><small>Add-ons: {{ $item->addons->pluck('addon_name')->implode(', ') }}</small>@endif
                    </td>
                    <td style="padding:8px 0;text-align:center;border-bottom:1px solid #edf0f3">{{ $item->quantity }}</td>
                    <td style="padding:8px 0;text-align:right;border-bottom:1px solid #edf0f3">BDT {{ number_format((float) $item->line_total, 2) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p style="text-align:right;font-size:18px"><strong>Total: BDT {{ number_format((float) $order->total_amount, 2) }}</strong></p>
        <p>Payment: {{ $order->paymentMethodLabel() }} | {{ $order->paymentStatusLabel() }}</p>
        @if ($order->order_note)<p><strong>Your note:</strong> {{ $order->order_note }}</p>@endif
    </div>
</body>
</html>
