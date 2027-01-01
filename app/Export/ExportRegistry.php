<?php

namespace App\Export;

/**
 * Every list an export holds. An export is whatever is registered here, in this order.
 *
 * To put a new list in the export (a price history, for instance), write an ExportPart and add its class to PARTS, then
 * describe its columns in docs/export-format.md. Nothing else changes: both formats and the page pick it up.
 */
class ExportRegistry
{
    /**
     * @var list<class-string<ExportPart>>
     */
    public const PARTS = [
        SubscriptionsPart::class,
        PriceHistoryPart::class,
        CommitmentsPart::class,
        PaymentsPart::class,
        CategoriesPart::class,
        PaymentMethodsPart::class,
        TagsPart::class,
        SubscriptionTagsPart::class,
        MembersPart::class,
        BudgetsPart::class,
    ];

    /**
     * @var list<ExportPart>
     */
    private array $added = [];

    /**
     * Add a part for this run only, such as a module's or a test's.
     */
    public function add(ExportPart $part): void
    {
        $this->added[] = $part;
    }

    /**
     * @return list<ExportPart>
     */
    public function parts(): array
    {
        return [...array_map(fn (string $class) => app($class), self::PARTS), ...$this->added];
    }
}
