<?php

namespace App\Export;

/**
 * The Household's Payment methods: only the labels people typed. Everyone in the Household sees them.
 */
final class PaymentMethodsPart implements ExportPart
{
    public function name(): string
    {
        return 'payment_methods';
    }

    public function columns(): array
    {
        return ['id', 'name'];
    }

    public function rows(ExportContext $context): iterable
    {
        foreach ($context->household->paymentMethods()->orderBy('id')->lazyById(200) as $method) {
            yield ['id' => $method->id, 'name' => $method->name];
        }
    }
}
