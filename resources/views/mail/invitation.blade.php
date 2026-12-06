@if ($inviter !== null)
{!! __(':inviter invited you to join :household on Abonemen.', ['inviter' => $inviter, 'household' => $householdName]) !!}
@else
{!! __('You are invited to join :household on Abonemen.', ['household' => $householdName]) !!}
@endif

{{ __('Open this link to join:') }}

{!! $url !!}

{!! __('The link works once and stops working after :date.', ['date' => $expires]) !!}

{{ __('If you were not expecting this, ignore this email. Nothing happens until you open the link and choose to join.') }}
