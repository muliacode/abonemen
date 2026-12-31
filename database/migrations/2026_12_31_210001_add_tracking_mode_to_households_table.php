<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * How the Household handles payments (ADR 0004). Every Household stays Projected until an Owner chooses Recorded.
     * All three are plain, like every date and setting the scheduled commands read:
     * - recorded_since: the day Recorded mode last started (the switch date). Nothing before it is ever stored.
     * - payments_through: the last day that is fully done when Due Payments are made. Today is always looked at again.
     */
    public function up(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->string('tracking_mode', 10)->default('projected')->after('reminder_lead_days');
            $table->date('recorded_since')->nullable()->after('tracking_mode');
            $table->date('payments_through')->nullable()->after('recorded_since');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->dropColumn(['tracking_mode', 'recorded_since', 'payments_through']);
        });
    }
};
