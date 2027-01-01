<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Setup token
    |--------------------------------------------------------------------------
    |
    | A new instance has no Instance Admin. Whoever installed it proves that by
    | entering this token on /setup, which then makes them the first admin and
    | closes. Without a token, /setup does not exist.
    |
    */

    'setup_token' => env('ABONEMEN_SETUP_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Instance Admin path
    |--------------------------------------------------------------------------
    |
    | Where the Instance Admin section lives. It is a 404 for everyone who is
    | not an Instance Admin, and the path is only a first line of quiet: the
    | real protection is the sign-in and the second factor. The default is
    | readable and not the one everybody tries; choose your own.
    |
    */

    'admin_path' => trim((string) env('ABONEMEN_ADMIN_PATH', 'instance'), '/'),

    /*
    |--------------------------------------------------------------------------
    | Reminder lead time
    |--------------------------------------------------------------------------
    |
    | How many days before an event a Household is told about it: the "needs
    | action" list shows what falls within this many days, and Reminders are sent
    | that long ahead. Every Household uses this value until an Owner chooses
    | their own on the Household settings page.
    |
    */

    'reminder_lead_days' => 3,

    /*
    |--------------------------------------------------------------------------
    | Platform health floor
    |--------------------------------------------------------------------------
    |
    | Below this many Households, a platform-wide total of Subscriptions would be
    | one Household's own count, so the Instance Admin sees a range instead
    | (ADR 0027). From this many Households on, the exact total is shown.
    |
    */

    'health_floor' => 5,

];
