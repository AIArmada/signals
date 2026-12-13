<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Analytics preferences</title>
</head>
<body>
    <main>
        <h1>Analytics preferences</h1>
        <p>Optional analytics help us understand how this website is used. If you allow analytics, we collect usage and page interaction information. This permission lasts up to 90 days. We do not enable precise location, account identification or experience recordings through this preference.</p>
        <p>Analytics are currently {{ $allowed ? 'allowed' : 'not allowed' }}. You can change your choice at any time. Declining will not prevent you from using the website.</p>
        <form method="post" action="{{ route('signals.consent.update') }}">
            @csrf
            <button type="submit" name="decision" value="allow">Allow analytics</button>
            <button type="submit" name="decision" value="deny">Do not allow analytics</button>
        </form>
        <p><a href="{{ url('/') }}">Return to the website</a></p>
    </main>
</body>
</html>
