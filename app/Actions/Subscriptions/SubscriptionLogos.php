<?php

namespace App\Actions\Subscriptions;

use App\Exceptions\LogoException;
use App\Models\Subscription;
use App\Models\SubscriptionLogo;
use App\Support\Logos\LogoImage;

/**
 * Sets and removes a Subscription's logo. A picture from an upload and one from a website take the same way in: it is made
 * into a logo by LogoImage, so nothing unchecked is ever stored, and is stored protected with the Household's key.
 */
class SubscriptionLogos
{
    /**
     * Make the picture the Subscription's logo, replacing the one it has.
     *
     * @param  string  $source  SubscriptionLogo::UPLOAD or SubscriptionLogo::WEBSITE
     *
     * @throws LogoException when the picture cannot be used; nothing changes then
     */
    public function set(Subscription $subscription, string $picture, string $source): SubscriptionLogo
    {
        $png = LogoImage::make($picture);

        return SubscriptionLogo::updateOrCreate(
            ['subscription_id' => $subscription->getKey()],
            ['household_id' => $subscription->household_id, 'image' => base64_encode($png), 'source' => $source],
        );
    }

    public function remove(Subscription $subscription): void
    {
        SubscriptionLogo::where('subscription_id', $subscription->getKey())->delete();
    }
}
