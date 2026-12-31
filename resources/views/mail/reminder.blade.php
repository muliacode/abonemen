<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $name }}</title>
</head>
<body style="font-family: sans-serif; line-height: 1.5; color: #18181b;">
    <p>{{ $reason }}</p>

    <table role="presentation" cellpadding="4" cellspacing="0">
        <tr>
            <th scope="row" align="left">{{ __('Subscription') }}</th>
            <td>{{ $name }}</td>
        </tr>
        @if ($amount !== null)
            <tr>
                <th scope="row" align="left">{{ __('Amount') }}</th>
                <td>{{ $amount }}</td>
            </tr>
        @endif
        <tr>
            <th scope="row" align="left">{{ $dateLabel }}</th>
            <td>{{ $dateText }}</td>
        </tr>
    </table>

    <p><a href="{{ $url }}">{{ __('Open the Subscription:') }} {{ $name }}</a></p>

    <p style="color: #52525b; font-size: 0.875em;">{{ __('You get this email because you are an Owner of this Household or the Holder of this Subscription.') }}</p>
</body>
</html>
