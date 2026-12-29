<?php
declare(strict_types=1);

namespace JH\Common;

use League\Csv\Bom;
use League\Csv\EscapeFormula;
use League\Csv\Writer;

/**
 * Generates RFC-4180 CSV downloads with UTF-8 BOM and formula-injection escaping.
 */
final class CsvExporter
{
    /**
     * @param list<string> $headers
     * @param iterable<array<int|string, scalar|null>> $rows
     */
    public static function make(array $headers, iterable $rows): string
    {
        $writer = Writer::fromString();
        $writer->setOutputBOM(Bom::Utf8);
        $writer->addFormatter((new EscapeFormula())->escapeRecord(...));
        $writer->insertOne($headers);
        foreach ($rows as $row) {
            $writer->insertOne(array_values($row));
        }
        return $writer->toString();
    }
}
