<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    {{ filled($title ?? null) ? $title.' - '.config('app.name', 'Laravel') : config('app.name', 'Laravel') }}
</title>

<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@if($forceDark ?? false)
    {{-- App-only theme: keep auth pages dark regardless of the saved appearance. --}}
    <style>:root.dark { color-scheme: dark; }</style>
    <script>document.documentElement.classList.add('dark');</script>
@else
    @fluxAppearance
@endif
