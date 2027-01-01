<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            // What the Budget is for: the whole Household, one Category or one Member (by Holder). Plain, like a status.
            $table->string('scope');
            // Deleting a Category or a Member takes its Budget with it: there is nothing left to compare.
            $table->foreignId('category_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained()->cascadeOnDelete();
            // The monthly amount in the Household's main currency, in minor units, stored protected with the Household's key (ADR 0005).
            $table->text('amount_minor');
            $table->timestamps();

            $table->index(['household_id', 'scope']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('budgets');
    }
};
