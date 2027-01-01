<?php

use App\Actions\Households\SyncDefaultRoles;
use App\Models\Household;
use App\Support\ContributorRole;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Gives the roles every Household shares the permission to delete (the Owner and the Editor could always delete, as
     * part of changing), and gives each existing Household its own Contributor role, with deleting off. Nobody holds the
     * role yet, so no one's access changes; the roles that exist keep everything they had.
     */
    public function up(): void
    {
        app(SyncDefaultRoles::class)->handle();

        Household::query()->each(fn (Household $household) => app(ContributorRole::class)->for($household));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //
    }
};
