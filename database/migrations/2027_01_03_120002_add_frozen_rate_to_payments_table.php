<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A Paid Payment keeps the rate it was converted at (ADR 0023), so that a report of a past period never changes when
     * rates move or the Household changes its main currency. It is the rate from the Payment's own currency into the
     * Household's main currency of the day it was confirmed, with the day that rate was published. The rate is a public
     * number, not Household data, so it is plain. All three are empty while exchange rates were off when it was confirmed.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('rate', 32)->nullable()->after('currency');
            $table->char('rate_currency', 3)->nullable()->after('rate');
            $table->date('rate_date')->nullable()->after('rate_currency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['rate', 'rate_currency', 'rate_date']);
        });
    }
};
