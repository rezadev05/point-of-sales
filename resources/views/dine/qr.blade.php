<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @php $identity = app(\App\Support\AppIdentity::class); @endphp
    <link rel="manifest" href="{{ $identity->manifestUrl() }}">
    @if ($identity->faviconUrl())
        <link rel="icon" href="{{ $identity->faviconUrl() }}" @if ($identity->faviconType()) type="{{ $identity->faviconType() }}" @endif>
    @else
        <link rel="icon" href="{{ $identity->iconUrl(32) }}" sizes="32x32" type="image/png">
    @endif
    <link rel="apple-touch-icon" href="{{ $identity->iconUrl(180) }}">
    <title>QR {{ $table->name }} - {{ $identity->title() }}</title>
    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body {
            min-height: 100vh;
            min-height: 100dvh;
            background: #000000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }
        .qr-card {
            background: #ffffff;
            color: #111111;
            border-radius: 20px;
            padding: 32px 32px 28px;
            text-align: center;
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.6);
            max-width: 420px;
            width: 100%;
        }
        .qr-card svg {
            display: block;
            width: 100%;
            height: auto;
        }
        .qr-name {
            margin: 20px 0 4px;
            font-size: 20px;
            font-weight: 700;
            line-height: 1.3;
        }
        .qr-hint {
            margin: 0;
            font-size: 14px;
            line-height: 1.5;
            color: #666666;
        }
    </style>
</head>

<body>
    <main class="qr-card">
        {!! $svg !!}
        <p class="qr-name">{{ $table->name }}</p>
        <p class="qr-hint">Pindai kode ini untuk memesan di meja ini</p>
    </main>
</body>

</html>
