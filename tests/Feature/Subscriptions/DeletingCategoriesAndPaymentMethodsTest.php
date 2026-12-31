<?php

namespace Tests\Feature\Subscriptions;

use App\Actions\Households\DeleteCategory;
use App\Actions\Households\DeletePaymentMethod;
use App\Models\PaymentMethod;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * ADR 0009: deleting a Category moves its Subscriptions to the fallback; deleting a Payment method leaves them with none.
 */
class DeletingCategoriesAndPaymentMethodsTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    public function test_deleting_a_category_moves_its_subscriptions_to_the_fallback(): void
    {
        $music = $this->household->categories()->create(['name' => 'Music box']);
        $one = $this->subscription(['category_id' => $music->id]);
        $two = $this->subscription(['category_id' => $music->id]);
        $elsewhere = $this->subscription();

        app(DeleteCategory::class)->handle($music);

        $fallback = $this->household->fallbackCategory();

        $this->assertModelMissing($music);
        $this->assertSame($fallback->id, $one->fresh()->category_id);
        $this->assertSame($fallback->id, $two->fresh()->category_id);
        $this->assertSame($fallback->id, $elsewhere->fresh()->category_id);
    }

    public function test_it_moves_them_to_the_fallback_even_after_it_was_renamed(): void
    {
        $this->household->fallbackCategory()->update(['name' => 'Other things']);
        $music = $this->household->categories()->create(['name' => 'Music box']);
        $subscription = $this->subscription(['category_id' => $music->id]);

        app(DeleteCategory::class)->handle($music);

        $this->assertSame('Other things', $subscription->fresh()->category->name);
    }

    public function test_only_the_subscriptions_of_that_household_move(): void
    {
        $music = $this->household->categories()->create(['name' => 'Music box']);
        $kept = $this->subscription(['category_id' => $this->household->categories()->create(['name' => 'Games box'])->id]);

        app(DeleteCategory::class)->handle($music);

        $this->assertSame('Games box', $kept->fresh()->category->name);
    }

    public function test_the_database_itself_refuses_to_leave_a_subscription_without_a_category(): void
    {
        $music = $this->household->categories()->create(['name' => 'Music box']);
        $this->subscription(['category_id' => $music->id]);

        $this->expectException(QueryException::class);

        // Bypassing the action: the database neither cascades nor sets it to null.
        \DB::table('categories')->where('id', $music->id)->delete();
    }

    public function test_deleting_a_payment_method_leaves_its_subscriptions_with_none(): void
    {
        $method = PaymentMethod::factory()->for($this->household)->create();
        $paid = $this->subscription(['payment_method_id' => $method->id]);
        $other = $this->subscription(['payment_method_id' => PaymentMethod::factory()->for($this->household)->create()->id]);

        app(DeletePaymentMethod::class)->handle($method);

        $this->assertModelExists($paid);
        $this->assertNull($paid->fresh()->payment_method_id);
        $this->assertNotNull($other->fresh()->payment_method_id);
    }
}
