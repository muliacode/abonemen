<?php

namespace App\Export;

use Closure;
use RuntimeException;

/**
 * Writes a ZIP file to a stream as it goes, without keeping any file whole in memory or on disk.
 *
 * Files are stored, not compressed, and each carries its size and checksum after its data (a data descriptor), which is
 * what lets it start before its size is known. Anything that opens ZIP files reads it. It does not write ZIP64, so a
 * file or the whole archive over 4 GB is refused rather than written wrong.
 */
final class ZipWriter
{
    private const LIMIT = 0xFFFFFFFF;

    /** General purpose flags: sizes follow the data (bit 3) and names are UTF-8 (bit 11). */
    private const FLAGS = 0x0808;

    private int $offset = 0;

    /** @var list<array{name: string, crc: int, size: int, offset: int}> */
    private array $entries = [];

    /**
     * @param  Closure(string): void  $write  Where the bytes go.
     */
    public function __construct(private Closure $write, private ?int $time = null)
    {
        $this->time ??= time();
    }

    /**
     * Add a file, whose content is written by the callback through the function it is handed.
     *
     * @param  Closure(Closure(string): void): void  $content
     */
    public function addFile(string $name, Closure $content): void
    {
        $entry = ['name' => $name, 'crc' => 0, 'size' => 0, 'offset' => $this->offset];

        $this->emit(pack('VvvvvvVVVvv', 0x04034B50, 20, self::FLAGS, 0, $this->dosTime(), $this->dosDate(), 0, 0, 0, strlen($name), 0).$name);

        $hash = hash_init('crc32b');

        $content(function (string $chunk) use (&$entry, $hash): void {
            hash_update($hash, $chunk);
            $entry['size'] += strlen($chunk);
            $this->emit($chunk);
        });

        $entry['crc'] = (int) hexdec(hash_final($hash));

        $this->limit($entry['size']);
        $this->emit(pack('VVVV', 0x08074B50, $entry['crc'], $entry['size'], $entry['size']));

        $this->entries[] = $entry;
    }

    /**
     * Write the index at the end of the file. Call it once, after the last file.
     */
    public function finish(string $comment = ''): void
    {
        $start = $this->offset;

        foreach ($this->entries as $entry) {
            $this->emit(pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50, 20, 20, self::FLAGS, 0, $this->dosTime(), $this->dosDate(), $entry['crc'], $entry['size'], $entry['size'],
                strlen($entry['name']), 0, 0, 0, 0, 0, $entry['offset'],
            ).$entry['name']);
        }

        $size = $this->offset - $start;
        $this->limit($this->offset);

        $this->emit(pack('VvvvvVVv', 0x06054B50, 0, 0, count($this->entries), count($this->entries), $size, $start, strlen($comment)).$comment);
    }

    private function emit(string $bytes): void
    {
        $this->offset += strlen($bytes);
        ($this->write)($bytes);
    }

    private function limit(int $size): void
    {
        if ($size > self::LIMIT) {
            throw new RuntimeException('An export this large does not fit in a ZIP file; download the JSON instead.');
        }
    }

    private function dosTime(): int
    {
        $date = getdate($this->time);

        return ($date['hours'] << 11) | ($date['minutes'] << 5) | intdiv($date['seconds'], 2);
    }

    private function dosDate(): int
    {
        $date = getdate($this->time);

        return ((max(1980, $date['year']) - 1980) << 9) | ($date['mon'] << 5) | $date['mday'];
    }
}
