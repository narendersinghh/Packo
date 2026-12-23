@php
    use App\Support\{Brand, Tenant};
    $company = auth()->check() ? app(Tenant::class)->company() : null;
    $theme = $company ? Brand::theme($company) : null;
@endphp
<!DOCTYPE html>
<html lang="en" {!! $company ? Brand::attributes($company) : '' !!}>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="{{ $theme['color'] ?? '#4a2412' }}">
    <title inertia>Packo</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    <link rel="manifest" href="/manifest.webmanifest">
    <script nonce="{{ Vite::cspNonce() }}">{const t=localStorage.theme||@json($theme['look'] ?? 'light');if(t==='dark'||t==='auto'&&matchMedia('(prefers-color-scheme: dark)').matches)document.documentElement.classList.add('dark')}</script>
    @if ($company)<style nonce="{{ Vite::cspNonce() }}">{!! Brand::style($company) !!}</style>@endif
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    @if ($theme['webFonts'] ?? false) @vite('resources/css/fonts.css') @endif
</head>
<body>@inertia</body>
</html>
