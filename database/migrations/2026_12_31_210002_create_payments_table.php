<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The stored Payments of a Household in Recorded mode (ADR 0004, 0019). One row is one charge of a Subscription on a
     * day: it starts Due and ends Paid or Skipped.
     *
     * The amount actually paid is stored protected with the Household's key (ADR 0005). It is empty until the Payment is
     * Paid: a Due Payment is worth what the price history says on its day, so a Due row holds no amount that could go stale.
     * The day, the status and the currency are plain, like every date, status and currency code.
     *
     * The unique key is what makes making Due Payments safe to repeat: the same charge can never be stored twice.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();

            $table->date('due_on');
            $table->string('status', 7)->default('due');

            // Only for a Paid Payment.
            $table->text('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->timestamp('settled_at')->nullable();

            $table->timestamps();

            $table->unique(['subscription_id', 'due_on']);
            $table->index(['household_id', 'status', 'due_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
