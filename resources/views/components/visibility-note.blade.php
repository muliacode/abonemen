@props(['household'])

{{--
    Said under the heading of every view that adds up or lists Subscriptions, for a person who may not see all of them (a Viewer or
    a Contributor): what follows covers only what they may see. An Owner or an Editor sees everything and is told nothing extra.
--}}
@cannot('viewEverything', [\App\Models\Subscription::class, $household])
    <p {{ $attributes->class('-mt-4 mb-6 max-w-prose text-sm text-muted') }} data-test="visibility-note">{{ __('Showing the subscriptions you can see.') }}</p>
@endcannot
