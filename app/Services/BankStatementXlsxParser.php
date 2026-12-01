<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

class BankStatementXlsxParser
{
    private const MAX_ROWS = 500;

    private const MAX_UNCOMPRESSED_BYTES = 10_485_760;

    public function __construct(private readonly BankStatementCsvParser $csvParser)
    {
    }

    public function parse(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => 'XLSX import is unavailable because ZIP support is not installed.']);
        }

        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['file' => 'The XLSX workbook is invalid or cannot be opened.']);
        }

        $csvPath = tempnam(sys_get_temp_dir(), 'sfm-xlsx-');
        if ($csvPath === false) {
            $archive->close();
            throw ValidationException::withMessages(['file' => 'A temporary file could not be created for this import.']);
        }

        try {
            $this->assertSafeArchive($archive);
            $sharedStrings = $this->readSharedStrings($archive);
            $sheetPath = $this->firstWorksheetPath($archive);
            $sheetXml = $this->readXml($archive, $sheetPath);
            $sheetData = $sheetXml->xpath('//*[local-name()="sheetData"]');
            if (! is_array($sheetData) || ! isset($sheetData[0])) {
                throw ValidationException::withMessages(['file' => 'The workbook contains no readable worksheet rows.']);
            }

            $output = fopen($csvPath, 'wb');
            if ($output === false) {
                throw ValidationException::withMessages(['file' => 'The workbook could not be prepared for parsing.']);
            }

            try {
                $rowCount = 0;
                foreach ($sheetData[0]->xpath('./*[local-name()="row"]') ?: [] as $row) {
                    $values = [];
                    foreach ($row->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                        if ($cell->xpath('./*[local-name()="f"]') !== []) {
                            throw ValidationException::withMessages(['file' => 'Formula cells are not supported. Replace formulas with reviewed static values before importing.']);
                        }

                        $reference = (string) ($cell['r'] ?? '');
                        if (preg_match('/^([A-Z]+)[0-9]+$/i', $reference, $matches) !== 1) {
                            throw ValidationException::withMessages(['file' => 'The workbook contains a cell with an invalid reference.']);
                        }
                        $column = $this->columnIndex(strtoupper($matches[1]));
                        if ($column >= 100) {
                            throw ValidationException::withMessages(['file' => 'The workbook contains too many columns. Maximum supported columns: 100.']);
                        }
                        $values[$column] = $this->cellValue($cell, $sharedStrings);
                    }

                    if ($values === [] || array_filter($values, fn ($value) => trim((string) $value) !== '') === []) {
                        continue;
                    }
                    if (count($values) > 100) {
                        throw ValidationException::withMessages(['file' => 'The workbook contains too many columns. Maximum supported columns: 100.']);
                    }
                    $max = max(array_keys($values));
                    $line = [];
                    for ($i = 0; $i <= $max; $i++) {
                        $line[] = $values[$i] ?? '';
                    }
                    if ($rowCount > 0 && array_filter($line, fn ($value) => trim((string) $value) !== '') !== []) {
                        if ($rowCount > self::MAX_ROWS) {
                            throw ValidationException::withMessages(['file' => 'A single import may contain at most 500 transactions.']);
                        }
                    }
                    fputcsv($output, $line);
                    $rowCount++;
                }
            } finally {
                fclose($output);
            }
        } catch (\Throwable $exception) {
            @unlink($csvPath);
            throw $exception;
        } finally {
            $archive->close();
        }

        try {
            return $this->csvParser->parse($csvPath);
        } finally {
            @unlink($csvPath);
        }
    }

    private function assertSafeArchive(ZipArchive $archive): void
    {
        $total = 0;
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $stat = $archive->statIndex($i);
            $name = $stat['name'] ?? '';
            if (! is_string($name) || str_contains($name, '\\') || str_starts_with($name, '/') || preg_match('#(^|/)\\.\\.(/|$)#', $name)) {
                throw ValidationException::withMessages(['file' => 'The workbook contains an unsafe archive path.']);
            }
            if (str_starts_with(strtolower($name), 'xl/externallinks/') || preg_match('/^xl\\/vbaProject\\.bin$/i', $name)) {
                throw ValidationException::withMessages(['file' => 'Macro-enabled workbooks and external workbook links are not supported. Upload a standard .xlsx file.']);
            }
            $total += (int) ($stat['size'] ?? 0);
            if ($total > self::MAX_UNCOMPRESSED_BYTES) {
                throw ValidationException::withMessages(['file' => 'The uncompressed workbook exceeds the 10 MB safety limit.']);
            }
        }

        if ($archive->locateName('[Content_Types].xml') === false || $archive->locateName('xl/workbook.xml') === false) {
            throw ValidationException::withMessages(['file' => 'The uploaded file is not a valid Excel .xlsx workbook.']);
        }
    }

    private function readSharedStrings(ZipArchive $archive): array
    {
        $index = $archive->locateName('xl/sharedStrings.xml');
        if ($index === false) {
            return [];
        }
        $xml = $this->readXml($archive, 'xl/sharedStrings.xml');
        $strings = [];
        foreach ($xml->xpath('//*[local-name()="si"]') ?: [] as $item) {
            $parts = [];
            foreach ($item->xpath('.//*[local-name()="t"]') ?: [] as $text) {
                $parts[] = (string) $text;
            }
            $strings[] = implode('', $parts);
        }

        return $strings;
    }

    private function firstWorksheetPath(ZipArchive $archive): string
    {
        $workbook = $this->readXml($archive, 'xl/workbook.xml');
        $sheets = $workbook->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]');
        if (! is_array($sheets) || ! isset($sheets[0])) {
            throw ValidationException::withMessages(['file' => 'The workbook does not contain a worksheet.']);
        }
        $relationshipId = (string) $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $relationships = $this->readXml($archive, 'xl/_rels/workbook.xml.rels');
        foreach ($relationships->xpath('//*[local-name()="Relationship"]') ?: [] as $relationship) {
            if ((string) $relationship['Id'] !== $relationshipId) {
                continue;
            }
            $target = (string) $relationship['Target'];
            if (str_contains($target, '://') || str_starts_with($target, '/') || preg_match('#(^|/)\\.\\.(/|$)#', $target)) {
                break;
            }
            $path = str_starts_with($target, 'xl/') ? $target : 'xl/'.ltrim($target, '/');
            if ($archive->locateName($path) !== false) {
                return $path;
            }
        }

        throw ValidationException::withMessages(['file' => 'The first worksheet could not be resolved safely.']);
    }

    private function readXml(ZipArchive $archive, string $path): SimpleXMLElement
    {
        $contents = $archive->getFromName($path);
        if (! is_string($contents) || strlen($contents) > self::MAX_UNCOMPRESSED_BYTES) {
            throw ValidationException::withMessages(['file' => 'The workbook contains a missing or oversized XML document.']);
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $xml instanceof SimpleXMLElement) {
            throw ValidationException::withMessages(['file' => 'The workbook contains malformed XML.']);
        }

        return $xml;
    }

    private function cellValue(SimpleXMLElement $cell, array $sharedStrings): string
    {
        $type = (string) ($cell['t'] ?? 'n');
        $valueNodes = $cell->xpath('./*[local-name()="v"]');
        $value = isset($valueNodes[0]) ? (string) $valueNodes[0] : '';
        if ($type === 's') {
            $index = filter_var($value, FILTER_VALIDATE_INT);
            if ($index === false || ! array_key_exists($index, $sharedStrings)) {
                throw ValidationException::withMessages(['file' => 'The workbook references an invalid shared string.']);
            }

            return $sharedStrings[$index];
        }
        if ($type === 'inlineStr') {
            return implode('', array_map('strval', $cell->xpath('.//*[local-name()="t"]') ?: []));
        }
        if ($type === 'b') {
            return $value === '1' ? 'TRUE' : 'FALSE';
        }

        return $value;
    }

    private function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + ord($letter) - 64;
        }

        return $index - 1;
    }
}
