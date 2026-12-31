<?php

namespace App\Export;

use Carbon\CarbonImmutable;
use Closure;

/**
 * Writes an export of a Household in the two formats, a piece at a time.
 *
 * JSON is one document with a list per registered part. CSV is a ZIP file with one CSV file per part, since a
 * spreadsheet holds one table. Both are streamed: rows are read in chunks and written as they come, so a large
 * Household never sits in memory. The formats are described in docs/export-format.md; change them there too, and raise
 * VERSION when a change would break a program reading the older one.
 */
class HouseholdExport
{
    public const FORMAT = 'abonemen-export';

    public const VERSION = 1;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public function __construct(private ExportRegistry $registry)
    {
        //
    }

    /**
     * Write the export as JSON: one record per line, so that the file stays readable and a tool can read it by line.
     *
     * @param  Closure(string): void  $write
     */
    public function json(ExportContext $context, Closure $write): void
    {
        $household = $context->household;

        $write("{\n");

        foreach ([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'scope' => $context->scope->value,
            'household' => [
                'id' => $household->ulid,
                'name' => $household->name,
                'main_currency' => $household->main_currency,
                'timezone' => $household->timezone,
            ],
        ] as $key => $value) {
            $write('  '.$this->encode($key).': '.$this->encode($value).",\n");
        }

        $parts = $this->registry->parts();

        foreach ($parts as $index => $part) {
            $write('  '.$this->encode($part->name()).': [');

            $empty = true;

            foreach ($part->rows($context) as $row) {
                $write(($empty ? "\n" : ",\n").'    '.$this->encode(array_combine($part->columns(), $this->ordered($part, $row))));
                $empty = false;
            }

            $write(($empty ? ']' : "\n  ]").($index === array_key_last($parts) ? "\n" : ",\n"));
        }

        $write("}\n");
    }

    /**
     * Write the export as a ZIP file of CSV files, named after the parts.
     *
     * @param  Closure(string): void  $write
     */
    public function csv(ExportContext $context, Closure $write): void
    {
        $zip = new ZipWriter($write);

        foreach ($this->registry->parts() as $part) {
            $zip->addFile($part->name().'.csv', function (Closure $out) use ($part, $context) {
                $out(Csv::line($part->columns()));

                foreach ($part->rows($context) as $row) {
                    $out(Csv::line($this->ordered($part, $row)));
                }
            });
        }

        $zip->finish(self::FORMAT.' version '.self::VERSION);
    }

    /**
     * Get the name of the file to download: the Household's ID, the date and the kind of export, and nothing a person
     * typed.
     */
    public function filename(ExportContext $context, string $extension): string
    {
        $date = CarbonImmutable::now($context->household->timezone)->format('Y-m-d');
        $kind = $context->scope === ExportScope::Household ? '-whole' : '';

        return 'abonemen-'.strtolower($context->household->ulid).$kind.'-'.$date.'.'.$extension;
    }

    /**
     * Get a row's values in the order of the part's columns, whatever order and extras the part gave.
     *
     * @param  array<string, string|int|bool|null>  $row
     * @return list<string|int|bool|null>
     */
    private function ordered(ExportPart $part, array $row): array
    {
        return array_map(fn (string $column) => $row[$column] ?? null, $part->columns());
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, self::JSON_FLAGS);
    }
}
