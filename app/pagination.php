<?php
declare(strict_types=1);

/**
 * Katunggan Cove Resort - Standardized Pagination Helper
 * Provides server-side pagination calculation and clean UI rendering
 * across Purchase & Payables, Collections & Revenue, and Expenses & Cost of Service.
 */

if (!function_exists('app_paginate')) {
    /**
     * Compute pagination metrics
     *
     * @param int $totalRecords Total matching records
     * @param int $currentPage Requested page number
     * @param int $perPage Rows per page (10, 25, 50, 100; default 25)
     * @return array Pagination data structure
     */
    function app_paginate(int $totalRecords, int $currentPage = 1, int $perPage = 25): array
    {
        $allowedSizes = [10, 25, 50, 100];
        if (!in_array($perPage, $allowedSizes, true)) {
            $perPage = 25;
        }

        $totalPages = max(1, (int)ceil($totalRecords / $perPage));
        $page = max(1, min($currentPage, $totalPages));
        $offset = ($page - 1) * $perPage;
        $start = $totalRecords > 0 ? $offset + 1 : 0;
        $end = min($offset + $perPage, $totalRecords);

        // Smart visible window for page numbers (e.g. 1 2 3 ... 10)
        $visibleStart = max(1, min($page - 2, $totalPages - 4));
        $visibleEnd = min($totalPages, $visibleStart + 4);

        return [
            'total' => $totalRecords,
            'per_page' => $perPage,
            'page' => $page,
            'total_pages' => $totalPages,
            'offset' => $offset,
            'start' => $start,
            'end' => $end,
            'visible_start' => $visibleStart,
            'visible_end' => $visibleEnd,
            'has_prev' => $page > 1,
            'has_next' => $page < $totalPages,
        ];
    }
}

if (!function_exists('app_pagination_url')) {
    /**
     * Build URL for a target page preserving active filters
     *
     * @param string $baseUrl Base script (e.g. purchases.php)
     * @param array $params Active query parameters
     * @param int $targetPage Target page number
     * @return string Safe relative URL
     */
    function app_pagination_url(string $baseUrl, array $params, int $targetPage): string
    {
        $q = $params;
        $q['page'] = $targetPage;
        unset($q['action'], $q['_csrf']);
        return htmlspecialchars($baseUrl . '?' . http_build_query($q));
    }
}

if (!function_exists('app_render_pagination')) {
    /**
     * Render the standardized pagination bar at the bottom of a table
     *
     * @param array $p Pagination array from app_paginate()
     * @param string $baseUrl Base script filename (e.g. purchases.php)
     * @param array $params Active GET parameters
     * @param string $recordLabel Name of records (e.g. 'records', 'purchase orders', 'expenses')
     * @return string HTML string
     */
    function app_render_pagination(array $p, string $baseUrl, array $params, string $recordLabel = 'records'): string
    {
        $selectId = 'perPageSelect_' . substr(md5($baseUrl . $recordLabel), 0, 8);
        ob_start();
        ?>
        <div class="pagination-bar" data-pagination-bar>
            <div class="pagination-info">
                <?php if ($p['total'] > 0): ?>
                    Showing <strong><?= number_format($p['start']) ?></strong>&ndash;<strong><?= number_format($p['end']) ?></strong> of <strong><?= number_format($p['total']) ?></strong> <?= htmlspecialchars($recordLabel) ?>
                <?php else: ?>
                    Showing 0 <?= htmlspecialchars($recordLabel) ?>
                <?php endif; ?>
            </div>

            <nav class="pagination-controls" aria-label="Page navigation">
                <?php if ($p['has_prev']): ?>
                    <a href="<?= app_pagination_url($baseUrl, $params, $p['page'] - 1) ?>" class="btn btn-secondary btn-sm" aria-label="Previous page">&lsaquo; Previous</a>
                <?php else: ?>
                    <span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">&lsaquo; Previous</span>
                <?php endif; ?>

                <?php if ($p['total_pages'] > 1): ?>
                    <?php if ($p['visible_start'] > 1): ?>
                        <a href="<?= app_pagination_url($baseUrl, $params, 1) ?>" class="btn btn-secondary btn-sm" aria-label="Page 1">1</a>
                        <?php if ($p['visible_start'] > 2): ?><span class="pagination-ellipsis" aria-hidden="true">&hellip;</span><?php endif; ?>
                    <?php endif; ?>

                    <?php for ($i = $p['visible_start']; $i <= $p['visible_end']; $i++): ?>
                        <?php if ($i === $p['page']): ?>
                            <span class="btn btn-primary btn-sm" aria-current="page"><?= $i ?></span>
                        <?php else: ?>
                            <a href="<?= app_pagination_url($baseUrl, $params, $i) ?>" class="btn btn-secondary btn-sm" aria-label="Page <?= $i ?>"><?= $i ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($p['visible_end'] < $p['total_pages']): ?>
                        <?php if ($p['visible_end'] < $p['total_pages'] - 1): ?><span class="pagination-ellipsis" aria-hidden="true">&hellip;</span><?php endif; ?>
                        <a href="<?= app_pagination_url($baseUrl, $params, $p['total_pages']) ?>" class="btn btn-secondary btn-sm" aria-label="Page <?= $p['total_pages'] ?>"><?= $p['total_pages'] ?></a>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="btn btn-primary btn-sm" aria-current="page">1</span>
                <?php endif; ?>

                <?php if ($p['has_next']): ?>
                    <a href="<?= app_pagination_url($baseUrl, $params, $p['page'] + 1) ?>" class="btn btn-secondary btn-sm" aria-label="Next page">Next &rsaquo;</a>
                <?php else: ?>
                    <span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">Next &rsaquo;</span>
                <?php endif; ?>
            </nav>

            <form method="GET" action="<?= htmlspecialchars($baseUrl) ?>" class="pagination-size-form">
                <?php foreach ($params as $k => $v): ?>
                    <?php if ($k !== 'per_page' && $k !== 'page' && $v !== '' && $v !== null && is_scalar($v)): ?>
                        <input type="hidden" name="<?= htmlspecialchars((string)$k) ?>" value="<?= htmlspecialchars((string)$v) ?>">
                    <?php endif; ?>
                <?php endforeach; ?>
                <input type="hidden" name="page" value="1">
                <label for="<?= $selectId ?>">Rows per page:</label>
                <select id="<?= $selectId ?>" name="per_page" onchange="this.form.submit()">
                    <option value="10" <?= $p['per_page'] === 10 ? 'selected' : '' ?>>10</option>
                    <option value="25" <?= $p['per_page'] === 25 ? 'selected' : '' ?>>25</option>
                    <option value="50" <?= $p['per_page'] === 50 ? 'selected' : '' ?>>50</option>
                    <option value="100" <?= $p['per_page'] === 100 ? 'selected' : '' ?>>100</option>
                </select>
            </form>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}
