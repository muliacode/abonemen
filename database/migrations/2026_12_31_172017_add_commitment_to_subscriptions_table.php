<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A Subscription's Commitment (a minimum term) and the fee for cancelling inside it.
     *
     * - commitment_ends_on: the commitment end date. Plain, like every date (ADR 0010, ADR 0013), because the scheduled
     *   command that rolls it forward and the cancel-by lists need no Household key.
     * - commitment_renewal_months: for how many months it rolls over once it ends; null when it does not. Plain, as the
     *   cycle is.
     * - commitment_fee: the early-cancellation fee (none, a fixed amount, or a share of the remaining payments), stored
     *   protected with the Household's key (ADR 0005).
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->date('commitment_ends_on')->nullable()->after('ends_on');
            $table->unsignedSmallInteger('commitment_renewal_months')->nullable()->after('commitment_ends_on');
            $table->text('commitment_fee')->nullable()->after('commitment_renewal_months');

            // The scheduled roll-over looks for commitments whose end date has come.
            $table->index('commitment_ends_on', 'subscriptions_commitment_ends_on_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex('subscriptions_commitment_ends_on_index');
            $table->dropColumn(['commitment_ends_on', 'commitment_renewal_months', 'commitment_fee']);
        });
    }
};
