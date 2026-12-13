<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Open in the app</title>
    <style>
        body { font-family: system-ui, sans-serif; color: #17154C; margin: 0; padding: 48px 24px; text-align: center; }
        a { display: block; max-width: 320px; margin: 12px auto; padding: 14px; border-radius: 12px; background: #17154C; color: #fff; text-decoration: none; }
    </style>
</head>
<body>
    <h1>Open this in the app</h1>
    <p>Install the app, then tap the link again.</p>

    @foreach (['android' => 'Get it on Google Play', 'ios' => 'Download on the App Store', 'huawei' => 'Explore it on AppGallery'] as $store => $label)
        @isset($stores[$store])
            <a href="{{ $stores[$store] }}" rel="noreferrer">{{ $label }}</a>
        @endisset
    @endforeach

    @if ($stores === [])
        <p>Ask your administrator for the download link.</p>
    @endif
</body>
</html>
