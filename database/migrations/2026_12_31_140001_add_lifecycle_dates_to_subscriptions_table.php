<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The two dates a person gives when moving a Subscription through its lifecycle by hand. Both are plain, like every
     * date (ADR 0010), because the scheduled command that moves Subscriptions on by itself needs no Household key.
     *
     * - resume_on: while Paused, the day it returns to Active.
     * - ends_on: while Cancelled, the day it becomes Ended; once Ended, the day it ended.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->date('resume_on')->nullable()->after('cycle_start_date');
            $table->date('ends_on')->nullable()->after('resume_on');

            // The lifecycle command looks for Paused ones whose resume date has come and Cancelled ones whose end date has.
            $table->index(['status', 'resume_on'], 'subscriptions_due_to_resume_index');
            $table->index(['status', 'ends_on'], 'subscriptions_due_to_end_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex('subscriptions_due_to_resume_index');
            $table->dropIndex('subscriptions_due_to_end_index');
            $table->dropColumn(['resume_on', 'ends_on']);
        });
    }
};
