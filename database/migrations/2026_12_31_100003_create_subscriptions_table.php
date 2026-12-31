<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Only what every Subscription has lives here. Price changes, Commitments, trial dates and the pause and cancel
     * dates are added by their own tickets, as their own tables or columns, without touching these.
     */
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();

            // Exactly one Holder (ADR 0001). A Member that holds Subscriptions cannot be removed (RemoveMember), so the
            // database refuses it too.
            $table->foreignId('holder_id')->constrained('members')->restrictOnDelete();

            // Never cascade and never null (ADR 0009): deleting a Category moves its Subscriptions to the fallback first.
            $table->foreignId('category_id')->constrained()->restrictOnDelete();

            // Optional. Deleting a Payment method leaves its Subscriptions with none (ADR 0009).
            $table->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();

            // Stored protected with the Household's key (ADR 0005): name, notes, URL and the current price in minor units.
            $table->text('name');
            $table->text('notes')->nullable();
            $table->text('url')->nullable();
            $table->text('price_minor');

            // Plain, because the platform needs them to operate (ADR 0005): the currency, the cycle, the dates, the status.
            $table->char('currency', 3);
            $table->unsignedSmallInteger('cycle_count')->default(1);
            $table->string('cycle_unit', 5)->default('month');

            // The date of the next payment, and the date the cycle was last started from. The next payment date is always
            // worked out from the cycle start, so that a monthly cycle begun on the 31st returns to the 31st after a
            // short month instead of drifting to the 28th.
            $table->date('next_payment_date');
            $table->date('cycle_start_date');

            $table->boolean('renews_automatically')->default(true);
            $table->string('status', 10)->default('active');

            $table->timestamps();

            // The advance command looks for Subscriptions whose date has passed.
            $table->index(['status', 'renews_automatically', 'next_payment_date'], 'subscriptions_due_for_advance_index');
            $table->index(['household_id', 'holder_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
