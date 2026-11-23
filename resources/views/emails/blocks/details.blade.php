@if ($order->is_preorder)
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:24px 0 0;font-family:Arial,Helvetica,sans-serif;">
        <tr>
            <td class="em-text" style="padding:12px 16px;border:1px solid #AD8A50;font-size:15px;line-height:24px;color:#1B2A41;">
                <strong>This is a pre-order.</strong>
                @if ($order->preorder_expected_date)
                    It is expected around {{ $order->preorder_expected_date->format('j F Y') }}; that is our best guess, not a promise.
                @else
                    We do not have a date yet.
                @endif
                You pay cash on delivery when it arrives. No advance is needed. We will call or message you when it is ready.
                @if (filled($order->preorder_note))
                    <br>{{ $order->preorder_note }}
                @endif
            </td>
        </tr>
    </table>
@endif
@php($paymentNote = \App\Support\WalletPayments::message($order->payment_status))
@php($to = $order->recipient())
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:24px 0 0;font-family:Arial,Helvetica,sans-serif;">
    <tr>
        <td width="50%" valign="top" class="em-text" style="padding-right:16px;font-size:15px;line-height:24px;color:#1B2A41;">
            <span class="em-muted" style="font-size:13px;color:#6F675C;">Delivery address</span><br>
            {{ $to['name'] }}<br>
            {{ $to['phone'] }}<br>
            {{ $to['address'] }}<br>
            {{ implode(', ', array_filter([$to['thana'], $to['district'], $to['division']])) }}
        </td>
        <td width="50%" valign="top" class="em-text" style="font-size:15px;line-height:24px;color:#1B2A41;">
            <span class="em-muted" style="font-size:13px;color:#6F675C;">Payment</span><br>
            {{ $order->payment_method === 'cod' ? 'Cash on delivery' : (\App\Support\WalletPayments::LABELS[$order->payment_method] ?? strtoupper($order->payment_method)) }}
            @if ($paymentNote)
                <br>{{ $paymentNote }}
                @if ($order->payment_status !== 'verified' && filled($phone))
                    <br><span class="em-muted" style="font-size:13px;color:#6F675C;">Questions? Call {{ $phone }}.</span>
                @endif
            @endif
        </td>
    </tr>
</table>
