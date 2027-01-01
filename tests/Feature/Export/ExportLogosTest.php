<?php

namespace Tests\Feature\Export;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\MakesPictures;
use Tests\Concerns\ReadsZip;
use Tests\TestCase;

/**
 * A logo is protected data and a picture: the export says whether a Subscription has one and never carries the picture.
 */
class ExportLogosTest extends TestCase
{
    use BuildsSubscriptions, MakesPictures, ReadsZip, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    public function test_the_export_says_whether_a_subscription_has_a_logo_and_never_holds_the_picture(): void
    {
        $with = $this->subscription(['name' => 'Netflix']);
        $without = $this->subscription(['name' => 'Gym']);
        $picture = base64_encode($this->png());
        $with->logo()->create(['household_id' => $this->household->id, 'image' => $picture, 'source' => 'upload']);

        $response = $this->actingAs($this->owner)->get(route('households.export.download', [$this->household, 'json']).'?scope=visible')->assertOk();
        $body = $response->streamedContent();
        $export = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $flags = array_column($export['subscriptions'], 'has_logo', 'id');

        $this->assertSame([$with->id => true, $without->id => false], $flags);
        $this->assertStringNotContainsString(substr($picture, 0, 40), $body);
        $this->assertStringNotContainsString('iVBOR', $body);
    }
}
