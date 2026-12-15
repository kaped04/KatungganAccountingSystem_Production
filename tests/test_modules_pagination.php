<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/pagination.php';
require_once __DIR__ . '/../app/database.php';

echo "=== TESTING MODULES PAGINATION (Purchases, Collections, Expenses) ===\n\n";

$failures = 0;
function test_assert(bool $cond, string $msg): void {
    global $failures;
    if ($cond) {
        echo "  [PASS] $msg\n";
    } else {
        echo "  [FAIL] $msg\n";
        $failures++;
    }
}

// -------------------------------------------------------------
// 1. UNIT TESTS: app_paginate()
// -------------------------------------------------------------
echo "1. Testing app_paginate() logic...\n";

// Test 1.1: Default page 1 with 248 records at 25 per page
$p = app_paginate(248, 1, 25);
test_assert($p['total'] === 248, "Total records is 248");
test_assert($p['per_page'] === 25, "Per page is 25");
test_assert($p['page'] === 1, "Page is 1");
test_assert($p['total_pages'] === 10, "Total pages is 10 (ceil(248/25))");
test_assert($p['offset'] === 0, "Offset is 0");
test_assert($p['start'] === 1, "Start index is 1");
test_assert($p['end'] === 25, "End index is 25");
test_assert($p['has_prev'] === false, "Page 1 has no previous");
test_assert($p['has_next'] === true, "Page 1 has next");

// Test 1.2: Middle page (page 4)
$p4 = app_paginate(248, 4, 25);
test_assert($p4['page'] === 4, "Page is 4");
test_assert($p4['offset'] === 75, "Offset is 75 ((4-1)*25)");
test_assert($p4['start'] === 76, "Start index is 76");
test_assert($p4['end'] === 100, "End index is 100");
test_assert($p4['has_prev'] === true, "Page 4 has previous");
test_assert($p4['has_next'] === true, "Page 4 has next");

// Test 1.3: Last page (page 10)
$p10 = app_paginate(248, 10, 25);
test_assert($p10['page'] === 10, "Page is 10");
test_assert($p10['offset'] === 225, "Offset is 225");
test_assert($p10['start'] === 226, "Start index is 226");
test_assert($p10['end'] === 248, "End index is 248");
test_assert($p10['has_prev'] === true, "Page 10 has previous");
test_assert($p10['has_next'] === false, "Page 10 has no next");

// Test 1.4: Page bounds clamping (high)
$pHigh = app_paginate(248, 999, 25);
test_assert($pHigh['page'] === 10, "Page 999 clamps to max page (10)");

// Test 1.5: Page bounds clamping (low / negative)
$pLow = app_paginate(248, -5, 25);
test_assert($pLow['page'] === 1, "Page -5 clamps to min page (1)");

// Test 1.6: Allowed rows-per-page options (10, 25, 50, 100)
$p10s = app_paginate(100, 1, 10);
test_assert($p10s['per_page'] === 10 && $p10s['total_pages'] === 10, "per_page=10 yields 10 pages for 100 records");

$p50s = app_paginate(100, 1, 50);
test_assert($p50s['per_page'] === 50 && $p50s['total_pages'] === 2, "per_page=50 yields 2 pages for 100 records");

$p100s = app_paginate(100, 1, 100);
test_assert($p100s['per_page'] === 100 && $p100s['total_pages'] === 1, "per_page=100 yields 1 page for 100 records");

// Test 1.7: Invalid rows-per-page falls back to default 25
$pInvalidSize = app_paginate(100, 1, 37);
test_assert($pInvalidSize['per_page'] === 25, "Invalid per_page 37 defaults to 25");

// Test 1.8: Empty dataset (0 records)
$pEmpty = app_paginate(0, 1, 25);
test_assert($pEmpty['total'] === 0, "Empty total is 0");
test_assert($pEmpty['total_pages'] === 1, "Empty total pages is 1");
test_assert($pEmpty['start'] === 0 && $pEmpty['end'] === 0, "Empty start and end are 0");
test_assert($pEmpty['has_prev'] === false && $pEmpty['has_next'] === false, "Empty has neither prev nor next");


// -------------------------------------------------------------
// 2. UNIT TESTS: app_pagination_url()
// -------------------------------------------------------------
echo "\n2. Testing app_pagination_url()...\n";

$params = ['tab' => 'completed', 'search' => 'meat', 'per_page' => 50, 'action' => 'delete', '_csrf' => 'token123'];
$url = app_pagination_url('purchases.php', $params, 3);

test_assert(strpos($url, 'purchases.php?') === 0, "URL starts with purchases.php?");
test_assert(strpos($url, 'tab=completed') !== false, "URL preserves tab=completed");
test_assert(strpos($url, 'search=meat') !== false, "URL preserves search filter");
test_assert(strpos($url, 'per_page=50') !== false, "URL preserves per_page=50");
test_assert(strpos($url, 'page=3') !== false, "URL sets page=3");
test_assert(strpos($url, 'action=') === false, "URL strips dangerous action param");
test_assert(strpos($url, '_csrf=') === false, "URL strips _csrf param");


// -------------------------------------------------------------
// 3. UI RENDERING TESTS: app_render_pagination()
// -------------------------------------------------------------
echo "\n3. Testing app_render_pagination() HTML output...\n";

$html = app_render_pagination($p, 'purchases.php', ['tab' => 'open'], 'purchase orders');
test_assert(strpos($html, 'class="pagination-bar"') !== false, "Contains .pagination-bar");
test_assert(strpos($html, 'Showing <strong>1</strong>&ndash;<strong>25</strong> of <strong>248</strong> purchase orders') !== false, "Contains correct Showing info");
test_assert(strpos($html, 'Previous') !== false, "Contains Previous button");
test_assert(strpos($html, 'is-disabled') !== false, "Previous button is disabled on page 1");
test_assert(strpos($html, 'Next') !== false, "Contains Next button");
test_assert(strpos($html, 'Rows per page:') !== false, "Contains Rows per page label");
test_assert(strpos($html, '<option value="10"') !== false, "Contains 10 rows option");
test_assert(strpos($html, '<option value="25" selected') !== false, "Contains 25 rows option selected");
test_assert(strpos($html, '<option value="50"') !== false, "Contains 50 rows option");
test_assert(strpos($html, '<option value="100"') !== false, "Contains 100 rows option");
test_assert(strpos($html, '&hellip;') !== false, "Contains smart ellipsis for 10 pages");

// Render empty dataset
$emptyHtml = app_render_pagination($pEmpty, 'purchases.php', [], 'purchase orders');
test_assert(strpos($emptyHtml, 'Showing 0 purchase orders') !== false, "Empty state shows 'Showing 0 purchase orders'");


// -------------------------------------------------------------
// 4. MODULE FILES INTEGRATION CHECKS
// -------------------------------------------------------------
echo "\n4. Verifying integration in module files...\n";

// Purchases
$purchasesCode = file_get_contents(__DIR__ . '/../public/purchases.php');
test_assert(strpos($purchasesCode, "require_once __DIR__ . '/../app/pagination.php';") !== false, "purchases.php includes app/pagination.php");
test_assert(strpos($purchasesCode, "app_paginate(count(\$purchaseOrders)") !== false, "purchases.php computes pagination on filtered POs");
test_assert(strpos($purchasesCode, "app_render_pagination(\$poPagination, 'purchases.php'") !== false, "purchases.php renders pagination bar");
test_assert(strpos($purchasesCode, "\$pagedPurchaseOrders") !== false, "purchases.php renders paged slice of purchase orders");

// Expenses
$expensesCode = file_get_contents(__DIR__ . '/../public/expenses.php');
test_assert(strpos($expensesCode, "require_once __DIR__ . '/../app/pagination.php';") !== false, "expenses.php includes app/pagination.php");
test_assert(strpos($expensesCode, "SELECT COUNT(*) FROM expenses WHERE") !== false, "expenses.php performs SQL COUNT(*)");
test_assert(strpos($expensesCode, "app_paginate(\$totalExpensesCount") !== false, "expenses.php computes pagination on total matching expenses");
test_assert(strpos($expensesCode, "LIMIT {\$expensePagination['per_page']} OFFSET {\$expensePagination['offset']}") !== false, "expenses.php fetches paged slice via SQL LIMIT/OFFSET");
test_assert(strpos($expensesCode, "app_render_pagination(\$expensePagination, 'expenses.php'") !== false, "expenses.php renders pagination bar");

// Collections
$collectionsCode = file_get_contents(__DIR__ . '/../public/collections.php');
test_assert(strpos($collectionsCode, 'id="shiftPaginationBar"') !== false, "collections.php has #shiftPaginationBar markup");
test_assert(strpos($collectionsCode, 'id="shiftPerPageSelect"') !== false, "collections.php has #shiftPerPageSelect");
test_assert(strpos($collectionsCode, 'id="reportPagination"') !== false, "collections.php has #reportPagination nav");

$collectionsJs = file_get_contents(__DIR__ . '/../public/js/collections.js');
test_assert(strpos($collectionsJs, "shiftPerPageSelect") !== false, "collections.js binds shiftPerPageSelect");
test_assert(strpos($collectionsJs, "renderShiftPagination") !== false, "collections.js has renderShiftPagination");
test_assert(strpos($collectionsJs, "currentShiftPage = 1") !== false, "collections.js resets to page 1 on filter/size change");

// CSS
$collectionsCss = file_get_contents(__DIR__ . '/../public/css/collections.css');
test_assert(strpos($collectionsCss, ".pagination-bar") !== false, "collections.css defines .pagination-bar");
test_assert(strpos($collectionsCss, ".pagination-controls") !== false, "collections.css defines .pagination-controls");
test_assert(strpos($collectionsCss, ".pagination-size-form") !== false, "collections.css defines .pagination-size-form");


// -------------------------------------------------------------
// 5. DATABASE QUERY VERIFICATION
// -------------------------------------------------------------
echo "\n5. Testing live DB queries for pagination...\n";

try {
    // Check PO count in DB
    $poCount = (int)$pdo->query("SELECT COUNT(*) FROM purchase_orders")->fetchColumn();
    echo "  Total POs in DB: $poCount\n";
    test_assert($poCount >= 0, "PO count query succeeded");

    // Check Expenses count in DB
    $expCount = (int)$pdo->query("SELECT COUNT(*) FROM expenses")->fetchColumn();
    echo "  Total Expenses in DB: $expCount\n";
    test_assert($expCount >= 0, "Expenses count query succeeded");

    // Check Shift reports count in DB
    $srCount = (int)$pdo->query("SELECT COUNT(*) FROM daily_sales_reports")->fetchColumn();
    echo "  Total Shift Reports in DB: $srCount\n";
    test_assert($srCount >= 0, "Shift reports count query succeeded");
} catch (Throwable $e) {
    test_assert(false, "DB query failed: " . $e->getMessage());
}

echo "\n=== TEST SUMMARY: " . ($failures === 0 ? "ALL TESTS PASSED!" : "$failures TEST(S) FAILED!") . " ===\n";
exit($failures === 0 ? 0 : 1);
