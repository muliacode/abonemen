{{--
    What fetching a website's icon sends and where it goes, shown to an Owner before they switch it on (ADR 0007).

    If the data or the recipients below change, raise Connection::WebsiteIcon->disclosureVersion() so that Owners confirm again.
    A change of wording alone does not need a new version.
--}}
<div {{ $attributes->class('flex flex-col gap-4 rounded-lg border-2 border-zinc-300 p-4') }} data-test="disclosure-website-icon">
    <h3 class="text-base font-semibold">{{ __('What fetching a website icon sends') }}</h3>

    <dl class="flex flex-col gap-3">
        <div>
            <dt class="font-medium">{{ __('What is sent') }}</dt>
            <dd class="text-muted">{{ __('The web address of a Subscription goes to that website. Only the site is asked, not the page, and nothing else is sent: no name, no price, no notes, no cookies and no login. The website also sees the internet address of this server.') }}</dd>
        </div>
        <div>
            <dt class="font-medium">{{ __('When') }}</dt>
            <dd class="text-muted">{{ __('Only when someone who may edit a Subscription presses the button to use the website\'s icon. Never by itself, and never for a Subscription without a web address.') }}</dd>
        </div>
        <div>
            <dt class="font-medium">{{ __('Who receives it') }}</dt>
            <dd class="text-muted">{{ __('The website of each Subscription, and the servers it names for its icon, which can belong to someone else. Whoever runs them can see the request. A web address that starts with http instead of https is sent without encryption.') }}</dd>
        </div>
        <div>
            <dt class="font-medium">{{ __('What is kept') }}</dt>
            <dd class="text-muted">{{ __('Only a small square picture made from the icon, stored protected like the rest of your Household.') }}</dd>
        </div>
    </dl>
</div>
