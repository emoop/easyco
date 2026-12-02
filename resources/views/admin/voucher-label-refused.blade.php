<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('shipments.block.label') }}</title>
    <style>
        :root { color-scheme: light dark; }
        body { font-family: system-ui, sans-serif; margin: 0; padding: 2rem 1rem; line-height: 1.5; }
        main { max-width: 32rem; margin: 0 auto; }
    </style>
</head>
<body>
    <main>
        <p data-voucher-label-refused>{{ $message }}</p>
    </main>
</body>
</html>
