<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    {{ filled($title ?? null) ? __($title).' - '.config('app.name', 'Laravel') : config('app.name', 'Laravel') }}
</title>

<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
{{-- A signed-in User's theme is theirs, not the device's: the server drew <html> with it, and this keeps what Flux reads
     from the browser's storage equal to it, before the first paint and before Flux's own script below runs. A guest has
     no choice yet, so the device's own is kept. --}}
@auth
    <script>
        try {
            @if (in_array(auth()->user()->theme, [\App\Enums\Theme::Light, \App\Enums\Theme::Dark], true))
                window.localStorage.setItem('flux.appearance', '{{ auth()->user()->theme->value }}')
            @else
                window.localStorage.removeItem('flux.appearance')
            @endif
        } catch (error) {
            // Storage is blocked: the server's class on <html> stands.
        }
    </script>
@endauth
@fluxAppearance
