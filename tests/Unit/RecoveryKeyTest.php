<?php

namespace Tests\Unit;

use App\Exceptions\ProtectionException;
use App\Support\RecoveryKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RecoveryKeyTest extends TestCase
{
    public function test_a_key_is_fourteen_groups_of_four_readable_symbols(): void
    {
        $key = RecoveryKey::make();

        $this->assertCount(14, $key->groups());
        $this->assertMatchesRegularExpression('/^([A-Z2-9]{4}-){13}[A-Z2-9]{4}$/', $key->toString());
        $this->assertDoesNotMatchRegularExpression('/[01OI]/', $key->toString());
    }

    public function test_every_key_is_different(): void
    {
        $this->assertNotSame(RecoveryKey::make()->toString(), RecoveryKey::make()->toString());
    }

    public function test_a_key_is_read_back_however_it_was_typed(): void
    {
        $key = RecoveryKey::make();

        $typed = strtolower(str_replace('-', '  ', $key->toString()))."\n";

        $this->assertSame($key->toString(), RecoveryKey::parse($typed)->toString());
        $this->assertSame($key->toString(), RecoveryKey::parse(str_replace('-', '', $key->toString()))->toString());
    }

    public function test_a_typing_mistake_is_caught_before_anything_is_tried(): void
    {
        $key = RecoveryKey::make();
        $groups = $key->groups();
        $groups[3] = $groups[3][0] === 'A' ? 'B'.substr($groups[3], 1) : 'A'.substr($groups[3], 1);

        $this->expectException(ProtectionException::class);

        RecoveryKey::parse(implode('-', $groups));
    }

    #[DataProvider('notKeys')]
    public function test_text_that_is_not_a_key_is_refused(string $text): void
    {
        $this->expectException(ProtectionException::class);

        RecoveryKey::parse($text);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notKeys(): array
    {
        return [
            'empty' => [''],
            'too short' => ['ABCD-EFGH'],
            'letters that are not used' => [str_repeat('0000-', 13).'0000'],
            'the right length, no meaning' => [str_repeat('AAAA-', 13).'AAAA'],
        ];
    }

    public function test_only_the_holder_of_the_key_opens_what_was_sealed_to_it(): void
    {
        $key = RecoveryKey::make();
        $sealed = RecoveryKey::seal('a secret', $key->publicKey());

        $this->assertSame('a secret', RecoveryKey::parse($key->toString())->open($sealed));
        $this->assertNull(RecoveryKey::make()->open($sealed));
        $this->assertStringNotContainsString('a secret', $sealed);
    }

    public function test_the_public_half_tells_nothing_about_the_key(): void
    {
        $key = RecoveryKey::make();

        $this->assertStringNotContainsString(str_replace('-', '', $key->toString()), base64_encode($key->publicKey()));
        $this->assertSame($key->publicKey(), RecoveryKey::parse($key->toString())->publicKey());
    }

    public function test_a_group_is_checked_however_it_is_typed(): void
    {
        $key = RecoveryKey::make();
        $third = $key->groups()[2];

        $this->assertTrue($key->hasGroup(3, strtolower($third)));
        $this->assertTrue($key->hasGroup(3, " {$third}\n"));
        $this->assertFalse($key->hasGroup(4, $third));
        $this->assertFalse($key->hasGroup(3, ''));
        $this->assertFalse($key->hasGroup(99, $third));
    }

    public function test_a_key_is_never_written_out_by_accident(): void
    {
        $key = RecoveryKey::make();

        $this->assertStringNotContainsString($key->groups()[0], print_r($key, true));
        $this->assertStringNotContainsString($key->groups()[0], (string) $key);

        $this->expectException(\LogicException::class);

        serialize($key);
    }
}
