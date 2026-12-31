<?php

namespace Tests\Feature\Export;

use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Models\Household;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\ReadsZip;
use Tests\TestCase;

/**
 * The export lists the Household's Tags, and which of them each exported Subscription carries.
 */
class ExportTagsTest extends TestCase
{
    use BuildsSubscriptions, ReadsZip, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonExport(?User $as = null, string $scope = 'visible'): array
    {
        return json_decode(
            $this->actingAs($as ?? $this->owner)->get(route('households.export.download', [$this->household, 'json']).'?scope='.$scope)->assertOk()->streamedContent(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function tag(string $name, ?Household $household = null): Tag
    {
        return Tag::factory()->create(['household_id' => ($household ?? $this->household)->id, 'name' => $name]);
    }

    public function test_the_json_lists_every_tag_and_which_subscriptions_carry_which(): void
    {
        $family = $this->tag('Family');
        $work = $this->tag('Work');
        $unused = $this->tag('Unused');

        $netflix = $this->subscription(['name' => 'Netflix']);
        $slack = $this->subscription(['name' => 'Slack']);
        $this->subscription(['name' => 'Plain']);

        $netflix->tags()->attach([$family->id, $work->id]);
        $slack->tags()->attach($work->id);

        $export = $this->jsonExport();

        $this->assertSame(
            [['id' => $family->id, 'name' => 'Family'], ['id' => $work->id, 'name' => 'Work'], ['id' => $unused->id, 'name' => 'Unused']],
            $export['tags'],
        );
        $this->assertSame([
            ['subscription_id' => $netflix->id, 'tag_id' => $family->id],
            ['subscription_id' => $netflix->id, 'tag_id' => $work->id],
            ['subscription_id' => $slack->id, 'tag_id' => $work->id],
        ], $export['subscription_tags']);
    }

    public function test_the_csv_has_a_file_for_each_list_with_the_same_columns(): void
    {
        $family = $this->tag('Family');
        $netflix = $this->subscription();
        $netflix->tags()->attach($family->id);

        $zip = $this->actingAs($this->owner)->get(route('households.export.download', [$this->household, 'csv']))->assertOk()->streamedContent();
        $files = $this->unzip($zip)['files'];

        $this->assertSame([['id', 'name'], [(string) $family->id, 'Family']], $this->csvRows($files['tags.csv']));
        $this->assertSame([['subscription_id', 'tag_id'], [(string) $netflix->id, (string) $family->id]], $this->csvRows($files['subscription_tags.csv']));
    }

    public function test_a_tag_name_that_looks_like_a_formula_is_neutralised_in_the_csv(): void
    {
        $this->tag('=1+1');

        $zip = $this->actingAs($this->owner)->get(route('households.export.download', [$this->household, 'csv']))->assertOk()->streamedContent();

        $this->assertContains("'=1+1", array_column($this->csvRows($this->unzip($zip)['files']['tags.csv']), 1));
    }

    public function test_a_subscription_the_user_may_not_read_brings_no_tag_links_but_the_tags_stay_visible(): void
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'self-only', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo(Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Own), 'web'));
        $user->assignHouseholdRole($this->household, 'self-only');
        $user = $user->fresh();

        $secret = $this->tag('Secret plan');
        $shared = $this->tag('Shared');
        $mine = $this->subscription(['holder_id' => $this->memberOf($user)->id]);
        $notMine = $this->subscription();
        $mine->tags()->attach($shared->id);
        $notMine->tags()->attach([$secret->id, $shared->id]);

        $export = $this->jsonExport($user);

        $this->assertSame([['subscription_id' => $mine->id, 'tag_id' => $shared->id]], $export['subscription_tags']);
        $this->assertSame(['Secret plan', 'Shared'], array_column($export['tags'], 'name'));

        $whole = $this->jsonExport($this->owner, 'household');

        $this->assertCount(3, $whole['subscription_tags']);
    }

    public function test_nothing_of_another_household_is_in_the_export(): void
    {
        $other = Household::factory()->create();
        $this->tag('Elsewhere', $other);

        $this->tag('Mine');

        $this->assertSame(['Mine'], array_column($this->jsonExport()['tags'], 'name'));
    }

    public function test_a_viewer_exports_the_tags_too(): void
    {
        $this->tag('Family');

        $this->assertSame(['Family'], array_column($this->jsonExport($this->userWith(HouseholdRole::Viewer))['tags'], 'name'));
    }
}
