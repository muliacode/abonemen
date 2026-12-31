{!! $reason !!}

{{ __('Subscription') }}: {!! $name !!}
@if ($amount !== null)
{{ __('Amount') }}: {!! $amount !!}
@endif
{!! $dateLabel !!}: {!! $dateText !!}

{{ __('Open the Subscription:') }}
{!! $url !!}

{{ __('You get this email because you are an Owner of this Household or the Holder of this Subscription.') }}
