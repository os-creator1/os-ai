<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Unsubscribe · {{ $business }}</title>
    <style>
        body { margin: 0; font-family: Arial, Helvetica, sans-serif; background: #f4f4f5; color: #1f2937; }
        main { max-width: 440px; margin: 12vh auto; padding: 32px 24px; background: #fff; border-radius: 10px; text-align: center; }
        h1 { font-size: 22px; margin: 0 0 12px; }
        p { line-height: 1.5; color: #4b5563; }
        button { margin-top: 12px; padding: 12px 24px; font-size: 16px; font-weight: 700; color: #fff; background: #2563eb; border: 0; border-radius: 6px; cursor: pointer; }
    </style>
</head>
<body>
<main>
    @if ($done)
        <h1 data-role="unsubscribed">You're unsubscribed</h1>
        <p>{{ $email }} will no longer receive marketing email from {{ $business }}.</p>
    @else
        <h1>Unsubscribe from {{ $business }}?</h1>
        <p>Stop marketing email to {{ $email }}.</p>
        <form method="POST">
            @csrf
            <button type="submit" data-role="confirm-unsubscribe">Unsubscribe</button>
        </form>
    @endif
</main>
</body>
</html>
