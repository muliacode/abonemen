<?php

namespace Tests\Unit\Export;

use App\Export\ZipWriter;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\ReadsZip;

class ZipWriterTest extends TestCase
{
    use ReadsZip;

    public function test_files_written_in_pieces_are_read_back_whole(): void
    {
        $zip = '';
        $writer = new ZipWriter(function (string $bytes) use (&$zip) {
            $zip .= $bytes;
        });

        $writer->addFile('one.csv', function (callable $out) {
            $out("id,name\r\n");
            $out("1,Café ☕\r\n");
        });
        $writer->addFile('empty.csv', fn (callable $out) => null);
        $writer->addFile('binary.bin', fn (callable $out) => $out(random_bytes(70000)));
        $writer->finish('a comment');

        $read = $this->unzip($zip);

        $this->assertSame(['one.csv', 'empty.csv', 'binary.bin'], array_keys($read['files']));
        $this->assertSame("id,name\r\n1,Café ☕\r\n", $read['files']['one.csv']);
        $this->assertSame('', $read['files']['empty.csv']);
        $this->assertSame(70000, strlen($read['files']['binary.bin']));
        $this->assertSame('a comment', $read['comment']);
    }
}
