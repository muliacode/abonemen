<?php

namespace App\Http\Controllers;

use App\Actions\Subscriptions\SubscriptionLogos;
use App\Exceptions\LogoException;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\SubscriptionLogo;
use App\Support\Logos\LogoImage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Serves and receives the logo of a Subscription. A logo is protected data, so it is never a file a web server could hand
 * out: this is the only way to read one, and it asks whether the requester may read the Subscription first.
 *
 * The upload is a plain form post on purpose. A Livewire upload would keep the picture as a file in a temporary folder
 * until it is cleaned up; here it exists as a file only for the length of the request, in PHP's own upload folder.
 */
class SubscriptionLogoController extends Controller
{
    public function show(Household $current_household, int $subscription): Response
    {
        $subscription = $this->subscription($current_household, $subscription);

        Gate::authorize('view', $subscription);

        $logo = SubscriptionLogo::where('subscription_id', $subscription->getKey())->firstOrFail();

        return response($logo->bytes(), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="logo.png"',
            // Only this person's browser may keep it, and only briefly; the address changes with the picture.
            'Cache-Control' => 'private, max-age=300',
            // It is a picture and nothing else, and it may not run as anything else however it is opened.
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function store(Request $request, Household $current_household, int $subscription, SubscriptionLogos $logos): RedirectResponse
    {
        $subscription = $this->subscription($current_household, $subscription);

        Gate::authorize('update', $subscription);

        $request->validate(
            ['logo' => ['required', 'file', 'max:'.(LogoImage::MAX_BYTES / 1024)]],
            [
                'logo.required' => __('Choose a picture to upload.'),
                'logo.file' => __('That picture could not be uploaded. Try another one.'),
                'logo.uploaded' => __('That picture could not be uploaded. Try another one.'),
                'logo.max' => LogoException::tooLarge()->getMessage(),
            ],
        );

        $back = redirect()->route('subscriptions.show', ['current_household' => $current_household->ulid, 'subscription' => $subscription->getKey()]);

        try {
            $logos->set($subscription, (string) file_get_contents($request->file('logo')->getRealPath()), SubscriptionLogo::UPLOAD);
        } catch (LogoException $exception) {
            return $back->withErrors(['logo' => $exception->getMessage()]);
        }

        return $back->with('confirmation', __('Logo saved.'));
    }

    private function subscription(Household $household, int $id): Subscription
    {
        // One the person may not read answers 404, as one that does not exist does, so the address says nothing about it.
        return $household->subscriptions()->readableBy(Auth::user(), $household)->findOrFail($id);
    }
}
