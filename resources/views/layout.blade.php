@php
    use App\Support\Brand;
    $company ??= null;
@endphp
<!DOCTYPE html>
<html lang="en" {!! $company ? Brand::attributes($company) : '' !!}>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') | {{ $brand ?? 'Packo' }}</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    @if ($company)<style nonce="{{ Vite::cspNonce() }}">{!! Brand::style($company) !!}</style>@endif
    @vite('resources/css/app.css')
    @if ($company && Brand::theme($company)['webFonts']) @vite('resources/css/fonts.css') @endif
</head>
<body class="bg-page text-ink">@yield('body')</body>
</html>
