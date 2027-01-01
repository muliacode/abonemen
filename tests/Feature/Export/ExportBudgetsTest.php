<?php

namespace Tests\Feature\Export;

use App\Enums\HouseholdRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsBudgets;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\ReadsZip;
use Tests\TestCase;

/**
 * Budgets are a list of the export, for whoever may see them (see BudgetAccessTest for who that is).
 */
class ExportBudgetsTest extends TestCase
{
    use BuildsBudgets, BuildsSubscriptions, ReadsZip, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    public function test_the_json_holds_each_budget_with_its_scope_target_and_amount(): void
    {
        $streaming = $this->category('Streaming');
        $member = $this->memberOf($this->owner);
        $whole = $this->budget(100_00);
        $forCategory = $this->budget(50_50, $streaming);
        $forMember = $this->budget(30_00, $member);

        $json = json_decode($this->actingAs($this->owner)->get(route('households.export.download', [$this->household, 'json']))->assertOk()->streamedContent(), true);

        $this->assertSame([
            ['id' => $whole->id, 'scope' => 'household', 'category_id' => null, 'member_id' => null, 'amount' => '100.00', 'amount_minor' => 100_00, 'currency' => 'EUR'],
            ['id' => $forCategory->id, 'scope' => 'category', 'category_id' => $streaming->id, 'member_id' => null, 'amount' => '50.50', 'amount_minor' => 50_50, 'currency' => 'EUR'],
            ['id' => $forMember->id, 'scope' => 'member', 'category_id' => null, 'member_id' => $member->id, 'amount' => '30.00', 'amount_minor' => 30_00, 'currency' => 'EUR'],
        ], $json['budgets']);
    }

    public function test_the_csv_zip_has_a_budgets_file(): void
    {
        $this->budget(100_00);

        $files = $this->unzip($this->actingAs($this->owner)->get(route('households.export.download', [$this->household, 'csv']))->assertOk()->streamedContent())['files'];

        $this->assertArrayHasKey('budgets.csv', $files);
        $this->assertStringStartsWith("id,scope,category_id,member_id,amount,amount_minor,currency\r\n", $files['budgets.csv']);
        $this->assertStringContainsString(',household,,,100.00,10000,EUR', $files['budgets.csv']);
    }

    public function test_the_whole_household_export_of_an_owner_holds_every_budget(): void
    {
        $this->budget(100_00);
        $this->budget(30_00, $this->memberOf($this->userWith(HouseholdRole::Viewer)));

        $json = json_decode($this->actingAs($this->owner)->get(route('households.export.download', [$this->household, 'json']).'?scope=household')->assertOk()->streamedContent(), true);

        $this->assertCount(2, $json['budgets']);
    }

    public function test_a_viewer_gets_an_empty_list(): void
    {
        $this->budget(100_00);

        $json = json_decode($this->actingAs($this->userWith(HouseholdRole::Viewer))->get(route('households.export.download', [$this->household, 'json']))->assertOk()->streamedContent(), true);

        $this->assertSame([], $json['budgets']);
    }
}
