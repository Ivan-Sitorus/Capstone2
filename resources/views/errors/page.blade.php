@php
    $page = \App\Support\ErrorPage::payload(request(), $status);
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#FAFAFA">
    <title>{{ $page['title'] }} · MinePOS</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 24px;
            background: #FAFAFA;
            color: #1A1A2E;
            font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif;
        }
        .error-page {
            width: 100%;
            max-width: 420px;
            text-align: center;
        }
        .error-page__brand {
            margin: 0 0 24px;
            font-size: 13px;
            font-weight: 600;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #6C757D;
        }
        .error-page__status {
            margin: 0;
            font-size: 72px;
            font-weight: 700;
            line-height: 1;
            color: #111827;
        }
        .error-page h1 {
            margin: 16px 0 8px;
            font-size: 22px;
            font-weight: 600;
            color: #1A1A2E;
        }
        .error-page__description {
            margin: 0 auto 24px;
            max-width: 380px;
            font-size: 14px;
            line-height: 1.6;
            color: #6C757D;
        }
        .error-page__actions {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            justify-content: center;
        }
        .error-page__actions a {
            display: inline-block;
            padding: 10px 20px;
            border: 1px solid #E5E7EB;
            border-radius: 8px;
            background: #FFFFFF;
            color: #1A1A2E;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
        }
        .error-page__actions a.is-primary {
            border-color: #111827;
            background: #111827;
            color: #FFFFFF;
        }
    </style>
</head>
<body>
    <main class="error-page">
        <p class="error-page__brand">MinePOS</p>
        <p class="error-page__status" aria-hidden="true">{{ $page['status'] }}</p>
        <h1>{{ $page['title'] }}</h1>
        <p class="error-page__description">{{ $page['description'] }}</p>
        @if ($page['actions'] !== [])
            <nav class="error-page__actions" aria-label="Pilihan tindakan">
                @foreach ($page['actions'] as $action)
                    <a href="{{ $action['href'] }}" @class(['is-primary' => $action['primary']])>{{ $action['label'] }}</a>
                @endforeach
            </nav>
        @endif
    </main>
</body>
</html>
