<?php

namespace App\Services\Import;

use Generator;
use League\Csv\Reader;
use League\Csv\Statement;

class CsvReader
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * Column headers, normalised to lowercase snake_case.
     *
     * @return array<string>
     */
    public function headers(): array
    {
        $reader = $this->reader();

        return array_map(
            fn (string $header) => str($header)->trim()->lower()->snake()->toString(),
            $reader->getHeader(),
        );
    }

    /**
     * Yield rows one at a time, keyed by normalised header.
     *
     * A generator, so a 200MB file never sits in memory.
     *
     * @return Generator<int, array<string, string>>
     */
    public function rows(): Generator
    {
        $reader = $this->reader();
        $headers = $this->headers();

        $records = Statement::create()->process($reader, $headers);

        $rowNumber = 1;

        foreach ($records as $record) {
            $rowNumber++;

            yield $rowNumber => array_map(
                fn ($value) => is_string($value) ? trim($value) : $value,
                $record,
            );
        }
    }

    public function count(): int
    {
        $reader = $this->reader();

        return max(0, count($reader) - 0);
    }

    private function reader(): Reader
    {
        $reader = Reader::createFromPath($this->path, 'r');
        $reader->setHeaderOffset(0);

        return $reader;
    }
}