@php
    use App\Support\Brand;
    $company ??= null;
@endphp
<!DOCTYPE html>
<html lang="en" data-corners="{{ $company ? Brand::settings($company)['corners'] : 'soft' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') | {{ $brand ?? 'Packo' }}</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/icon-180.png">
    @vite('resources/css/app.css')
</head>
<body class="bg-page text-ink">@yield('body')</body>
</html>
