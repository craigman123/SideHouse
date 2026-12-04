<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>You received a membership {{ $itemLabel }}</title>
</head>
<body style="margin:0;padding:24px;background:#f4f4f4;color:#222;font-family:Arial,sans-serif;">
    <main style="max-width:600px;margin:0 auto;padding:32px;background:#fff;border-radius:8px;">
        <h1 style="margin:0 0 16px;font-size:24px;">You received a membership {{ $itemLabel }}</h1>
        <p>Hello {{ $customerName }},</p>
        <p>{{ $cardName }} has been added to your Side House membership.</p>
        @if ($expiresAt)
            <p>Your {{ $itemLabel }} is valid through {{ \Carbon\CarbonImmutable::parse($expiresAt)->format('M j, Y') }}.</p>
        @else
            <p>Your {{ $itemLabel }} has no expiry.</p>
        @endif
        <p><a href="{{ route('user.membership') }}">View it in My membership</a></p>
    </main>
</body>
</html>
