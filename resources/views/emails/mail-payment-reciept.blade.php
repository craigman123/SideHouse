<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Receipt</title>
</head>
<body style="margin:0; padding:0; background-color:#0A0A0A; font-family:Arial, Helvetica, sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#0A0A0A; padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px; width:100%; background-color:#141414; border:1px solid #303030; border-radius:16px; overflow:hidden;">
                    <tr>
                        <td style="background-color:#101010; border-bottom:1px solid #303030; padding:24px 28px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td style="font-size:18px; font-weight:800; color:#FFFFFF;">Side House Paddlers</td>
                                    <td align="right" style="font-size:12px; font-weight:700; color:#009D57; text-transform:uppercase; letter-spacing:0.04em;">
                                        &#10003; Payment confirmed
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px 28px 8px;">
                            <h1 style="margin:0 0 8px; font-size:22px; color:#FFFFFF;">
                                Thanks, {{ $bookings->first()->customer_name }}!
                            </h1>
                            <p style="margin:0; font-size:14px; color:#B3B3B3; line-height:1.6;">
                                Your payment is confirmed. Keep this receipt for your records.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 28px 0;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#101010; border:1px solid #303030; border-radius:12px;">
                                <tr>
                                    <td style="padding:14px 18px;">
                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                            <tr>
                                                <td style="padding:5px 0; font-size:13px; color:#A0A0A0;">Receipt number</td>
                                                <td align="right" style="padding:5px 0; font-size:13px; color:#FFFFFF; font-weight:700;">{{ $receipt->receipt_number }}</td>
                                            </tr>
                                            <tr>
                                                <td style="padding:5px 0; font-size:13px; color:#A0A0A0;">Payment method</td>
                                                <td align="right" style="padding:5px 0; font-size:13px; color:#FFFFFF; font-weight:700;">
                                                    {{ (float) $paymentReference->amount <= 0 ? 'CREDITS' : strtoupper($paymentReference->payment_method) }}
                                                </td>
                                            </tr>
                                            <tr>
                                                <td style="padding:5px 0; font-size:13px; color:#A0A0A0;">Payment reference</td>
                                                <td align="right" style="padding:5px 0; font-size:13px; color:#FFFFFF; font-weight:700;">
                                                    {{ $paymentReference->payment_reference ?? $paymentReference->id }}
                                                </td>
                                            </tr>
                                            <tr>
                                                <td style="padding:5px 0; font-size:13px; color:#A0A0A0;">Confirmed on</td>
                                                <td align="right" style="padding:5px 0; font-size:13px; color:#FFFFFF; font-weight:700;">
                                                    {{ optional($paymentReference->confirmed_at)->timezone('Asia/Manila')->format('F j, Y g:i A') ?? '—' }}
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px 28px 0;">
                            <p style="margin:0 0 12px; font-size:12px; font-weight:700; color:#009D57; text-transform:uppercase; letter-spacing:0.04em;">
                                Booking details
                            </p>
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                                <tr>
                                    <th align="left" style="padding:0 8px 8px 0; font-size:11px; color:#858585; text-transform:uppercase; border-bottom:1px solid #303030;">Court</th>
                                    <th align="left" style="padding:0 8px 8px 0; font-size:11px; color:#858585; text-transform:uppercase; border-bottom:1px solid #303030;">Date &amp; time</th>
                                    <th align="right" style="padding:0 0 8px; font-size:11px; color:#858585; text-transform:uppercase; border-bottom:1px solid #303030;">Amount</th>
                                </tr>
                                @foreach ($bookings as $booking)
                                    <tr>
                                        <td style="padding:12px 8px 12px 0; font-size:13px; color:#FFFFFF; border-bottom:1px solid #303030; vertical-align:top;">
                                            {{ $booking->court?->name ?? 'Court' }}
                                        </td>
                                        <td style="padding:12px 8px 12px 0; font-size:13px; color:#FFFFFF; border-bottom:1px solid #303030; vertical-align:top;">
                                            @if ($booking->slots->isNotEmpty())
                                                @foreach ($booking->slots as $slot)
                                                    {{ $slot->date->format('M j, Y') }}<br>
                                                    <span style="color:#A0A0A0; font-size:12px;">
                                                        {{ \Carbon\Carbon::parse($slot->start_time)->format('g:i A') }}
                                                        &ndash;
                                                        {{ \Carbon\Carbon::parse($slot->end_time)->format('g:i A') }}
                                                    </span>@if (!$loop->last)<br><br>@endif
                                                @endforeach
                                            @else
                                                {{ $booking->date->format('M j, Y') }}<br>
                                                <span style="color:#A0A0A0; font-size:12px;">
                                                    {{ \Carbon\Carbon::parse($booking->start_time)->format('g:i A') }}
                                                    &ndash;
                                                    {{ \Carbon\Carbon::parse($booking->end_time)->format('g:i A') }}
                                                </span>
                                            @endif
                                        </td>
                                        <td align="right" style="padding:12px 0; font-size:13px; color:#FFFFFF; border-bottom:1px solid #303030; vertical-align:top; white-space:nowrap;">
                                            &#8369;{{ number_format((float) $booking->amount, 2) }}
                                        </td>
                                    </tr>
                                @endforeach
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 28px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#102219; border:1px solid #009D57; border-radius:12px;">
                                <tr>
                                    <td style="padding:14px 18px; font-size:13px; color:#D6D6D6; line-height:1.7;">
                                        <strong style="color:#FFFFFF;">Booking total</strong>
                                        <span style="float:right; color:#FFFFFF;">&#8369;{{ number_format((float) $bookings->sum('amount'), 2) }}</span><br>
                                        @if ($couponRedemption)
                                            <strong style="color:#FFFFFF;">Coupon{{ $couponRedemption->coupon?->plan?->name ? ' — '.$couponRedemption->coupon->plan->name : '' }}</strong>
                                            <span style="float:right; color:#FFFFFF;">−&#8369;{{ number_format((float) $couponRedemption->discount_amount, 2) }}</span><br>
                                        @endif
                                        <strong style="color:#FFFFFF;">Credits applied</strong>
                                        <span style="float:right; color:#FFFFFF;">&#8369;{{ number_format((float) $paymentReference->given_used + (float) $paymentReference->reserved_used, 2) }}</span><br>
                                        <span>Given credits: &#8369;{{ number_format((float) $paymentReference->given_used, 2) }}</span><br>
                                        <span>Reserved credits: &#8369;{{ number_format((float) $paymentReference->reserved_used, 2) }}</span><br>
                                        <strong style="color:#FFFFFF;">Cash paid</strong>
                                        <span style="float:right; color:#009D57; font-weight:800;">
                                            &#8369;{{ number_format((float) ($paymentReference->cash_paid ?: $paymentReference->amount), 2) }}
                                        </span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:0 28px 24px;">
                            <p style="margin:0 0 12px; font-size:13px; color:#D6D6D6;">Scan to verify this receipt</p>
                            <img src="cid:receipt-qr@sidehouse" width="200" height="200" alt="Receipt verification QR code" style="display:block; width:200px; height:200px; border:8px solid #FFFFFF; border-radius:8px;">
                            <p style="margin:12px 0 0; font-size:13px; color:#FFFFFF;">
                                Receipt number: <strong>{{ $receipt->receipt_number }}</strong>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:18px 28px 28px; border-top:1px solid #303030;">
                            <p style="margin:0; font-size:12px; color:#858585; line-height:1.6;">
                                If anything above looks wrong, reply to this email and we'll help. This is an automated payment receipt.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
