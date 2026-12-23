<?php

declare(strict_types=1);

function pi_inventory_import_rows(string $path, string $extension, int $maxRows = 5001): array
{
    $extension = strtolower($extension);
    if ($extension === 'csv') {
        return pi_inventory_import_csv_rows($path, $maxRows);
    }
    if ($extension === 'xlsx') {
        return pi_inventory_import_xlsx_rows($path, $maxRows);
    }
    throw new RuntimeException('Upload a CSV or .xlsx inventory file.');
}

function pi_inventory_import_csv_rows(string $path, int $maxRows): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('The uploaded CSV file could not be read.');
    }

    try {
        $sample = fgets($handle);
        if ($sample === false) {
            throw new RuntimeException('The inventory file is empty.');
        }
        $sample = preg_replace('/^\xEF\xBB\xBF/', '', $sample);
        $delimiter = ',';
        foreach ([';', "\t"] as $candidate) {
            if (substr_count($sample, $candidate) > substr_count($sample, $delimiter)) {
                $delimiter = $candidate;
            }
        }
        rewind($handle);

        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $row = array_map(static fn($value): string => (string)($value ?? ''), $row);
            if (isset($row[0])) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
            }
            if (count($row) === 1 && trim($row[0]) === '') {
                continue;
            }
            $rows[] = $row;
            if (count($rows) > $maxRows) {
                throw new RuntimeException('The inventory file exceeds the maximum of ' . ($maxRows - 1) . ' data rows.');
            }
        }
    } finally {
        fclose($handle);
    }

    if (!$rows) {
        throw new RuntimeException('The inventory file contains no rows.');
    }
    return $rows;
}

function pi_inventory_import_xlsx_rows(string $path, int $maxRows): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('XLSX import is unavailable because PHP ZIP support is not enabled.');
    }

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('The uploaded XLSX file is invalid or damaged.');
    }

    try {
        if ($zip->numFiles > 1000) {
            throw new RuntimeException('The XLSX file contains too many internal files.');
        }
        $totalUncompressedBytes = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if (!$entry || str_contains((string)$entry['name'], '../')) {
                throw new RuntimeException('The XLSX file contains an invalid internal path.');
            }
            $totalUncompressedBytes += (int)$entry['size'];
            if ($totalUncompressedBytes > 25000000) {
                throw new RuntimeException('The XLSX file is too large to import safely.');
            }
        }

        $mainNamespace = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relationshipNamespace = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $packageRelationshipNamespace = 'http://schemas.openxmlformats.org/package/2006/relationships';

        $workbook = pi_inventory_import_load_xml($zip, 'xl/workbook.xml');
        $relationships = pi_inventory_import_load_xml($zip, 'xl/_rels/workbook.xml.rels');
        $sheets = $workbook->children($mainNamespace)->sheets->children($mainNamespace)->sheet;
        if (!isset($sheets[0])) {
            throw new RuntimeException('The XLSX file does not contain a worksheet.');
        }

        $sheetAttributes = $sheets[0]->attributes($relationshipNamespace);
        $relationshipId = (string)($sheetAttributes['id'] ?? '');
        $worksheetTarget = '';
        foreach ($relationships->children($packageRelationshipNamespace)->Relationship as $relationship) {
            $attributes = $relationship->attributes();
            if ((string)($attributes['Id'] ?? '') === $relationshipId) {
                $worksheetTarget = (string)($attributes['Target'] ?? '');
                break;
            }
        }
        if ($worksheetTarget === '') {
            throw new RuntimeException('The first XLSX worksheet could not be located.');
        }
        $worksheetPath = pi_inventory_import_resolve_xlsx_path($worksheetTarget);
        $worksheet = pi_inventory_import_load_xml($zip, $worksheetPath);

        $sharedStrings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $sharedDocument = pi_inventory_import_parse_xml($sharedXml, 'shared strings');
            foreach ($sharedDocument->children($mainNamespace)->si as $sharedString) {
                $sharedStrings[] = pi_inventory_import_xlsx_text($sharedString, $mainNamespace);
            }
        }

        $sheetData = $worksheet->children($mainNamespace)->sheetData;
        $rows = [];
        foreach ($sheetData->children($mainNamespace)->row as $rowNode) {
            $cells = [];
            $nextColumn = 0;
            foreach ($rowNode->children($mainNamespace)->c as $cell) {
                $attributes = $cell->attributes();
                $reference = strtoupper((string)($attributes['r'] ?? ''));
                $columnIndex = pi_inventory_import_xlsx_column_index($reference);
                if ($columnIndex === null) {
                    $columnIndex = $nextColumn;
                }
                if ($columnIndex > 63) {
                    throw new RuntimeException('The XLSX file contains a row with too many columns.');
                }
                $nextColumn = $columnIndex + 1;
                $type = (string)($attributes['t'] ?? '');
                $cellChildren = $cell->children($mainNamespace);
                if ($type === 'inlineStr') {
                    $value = pi_inventory_import_xlsx_text($cellChildren->is, $mainNamespace);
                } else {
                    $value = (string)($cellChildren->v ?? '');
                    if ($type === 's') {
                        $sharedIndex = filter_var($value, FILTER_VALIDATE_INT);
                        if ($sharedIndex === false || !array_key_exists($sharedIndex, $sharedStrings)) {
                            throw new RuntimeException('The XLSX file contains an invalid shared-string reference.');
                        }
                        $value = $sharedStrings[$sharedIndex];
                    }
                }
                $cells[$columnIndex] = $value;
            }

            if (!$cells) {
                continue;
            }
            $lastColumn = max(array_keys($cells));
            $row = [];
            for ($column = 0; $column <= $lastColumn; $column++) {
                $row[] = $cells[$column] ?? '';
            }
            $rows[] = $row;
            if (count($rows) > $maxRows) {
                throw new RuntimeException('The inventory file exceeds the maximum of ' . ($maxRows - 1) . ' data rows.');
            }
        }
    } finally {
        $zip->close();
    }

    if (!$rows) {
        throw new RuntimeException('The inventory file contains no rows.');
    }
    return $rows;
}

function pi_inventory_import_load_xml(ZipArchive $zip, string $path): SimpleXMLElement
{
    $contents = $zip->getFromName($path);
    if ($contents === false || strlen($contents) > 15000000) {
        throw new RuntimeException('The XLSX file is missing required data or contains oversized XML.');
    }
    return pi_inventory_import_parse_xml($contents, $path);
}

function pi_inventory_import_parse_xml(string $contents, string $source): SimpleXMLElement
{
    $previousErrorMode = libxml_use_internal_errors(true);
    try {
        $document = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
        if ($document === false) {
            throw new RuntimeException('The XLSX file contains invalid XML in ' . $source . '.');
        }
        return $document;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorMode);
    }
}

function pi_inventory_import_resolve_xlsx_path(string $target): string
{
    $target = str_replace('\\', '/', $target);
    $parts = str_starts_with($target, '/') ? [] : ['xl'];
    foreach (explode('/', ltrim($target, '/')) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            if (!$parts) {
                throw new RuntimeException('The XLSX worksheet path is invalid.');
            }
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return implode('/', $parts);
}

function pi_inventory_import_xlsx_column_index(string $reference): ?int
{
    if (!preg_match('/^([A-Z]+)/', $reference, $matches)) {
        return null;
    }
    $index = 0;
    foreach (str_split($matches[1]) as $letter) {
        $index = ($index * 26) + (ord($letter) - ord('A') + 1);
    }
    return $index - 1;
}

function pi_inventory_import_xlsx_text(SimpleXMLElement $node, string $namespace): string
{
    if (!$node) {
        return '';
    }
    $node->registerXPathNamespace('x', $namespace);
    $textNodes = $node->xpath('.//x:t');
    if (!$textNodes) {
        return '';
    }
    return implode('', array_map(static fn(SimpleXMLElement $text): string => (string)$text, $textNodes));
}
