<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * How many days before an event the Household wants to hear about it. Null means the platform default
     * (config 'abonemen.reminder_lead_days', 3), so a Household that never chose follows it. Plain, like every
     * date and setting that the scheduled commands read (ADR 0010).
     */
    public function up(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->unsignedTinyInteger('reminder_lead_days')->nullable()->after('timezone');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->dropColumn('reminder_lead_days');
        });
    }
};
