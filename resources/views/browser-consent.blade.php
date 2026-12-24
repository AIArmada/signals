<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}</title>
</head>
<body>
    <main>
        <h1>{{ $title }}</h1>
        <p>{{ $intro }}</p>
        @if ($baselineAllowed)
            <p role="status">{{ $baselineNotice }}</p>
        @endif
        @if ($reconsentRequired)
            <p role="status">{{ $reconsentNotice }}</p>
        @endif
        <p role="status">
            @if ($allowed)
                {{ $baselineAllowed && ! in_array('analytics', $selectedPurposes, true) ? $statusBaseline : $statusAllowed }}
            @else
                {{ $statusNotAllowed }}
            @endif
            {{ $optionalNotice }}
        </p>
        @if ($policyUrl !== null)
            <p><a href="{{ $policyUrl }}" target="_blank" rel="noopener noreferrer">{{ $policyLinkLabel }}</a></p>
        @endif
        <form method="post" action="{{ route('signals.consent.update') }}">
            @csrf
            @if ($purposeItems !== [])
                <fieldset>
                    <legend>{{ $title }}</legend>
                    @foreach ($purposeItems as $item)
                        <div>
                            <label for="signals-purpose-{{ $item['value'] }}">
                                <input
                                    id="signals-purpose-{{ $item['value'] }}"
                                    type="checkbox"
                                    name="purposes[]"
                                    value="{{ $item['value'] }}"
                                    @checked($item['checked'])
                                >
                                <strong>{{ $item['label'] }}</strong>
                            </label>
                            <p>{{ $item['description'] }}</p>
                        </div>
                    @endforeach
                </fieldset>
            @else
                <p>{{ $noPurposesNotice }}</p>
            @endif
            <div>
                <button type="submit" name="action" value="save">{{ $saveLabel }}</button>
                <button type="submit" name="action" value="accept_all">{{ $acceptAllLabel }}</button>
                <button type="submit" name="action" value="reject_all">{{ $rejectAllLabel }}</button>
            </div>
        </form>
        <p><a href="{{ $returnUrl }}">{{ $returnLabel }}</a></p>
    </main>
    @if ($syncPayload !== null)
        @if ($cspNonce !== null)
            <script nonce="{{ $cspNonce }}">
        @else
            <script>
        @endif
            (function () {
                var payload = {{ \Illuminate\Support\Js::from($syncPayload) }};
                var message = {
                    type: 'signals:consent-updated',
                    action: payload.action,
                    consentRevision: payload.consentRevision,
                    purposes: payload.purposes,
                    timestamp: Date.now()
                };
                if (typeof BroadcastChannel === 'function') {
                    try {
                        var channel = new BroadcastChannel('signals:consent:' + payload.writeKey);
                        channel.postMessage(message);
                        channel.close();
                    } catch (error) {}
                }
                try {
                    var pingKey = 'signals:consent-ping:' + payload.writeKey;
                    window.localStorage.setItem(pingKey, JSON.stringify(message));
                    window.localStorage.removeItem(pingKey);
                } catch (error) {}
            })();
        </script>
    @endif
</body>
</html>
