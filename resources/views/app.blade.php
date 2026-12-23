@php
    use App\Support\{Brand, Tenant};
    $company = auth()->check() ? app(Tenant::class)->company() : null;
    $theme = $company ? Brand::theme($company) : null;
@endphp
<!DOCTYPE html>
<html lang="en" data-corners="{{ $theme['corners'] ?? 'soft' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#3f1d0e">
    <title inertia>Packo</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="/icon-180.png">
    <link rel="manifest" href="/manifest.webmanifest">
    <script nonce="{{ Vite::cspNonce() }}">{const t=localStorage.theme||@json($theme['look'] ?? 'light');if(t==='dark'||t==='auto'&&matchMedia('(prefers-color-scheme: dark)').matches)document.documentElement.classList.add('dark')}</script>
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
</head>
<body>@inertia</body>
</html>
