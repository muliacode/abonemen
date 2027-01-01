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
{{-- The theme is the signed-in User's, not the browser's: the server drew <html> with it, and this keeps what Flux reads
     from the browser's storage equal to it, before the first paint and before Flux's own script below runs. Anyone else
     follows the device, so a choice left in the storage by the User who signed out earlier is cleared. --}}
@php($choice = in_array(auth()->user()?->theme, [\App\Enums\Theme::Light, \App\Enums\Theme::Dark], true) ? auth()->user()->theme->value : 'system')
<script data-theme-sync="{{ $choice }}">
    try {
        @if ($choice === 'system')
            window.localStorage.removeItem('flux.appearance')
        @else
            window.localStorage.setItem('flux.appearance', '{{ $choice }}')
        @endif
    } catch (error) {
        // Storage is blocked: the server's class on <html> stands.
    }
</script>
@fluxAppearance
