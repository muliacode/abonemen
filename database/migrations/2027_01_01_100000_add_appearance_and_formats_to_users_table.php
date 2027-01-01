<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * How a User wants the app to look and numbers and dates to read. Null means "follow my device" for the theme and
     * "as my language does it" for the formats, so a User who never chose follows their language. Plain, like the
     * language beside it: they say nothing about a Household's data.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('theme', 10)->nullable()->after('locale');
            $table->string('number_format', 20)->nullable()->after('theme');
            $table->string('date_format', 20)->nullable()->after('number_format');
            $table->string('week_starts_on', 10)->nullable()->after('date_format');
            $table->string('time_format', 10)->nullable()->after('week_starts_on');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['theme', 'number_format', 'date_format', 'week_starts_on', 'time_format']);
        });
    }
};
