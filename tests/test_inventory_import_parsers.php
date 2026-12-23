<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/inventory_import.php';

$passed = 0;
$failed = 0;

function inventoryImportCheck(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}\n";
    }
}

$csvPath = tempnam(sys_get_temp_dir(), 'inventory-import-csv-');
if ($csvPath === false) {
    fwrite(STDERR, "Could not create a temporary CSV file.\n");
    exit(2);
}

$xlsxPath = tempnam(sys_get_temp_dir(), 'inventory-import-xlsx-');
if ($xlsxPath === false) {
    unlink($csvPath);
    fwrite(STDERR, "Could not create a temporary XLSX file.\n");
    exit(2);
}

try {
    file_put_contents(
        $csvPath,
        "\xEF\xBB\xBFProduct Name;Item Code;Remarks\n\"Tea, Green\";TEA-01;\"Imported; bulk\"\n"
    );
    $csvRows = pi_inventory_import_rows($csvPath, 'csv');
    inventoryImportCheck($csvRows[0] === ['Product Name', 'Item Code', 'Remarks'], 'CSV header and UTF-8 BOM are parsed');
    inventoryImportCheck($csvRows[1] === ['Tea, Green', 'TEA-01', 'Imported; bulk'], 'CSV quoted fields and semicolon delimiter are parsed');

    $zip = new ZipArchive();
    if ($zip->open($xlsxPath, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create a temporary XLSX workbook.');
    }
    $zip->addFromString(
        'xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Items" sheetId="1" r:id="rId1"/></sheets></workbook>'
    );
    $zip->addFromString(
        'xl/_rels/workbook.xml.rels',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>'
    );
    $zip->addFromString(
        'xl/sharedStrings.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="4" uniqueCount="4">'
        . '<si><t>Product Name</t></si><si><t>Unit</t></si><si><t>Initial Quantity</t></si><si><t>Bed Linen Set</t></si>'
        . '</sst>'
    );
    $zip->addFromString(
        'xl/worksheets/sheet1.xml',
        '<?xml version="1.0" encoding="UTF-8"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c></row>'
        . '<row r="2"><c r="A2" t="s"><v>3</v></c><c r="B2" t="inlineStr"><is><t>set</t></is></c><c r="C2"><v>2.5</v></c></row>'
        . '</sheetData></worksheet>'
    );
    $zip->close();

    $xlsxRows = pi_inventory_import_rows($xlsxPath, 'xlsx');
    inventoryImportCheck($xlsxRows[0] === ['Product Name', 'Unit', 'Initial Quantity'], 'XLSX shared-string headers are parsed');
    inventoryImportCheck($xlsxRows[1] === ['Bed Linen Set', 'set', '2.5'], 'XLSX shared strings, inline strings, and numeric cells are parsed');

    $limitExceeded = false;
    try {
        pi_inventory_import_rows($csvPath, 'csv', 1);
    } catch (RuntimeException $exception) {
        $limitExceeded = str_contains($exception->getMessage(), 'maximum');
    }
    inventoryImportCheck($limitExceeded, 'CSV row limit is enforced');
} finally {
    unlink($csvPath);
    unlink($xlsxPath);
}

echo "\nInventory import parser results: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
