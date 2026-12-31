<?php

namespace App\Export;

use App\Models\Subscription;
use Closure;
use Symfony\Component\Intl\Currencies;

/**
 * The Subscriptions the requester may read, with the names of their Holder, Category and Payment method beside the ids.
 *
 * A column is one line in fields(): a name and how to read it from a Subscription. A ticket that adds a column to
 * Subscriptions (the lifecycle dates, say) adds its line here and documents it in docs/export-format.md.
 */
final class SubscriptionsPart implements ExportPart
{
    public function name(): string
    {
        return 'subscriptions';
    }

    public function columns(): array
    {
        return array_keys($this->fields());
    }

    public function rows(ExportContext $context): iterable
    {
        $household = $context->household;

        // The Household's own lists are short, so their labels are read once instead of once per Subscription.
        $labels = [
            'holder' => $household->members()->get()->mapWithKeys(fn ($member) => [$member->id => $member->label()])->all(),
            'category' => $household->categories()->get()->pluck('name', 'id')->all(),
            'payment_method' => $household->paymentMethods()->get()->pluck('name', 'id')->all(),
        ];

        $fields = $this->fields();

        foreach ($context->subscriptions()->lazyById(200) as $subscription) {
            yield array_map(fn (Closure $read) => $read($subscription, $labels), $fields);
        }
    }

    /**
     * Get how each column is read: a Subscription and the labels of the Household's lists in, the value out.
     *
     * @return array<string, Closure(Subscription, array<string, array<int, string>>): (string|int|bool|null)>
     */
    private function fields(): array
    {
        return [
            'id' => fn (Subscription $s) => $s->id,
            'name' => fn (Subscription $s) => $s->name,
            'notes' => fn (Subscription $s) => $s->notes,
            'url' => fn (Subscription $s) => $s->url,
            'price' => fn (Subscription $s) => $this->decimal($s),
            'price_minor' => fn (Subscription $s) => $s->price_minor,
            'currency' => fn (Subscription $s) => $s->currency,
            'cycle_count' => fn (Subscription $s) => $s->cycle_count,
            'cycle_unit' => fn (Subscription $s) => $s->cycle_unit->value,
            'cycle_start_date' => fn (Subscription $s) => $s->cycle_start_date->format('Y-m-d'),
            'next_payment_date' => fn (Subscription $s) => $s->next_payment_date->format('Y-m-d'),
            'renews_automatically' => fn (Subscription $s) => $s->renews_automatically,
            'status' => fn (Subscription $s) => $s->status->value,
            'holder_id' => fn (Subscription $s) => $s->holder_id,
            'holder' => fn (Subscription $s, array $labels) => $labels['holder'][$s->holder_id] ?? null,
            'category_id' => fn (Subscription $s) => $s->category_id,
            'category' => fn (Subscription $s, array $labels) => $labels['category'][$s->category_id] ?? null,
            'payment_method_id' => fn (Subscription $s) => $s->payment_method_id,
            'payment_method' => fn (Subscription $s, array $labels) => $s->payment_method_id === null ? null : ($labels['payment_method'][$s->payment_method_id] ?? null),
            'created_at' => fn (Subscription $s) => $s->created_at?->utc()->format('Y-m-d\TH:i:s\Z'),
            'updated_at' => fn (Subscription $s) => $s->updated_at?->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Write the price as a plain decimal with the currency's own number of places ("9.99", "1000" for yen), never
     * localised, so that a program can read it.
     */
    private function decimal(Subscription $subscription): string
    {
        $digits = Currencies::getFractionDigits($subscription->currency);
        $minor = (string) $subscription->price_minor;

        if ($digits === 0) {
            return $minor;
        }

        $minor = str_pad($minor, $digits + 1, '0', STR_PAD_LEFT);

        return substr($minor, 0, -$digits).'.'.substr($minor, -$digits);
    }
}
