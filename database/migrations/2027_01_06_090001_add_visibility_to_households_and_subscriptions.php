<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Every existing Household starts Visible to everyone and every existing Subscription follows it, so nobody sees less
     * than before.
     */
    public function up(): void
    {
        Schema::table('households', function (Blueprint $table) {
            // "everyone" or "hidden" (hidden from Viewers and Contributors): what a Subscription that follows the Household gets.
            $table->string('default_visibility')->default('everyone');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            // "household" (follow the Household's default), "everyone" or "restricted".
            $table->string('visibility')->default('household');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('visibility');
        });

        Schema::table('households', function (Blueprint $table) {
            $table->dropColumn('default_visibility');
        });
    }
};
