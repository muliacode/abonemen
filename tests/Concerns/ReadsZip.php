<?php

namespace Tests\Concerns;

/**
 * Reads a ZIP file the way any program does, from the index at its end, and checks every file against its checksum.
 */
trait ReadsZip
{
    /**
     * @return array{files: array<string, string>, comment: string}
     */
    private function unzip(string $zip): array
    {
        $this->assertSame("PK\x03\x04", substr($zip, 0, 4), 'A ZIP file starts with a local file header.');

        $end = strrpos($zip, "PK\x05\x06");
        $this->assertNotFalse($end, 'The index at the end of the ZIP file is missing.');

        $index = unpack('Vsig/vdisk/vstart/vhere/vcount/Vsize/Voffset/vcomment', substr($zip, $end, 22));
        $comment = substr($zip, $end + 22, $index['comment']);

        $files = [];
        $position = $index['offset'];

        for ($i = 0; $i < $index['count']; $i++) {
            $entry = unpack('Vsig/vmade/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vname/vextra/vremark/vdisk/vinternal/Vexternal/Voffset', substr($zip, $position, 46));
            $this->assertSame(0x02014B50, $entry['sig']);
            $this->assertSame(0, $entry['method'], 'Files are stored, not compressed.');

            $name = substr($zip, $position + 46, $entry['name']);
            $position += 46 + $entry['name'] + $entry['extra'] + $entry['remark'];

            $local = unpack('Vsig/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vname/vextra', substr($zip, $entry['offset'], 30));
            $this->assertSame(0x04034B50, $local['sig']);

            $data = substr($zip, $entry['offset'] + 30 + $local['name'] + $local['extra'], $entry['csize']);

            $this->assertSame($entry['size'], strlen($data), "{$name} has the size the index says.");
            $this->assertSame($entry['crc'], crc32($data), "{$name} has the checksum the index says.");

            $descriptor = unpack('Vsig/Vcrc/Vcsize/Vsize', substr($zip, $entry['offset'] + 30 + $local['name'] + $local['extra'] + $entry['csize'], 16));
            $this->assertSame(0x08074B50, $descriptor['sig']);
            $this->assertSame($entry['crc'], $descriptor['crc']);
            $this->assertSame($entry['size'], $descriptor['size']);

            $files[$name] = $data;
        }

        return ['files' => $files, 'comment' => $comment];
    }

    /**
     * Read CSV text into rows of cells.
     *
     * @return list<list<string|null>>
     */
    private function csvRows(string $csv): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $rows = [];

        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
