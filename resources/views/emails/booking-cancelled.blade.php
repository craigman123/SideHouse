<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Your booking is now cancelled</title>
</head>
<body style="margin:0;padding:24px;background:#f4f4f4;color:#222;font-family:Arial,sans-serif;">
    <main style="max-width:600px;margin:0 auto;padding:32px;background:#fff;border-radius:8px;">
        <h1 style="margin:0 0 16px;font-size:24px;">Your booking is now cancelled</h1>
        <p>Hello {{ $customerName }},</p>
        <p>Your booking{{ count($bookings) > 1 ? 's' : '' }} {{ count($bookings) > 1 ? 'were' : 'was' }} cancelled by {{ $cancelledBy }}.</p>

        @foreach ($bookings as $booking)
            <section style="margin:20px 0;padding:16px;border:1px solid #ddd;border-radius:6px;">
                <p style="margin:0 0 8px;"><strong>{{ $booking['court'] }}</strong></p>
                <p style="margin:0 0 8px;">{{ $booking['date'] }}, {{ $booking['start_time'] }}–{{ $booking['end_time'] }}</p>
                @if ($booking['was_paid'])
                    @if ($booking['refund_given'] + $booking['refund_reserved'] > 0)
                        <p style="margin:0;">
                            Credit refund: ₱{{ number_format($booking['refund_given'] + $booking['refund_reserved'], 2) }}
                            (₱{{ number_format($booking['refund_given'], 2) }} given credit;
                            ₱{{ number_format($booking['refund_reserved'], 2) }} reserved credit).
                        </p>
                    @else
                        <p style="margin:0;">No credit refund was recorded for this booking.</p>
                    @endif
                @endif
            </section>
        @endforeach

        @if ($reason)
            <p><strong>Reason:</strong> {{ $reason }}</p>
        @endif

        <p>If you have questions, please contact Side House.</p>
    </main>
</body>
</html>
