<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'MinePOS')</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            background: #1A2332;
            color: #1A1A2E;
            font-family: Inter, system-ui, -apple-system, sans-serif;
        }
        .auth-card {
            width: min(440px, calc(100vw - 32px));
            background: #fff;
            border-radius: 12px;
            padding: 28px;
            box-shadow: 0 18px 40px rgba(0, 0, 0, .25);
        }
        h1 { margin: 0 0 6px; font-size: 24px; }
        p.subtitle { margin: 0 0 20px; color: #6C757D; font-size: 14px; }
        label { display: block; margin: 14px 0 6px; font-size: 13px; font-weight: 600; }
        input {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #E9ECEF;
            border-radius: 8px;
            font: inherit;
        }
        button {
            width: 100%;
            margin-top: 20px;
            padding: 11px 14px;
            border: 0;
            border-radius: 8px;
            background: #3B6FD4;
            color: #fff;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }
        .status, .errors {
            margin: 0 0 16px;
            padding: 10px 12px;
            border-radius: 8px;
            font-size: 13px;
        }
        .status { background: #E7F6EC; color: #1E6B3A; }
        .errors { background: #FDECEA; color: #A0221A; }
        .errors ul { margin: 0; padding-left: 18px; }
        .links { margin-top: 18px; font-size: 13px; }
        .links a { color: #3B6FD4; text-decoration: none; }
        code { font-size: 13px; }
    </style>
</head>
<body>
    <main class="auth-card">
        @if (session('status'))
            <div class="status">{{ session('status') }}</div>
        @endif

        @if ($errors->any())
            <div class="errors">
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @yield('content')
    </main>
</body>
</html>
