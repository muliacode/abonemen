<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A Subscription's price history: its first price and every Price change after it, one row each. The price is
     * stored protected with the Household's key (ADR 0005); the date and the currency are plain, like every date and
     * currency code, so that "which price is valid on this day" can be found without decrypting everything.
     */
    public function up(): void
    {
        Schema::create('subscription_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();

            // The calendar day the price starts to apply. Recording a second price for the same day replaces the first.
            $table->date('effective_from');

            $table->text('price_minor');
            $table->char('currency', 3);

            $table->timestamps();

            $table->unique(['subscription_id', 'effective_from']);
            $table->index('household_id');
        });

        // Every Subscription that exists already starts its history with the price it has, from the day its cycle began.
        // The stored price is copied as it is: it is sealed with the same Household key.
        DB::table('subscription_prices')->insertUsing(
            ['household_id', 'subscription_id', 'effective_from', 'price_minor', 'currency', 'created_at', 'updated_at'],
            DB::table('subscriptions')->select(['household_id', 'id', 'cycle_start_date', 'price_minor', 'currency', 'created_at', 'updated_at']),
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_prices');
    }
};
