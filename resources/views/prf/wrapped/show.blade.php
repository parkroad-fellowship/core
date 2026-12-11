{{-- The public share page. $story is WrappedData::supporterSafe(); it is read by people without an account. --}}
@php
    $title = $story['member_name']."'s ".($story['year'] === null ? 'time' : $story['year'])." on the field with {$organisation}";
    $missions = (int) ($story['field']['missions_count'] ?? 0);
    $schools = (int) ($story['reach']['schools_count'] ?? 0);
    $description = number_format($missions).' '.\Illuminate\Support\Str::plural('mission', $missions)
        .' at '.number_format($schools).' '.\Illuminate\Support\Str::plural('school', $schools).'.';
@endphp
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">

    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 16px; background: #f3f4f6; font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; overflow-wrap: break-word; }
        main { max-width: 640px; margin: 0 auto; background: #fff; border-radius: 12px; padding: 24px 20px; }
        .logo { display: block; height: 56px; max-width: 100%; object-fit: contain; margin: 0 auto 16px; }
        .download { display: block; margin-top: 24px; padding: 14px; border-radius: 8px; background: #065f46; color: #fff; font-weight: 600; text-align: center; text-decoration: none; }
    </style>
</head>

<body>
    <main>
        @if ($logo)
            <img class="logo" src="{{ $logo }}" alt="{{ $organisation }}">
        @endif

        @include('prf.wrapped.partials.story', ['story' => $story, 'narrative' => $narrative, 'organisation' => $organisation])

        <a class="download" href="{{ $pdfURL }}">Download PDF</a>
    </main>
</body>

</html>
