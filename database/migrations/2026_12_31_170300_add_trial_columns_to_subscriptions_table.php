<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * What a Trial needs to be moved on by itself. All three are plain, like every date and flag the scheduled command
     * reads (ADR 0010), so it needs no Household key. They only mean something while the Subscription is a Trial, and
     * stay as a record afterwards (ADR 0013).
     *
     * - trial_ends_on: the day the free period ends and the Trial moves on to what it was set to do.
     * - trial_cancel_by: the last day to cancel without being charged. Never later than trial_ends_on.
     * - trial_converts: true when it starts billing at the end (Active), false when it just stops (Ended).
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->date('trial_ends_on')->nullable()->after('ends_on');
            $table->date('trial_cancel_by')->nullable()->after('trial_ends_on');
            $table->boolean('trial_converts')->default(true)->after('trial_cancel_by');

            // The lifecycle command looks for Trials whose end date has come.
            $table->index(['status', 'trial_ends_on'], 'subscriptions_due_to_end_trial_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex('subscriptions_due_to_end_trial_index');
            $table->dropColumn(['trial_ends_on', 'trial_cancel_by', 'trial_converts']);
        });
    }
};
