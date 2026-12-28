/**
 * Shared compact, monochrome print template for accounting reports.
 * Report export actions should pass report data and table markup to this renderer.
 * Users can print or save the rendered document as PDF from the browser dialog.
 */
(function (window) {
    'use strict';

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function normalizePrintTables(tableHtml) {
        const holder = document.createElement('div');
        holder.innerHTML = tableHtml || '';
        holder.querySelectorAll('table').forEach(function (table) {
            const headerRow = table.querySelector('thead tr');
            if (!headerRow) return;

            const headerCells = Array.from(headerRow.children).filter(function (cell) {
                return cell.matches('th,td');
            });
            const remarksIndexes = headerCells
                .map(function (cell, index) {
                    return /^remarks?$/i.test(cell.textContent.trim()) ? index : -1;
                })
                .filter(function (index) { return index >= 0; });

            remarksIndexes.reverse().forEach(function (columnIndex) {
                table.querySelectorAll('tr').forEach(function (row) {
                    const cells = Array.from(row.children).filter(function (cell) {
                        return cell.matches('th,td');
                    });
                    let currentColumn = 0;
                    cells.some(function (cell) {
                        const span = Math.max(1, cell.colSpan || 1);
                        const coversRemovedColumn = columnIndex >= currentColumn
                            && columnIndex < currentColumn + span;
                        currentColumn += span;
                        if (!coversRemovedColumn) return false;
                        if (span > 1) cell.colSpan = span - 1;
                        else cell.remove();
                        return true;
                    });
                });
            });

            const currentHeaders = Array.from(headerRow.children).filter(function (cell) {
                return cell.matches('th,td');
            });
            const currencyColumns = new Set();
            currentHeaders.forEach(function (header, columnIndex) {
                const label = header.textContent.trim();
                const isCountColumn = /count|number of|reports?|transactions?|qty|quantity/i.test(label);
                const isCurrencyColumn = !isCountColumn
                    && /cash|card|online|revenue|amount|debit|credit|balance|cost|price|total/i.test(label);
                if (!isCurrencyColumn) return;
                currencyColumns.add(columnIndex);
                const currencySymbol = window.KatungganSettings?.currencySymbol || '';
                if (/PHP/i.test(label)) {
                    header.textContent = label.replace(/PHP/ig, currencySymbol);
                } else if (currencySymbol && !label.includes(currencySymbol)) {
                    header.textContent = label + ` (${currencySymbol})`;
                }
                header.classList.add('numeric');
            });

            table.querySelectorAll('tbody tr, tfoot tr').forEach(function (row) {
                const cells = Array.from(row.children).filter(function (cell) {
                    return cell.matches('th,td');
                });
                const isTotalRow = row.closest('tfoot') !== null
                    || row.classList.contains('excel-total-row')
                    || /^\s*(grand\s+)?totals?\b/i.test(cells[0]?.textContent || '');
                currencyColumns.forEach(function (columnIndex) {
                    const cell = cells[columnIndex];
                    if (!cell) return;
                    const original = cell.textContent.trim();
                    const cleaned = original.replace(/\\u20b1|₱|PHP|â‚±/gi, '').trim();
                    const numeric = Number(cleaned.replace(/,/g, '').replace(/[()]/g, function (mark) {
                        return mark === '(' ? '-' : '';
                    }));
                    if (!Number.isFinite(numeric)) return;
                    cell.classList.add('numeric');
                    if (numeric === 0 && !isTotalRow) {
                        cell.textContent = '\u2014';
                        cell.classList.add('print-zero-value');
                    } else {
                        cell.textContent = (window.KatungganSettings?.currencySymbol || '') + cleaned;
                    }
                });
            });

            const dateHeader = currentHeaders[0]?.textContent.trim() || '';
            if (/date/i.test(dateHeader)) {
                let previousDate = '';
                table.querySelectorAll('tbody tr').forEach(function (row) {
                    const dateCell = row.querySelector('th,td');
                    const dateValue = (dateCell?.textContent || '').trim();
                    if (!dateValue) return;
                    if (dateValue === previousDate) {
                        dateCell.textContent = '';
                    } else {
                        if (previousDate !== '') row.classList.add('print-date-group-start');
                        previousDate = dateValue;
                    }
                });
            }
        });
        return holder.innerHTML;
    }

    window.KatungganPlainPrint = function (opts) {
        opts = opts || {};
        const title = opts.title || 'ACCOUNTING REPORT';
        const documentTitle = opts.documentTitle || '';
        const subtitle = opts.subtitle || '';
        const period = opts.period || 'All dates';
        const generatedDate = new Date();
        const generatedAt = opts.generatedAt || window.KatungganSettings.formatDate(generatedDate.toISOString(), true);
        const orientation = opts.orientation === 'portrait' ? 'portrait' : 'landscape';
        const notice = opts.notice || '';
        const metaItems = opts.meta || opts.summaryItems || [];
        const tableHtml = normalizePrintTables(opts.tableHtml || '');
        const showSystem = opts.showSystem === true;
        const showGenerated = opts.showGenerated === true;
        const showPrintTimestamp = opts.showPrintTimestamp !== false;
        const showSignatureFooter = opts.showSignatureFooter !== false;
        const centerHeadings = opts.centerHeadings === true;
        const centerHeader = opts.centerHeader === true;
        const reportClass = opts.reportClass === 'daily-collection-register' ? ' daily-collection-register' : '';
        const businessDetails = [window.KatungganSettings?.businessAddress, window.KatungganSettings?.businessContact, window.KatungganSettings?.businessEmail].filter(Boolean).map(escapeHtml).join(' · ');

        let metaHtml = `<div>Reporting Period: <strong>${escapeHtml(period)}</strong></div>`;
        if (showGenerated) metaHtml += `<div>Generated: <strong>${escapeHtml(generatedAt)}</strong></div>`;
        if (showSystem) {
            metaHtml += `<div>System: <strong>${escapeHtml(window.KatungganSettings?.systemName || '')}</strong></div>`;
        }

        if (Array.isArray(metaItems)) {
            metaItems.forEach(function (m) {
                if (m && m.label && m.value && !/^(reporting )?period$/i.test(String(m.label).trim())) {
                    metaHtml += `<div>${escapeHtml(m.label)}: <strong>${escapeHtml(m.value)}</strong></div>`;
                }
            });
        }

        const noticeHtml = notice ? `
            <div class="print-notice">
                ${notice}
            </div>
        ` : '';

        const fullHtml = `<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>${escapeHtml(documentTitle)}</title>
<style>
    @page {
        size: ${orientation === 'portrait' ? 'A4 portrait' : 'A4 landscape'};
        margin: 10mm;
    }
    *, *::before, *::after {
        box-sizing: border-box;
        margin: 0;
        padding: 0;
    }
    html, body {
        background: #ffffff !important;
        color: #000000 !important;
        font-family: Arial, "Helvetica Neue", Helvetica, sans-serif !important;
        font-size: 9.5pt;
        line-height: 1.35;
    }
    .print-header {
        border-bottom: 2px solid #000000;
        padding-bottom: 6px;
        margin-bottom: 8px;
    }
    body.center-headings .print-header,
    body.center-headings .print-meta-grid,
    .daily-register-print-section-heading {
        text-align: center;
    }
    .print-resort {
        font-size: 13.5pt;
        font-weight: 800;
        letter-spacing: 0.5px;
        text-transform: uppercase;
        color: #000000;
    }
    .print-title {
        font-size: 11pt;
        font-weight: 700;
        text-transform: uppercase;
        margin-top: 2px;
        color: #000000;
    }
    .print-subtitle {
        font-size: 8.5pt;
        color: #333333;
        margin-top: 1px;
    }
    .print-meta-grid {
        display: flex;
        flex-wrap: wrap;
        gap: 6px 18px;
        font-size: 8.5pt;
        color: #000000;
        margin-top: 6px;
        border-top: 1px solid #cccccc;
        padding-top: 4px;
    }
    .print-notice {
        border: 1px solid #000000;
        padding: 5px 8px;
        margin-bottom: 8px;
        font-size: 8.5pt;
        background: #ffffff;
        color: #000000;
    }
    table {
        width: 100% !important;
        border-collapse: collapse !important;
        margin: 0 !important;
        font-size: 9pt;
        color: #000000 !important;
        table-layout: auto;
    }
    thead {
        display: table-header-group;
    }
    tr {
        page-break-inside: avoid;
        break-inside: avoid;
    }
    th {
        border: 1px solid #000000 !important;
        background: #f2f2f2 !important;
        color: #000000 !important;
        font-weight: 700 !important;
        font-size: 8.5pt !important;
        padding: 5px 6px !important;
        text-align: left !important;
        text-transform: uppercase !important;
    }
    td {
        border: 1px solid #777777 !important;
        background: #ffffff !important;
        color: #000000 !important;
        padding: 4px 6px !important;
        vertical-align: middle !important;
        word-break: break-word !important;
        font-size: 8.5pt !important;
    }
    th.numeric, td.numeric {
        text-align: right !important;
        white-space: nowrap !important;
        font-variant-numeric: tabular-nums !important;
    }
    .text-center {
        text-align: center !important;
    }
    .section-row td, .excel-section-row td {
        background: #f2f2f2 !important;
        font-weight: 700 !important;
        border-top: 1.5px solid #000000 !important;
        border-bottom: 1px solid #000000 !important;
        text-transform: uppercase !important;
        font-size: 9pt !important;
    }
    .subsection-row td, .excel-subsection-row td {
        background: #fafafa !important;
        font-weight: 700 !important;
        padding-left: 14pt !important;
        font-size: 8.5pt !important;
        border-top: 1px solid #cccccc !important;
        border-bottom: 1px solid #cccccc !important;
    }
    .subtotal-row td, .excel-subtotal-row td {
        font-weight: 700 !important;
        background: #f9f9f9 !important;
        border-top: 1px solid #000000 !important;
        border-bottom: 1px solid #000000 !important;
    }
    .total-row td, .excel-total-row td, tfoot td {
        font-weight: 800 !important;
        background: #f2f2f2 !important;
        border-top: 1.5px solid #000000 !important;
        border-bottom: 3.5px double #000000 !important;
    }
    .grand-total-row td, .excel-grand-total-row td {
        font-weight: 800 !important;
        background: #e6e6e6 !important;
        border-top: 2px solid #000000 !important;
        border-bottom: 4px double #000000 !important;
        font-size: 9.5pt !important;
    }
    .excel-combined-total-row td {
        font-weight: 800 !important;
        background: #ececec !important;
        border-top: 2px solid #000000 !important;
        border-bottom: 2px solid #000000 !important;
        font-size: 9pt !important;
    }
    .spacer-row td, .excel-spacer-row td {
        border: none !important;
        height: 5px !important;
        padding: 0 !important;
        background: #ffffff !important;
    }
    .remark, .excel-remark {
        font-size: 7.5pt !important;
        font-style: italic !important;
        color: #333333 !important;
        display: block !important;
    }
    .action-column, th.action-column, td.action-column {
        display: none !important;
    }
    body.portrait table.report-print-table {
        table-layout: fixed !important;
        font-size: 7pt !important;
    }
    body.portrait table.report-print-table th,
    body.portrait table.report-print-table td {
        padding: 3px 3px !important;
        font-size: 7pt !important;
        overflow-wrap: anywhere !important;
    }
    body.portrait table.report-print-table th.numeric,
    body.portrait table.report-print-table td.numeric {
        white-space: nowrap !important;
        font-size: 6.8pt !important;
    }
    table.collections-revenue-report-print td:nth-child(3) {
        overflow-wrap: anywhere !important;
        word-break: normal !important;
        white-space: normal !important;
    }
    table.collections-revenue-report-print th:nth-child(1) { width: 10% !important; }
    table.collections-revenue-report-print th:nth-child(2) { width: 12% !important; }
    table.collections-revenue-report-print th:nth-child(3) { width: 29% !important; }
    table.collections-revenue-report-print th:nth-child(4),
    table.collections-revenue-report-print th:nth-child(5) { width: 9% !important; }
    table.collections-revenue-report-print th:nth-child(6),
    table.collections-revenue-report-print th:nth-child(7) { width: 10% !important; }
    table.collections-revenue-report-print th:nth-child(8) { width: 11% !important; }
    table.collections-revenue-report-print .report-description-item {
        display: block !important;
        max-width: 100% !important;
        margin: 0 0 2px !important;
        white-space: normal !important;
        overflow-wrap: anywhere !important;
        word-break: normal !important;
    }
    body.portrait .print-meta-grid {
        font-size: 7.5pt;
    }
    table.daily-register-print-summary {
        width: 36% !important;
        margin: 0 0 0 auto !important;
        table-layout: fixed !important;
        font-size: 7pt !important;
    }
    table.daily-register-print-summary th,
    table.daily-register-print-summary td {
        padding: 2px 3px !important;
        font-size: 7pt !important;
        line-height: 1.05 !important;
        height: auto !important;
        vertical-align: top !important;
    }
    table.daily-register-print-summary th {
        background: #ffffff !important;
        color: #111827 !important;
        text-transform: none !important;
        text-align: center !important;
    }
    table.daily-register-print-summary th.numeric { text-align: center !important; }
    table.daily-register-print-summary th:first-child,
    table.daily-register-print-summary td:first-child { width: 68% !important; }
    table.daily-register-print-summary th:last-child,
    table.daily-register-print-summary td:last-child { width: 32% !important; }
    .daily-register-print-section-heading {
        font-size: 7.5pt;
        font-weight: 400;
        margin: 7px 0 3px;
        color: #111111;
    }
    body.daily-collection-register {
        color: #182536 !important;
        font-size: 7pt;
        line-height: 1.2;
    }
    body.daily-collection-register .print-header {
        padding: 4px 7px 3px;
        margin-bottom: 3px;
        border: 0;
        border-radius: 0;
        background: #ffffff !important;
        color: #111111 !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    body.daily-collection-register .print-resort,
    body.daily-collection-register .print-title {
        color: #111111 !important;
        font-weight: 400 !important;
    }
    body.daily-collection-register .print-resort {
        font-size: 7.5pt;
        letter-spacing: 0;
    }
    body.daily-collection-register .print-title {
        font-size: 9pt;
        margin-top: 1px;
    }
    body.daily-collection-register .print-meta-grid {
        display: block;
        width: max-content;
        max-width: 100%;
        margin: 2px auto 0;
        padding: 2px 5px;
        border: 1px solid #bfc4ca;
        border-radius: 0;
        background: #f3f4f6 !important;
        color: #111111 !important;
        font-size: 7pt;
        font-weight: 400;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    body.daily-collection-register .print-meta-grid strong {
        color: #111111 !important;
        font-weight: 400 !important;
    }
    body.daily-collection-register .daily-register-print-section-heading {
        margin-top: 3px;
        padding-bottom: 1px;
        border-bottom: 1px solid #9ca3af;
        color: #111111;
    }
    body.daily-collection-register .daily-register-summary-heading {
        width: 36%;
        margin-left: auto;
        text-align: right;
    }
    table.daily-register-print-table {
        table-layout: fixed !important;
        font-size: 6.5pt !important;
    }
    table.daily-register-print-table th,
    table.daily-register-print-table td {
        padding: 2px 2px !important;
        font-size: 6.5pt !important;
        line-height: 1.05 !important;
        height: auto !important;
        min-height: 0 !important;
        vertical-align: top !important;
        overflow-wrap: anywhere !important;
    }
    table.daily-register-print-table tbody tr {
        height: auto !important;
        min-height: 0 !important;
    }
    table.daily-register-print-table th {
        background: #ffffff !important;
        color: #111111 !important;
        text-align: center !important;
        text-transform: none !important;
        line-height: 1.15 !important;
        font-weight: 700 !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    table.daily-register-print-table tbody tr:nth-child(even) td {
        background: #f3f4f6 !important;
    }
    table.daily-register-print-table td {
        font-weight: 400 !important;
    }
    table.daily-register-print-table td:first-child,
    table.daily-register-print-table td:first-child strong {
        font-weight: 700 !important;
    }
    table.daily-register-print-table td:nth-child(5),
    table.daily-register-print-table td:nth-child(6),
    table.daily-register-print-table td:nth-child(7) {
        font-weight: 400 !important;
        background: #ffffff !important;
    }
    table.daily-register-print-table .register-status {
        display: inline-block;
        padding: 0 2px;
        border-radius: 0;
        font-size: 6pt;
        font-weight: 400;
        white-space: normal;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    table.daily-register-print-table .register-status-paid {
        color: #111111 !important;
        background: #e5e7eb !important;
        border: 1px solid #9ca3af;
    }
    table.daily-register-print-table .register-status-partial {
        color: #111111 !important;
        background: #f3f4f6 !important;
        border: 1px dashed #6b7280;
    }
    table.daily-register-print-table .register-status-unpaid {
        color: #111111 !important;
        background: #ffffff !important;
        border: 1px solid #111111;
    }
    table.daily-register-print-table th:nth-child(1) { width: 12% !important; }
    table.daily-register-print-table th:nth-child(2) { width: 25% !important; }
    table.daily-register-print-table th:nth-child(3) { width: 7% !important; }
    table.daily-register-print-table th:nth-child(4),
    table.daily-register-print-table th:nth-child(5),
    table.daily-register-print-table th:nth-child(6) { width: 13% !important; }
    table.daily-register-print-table th:nth-child(7) { width: 9% !important; }
    table.daily-register-print-table th:nth-child(8) { width: 8% !important; }
    table.daily-register-print-table th.numeric,
    table.daily-register-print-table td.numeric {
        white-space: normal !important;
        text-align: right !important;
        font-variant-numeric: tabular-nums;
    }
    table.daily-register-print-table .register-breakdown-inline {
        list-style: none !important;
        padding: 0 !important;
        margin: 0 !important;
    }
    table.daily-register-print-table .register-breakdown-inline li {
        display: flex !important;
        justify-content: space-between !important;
        align-items: flex-start !important;
        gap: 3px !important;
        border-bottom: 1px dotted #d7e0e8 !important;
        padding: 0 0 1px !important;
        margin: 0 0 2px !important;
    }
    table.daily-register-print-table .register-breakdown-inline li:last-child {
        border-bottom: 0 !important;
        margin-bottom: 0 !important;
    }
    table.daily-register-print-table .register-breakdown-inline li > span {
        min-width: 0;
        text-align: left;
    }
    table.daily-register-print-table .register-breakdown-inline li > strong {
        flex: 0 0 auto;
        text-align: right;
        white-space: nowrap;
        font-weight: 400 !important;
    }
    table.daily-register-print-summary tbody tr.daily-register-summary-key td {
        background: #e5e7eb !important;
        font-weight: 400 !important;
        color: #111111 !important;
    }
    table.daily-register-print-summary tbody tr:last-child td {
        border-top: 1.5px solid #111111 !important;
    }
    table.daily-register-print-summary tbody tr.daily-register-summary-key:last-child td {
        background: #d1d5db !important;
        color: #111111 !important;
    }
    #plainPrintTheme {
        font-size: 7.5pt !important;
        line-height: 1.15 !important;
    }
    #plainPrintTheme .print-header {
        margin: 0 0 4px !important;
        padding: 0 0 3px !important;
        border: 0 !important;
        border-bottom: 1px solid #666666 !important;
        border-radius: 0 !important;
        background: #ffffff !important;
        text-align: center !important;
    }
    #plainPrintTheme .print-resort {
        color: #111111 !important;
        font-size: 9pt !important;
        font-weight: 400 !important;
        letter-spacing: 0 !important;
    }
    #plainPrintTheme .print-title {
        color: #111111 !important;
        font-size: 9pt !important;
        font-weight: 400 !important;
        margin-top: 1px !important;
    }
    #plainPrintTheme .print-subtitle {
        color: #111111 !important;
        font-size: 7pt !important;
        margin-top: 1px !important;
    }
    #plainPrintTheme .print-meta-grid {
        display: flex !important;
        justify-content: center !important;
        gap: 2px 10px !important;
        margin-top: 3px !important;
        padding: 2px 4px !important;
        border: 1px solid #d0d0d0 !important;
        background: #f7f7f7 !important;
        color: #111111 !important;
        font-size: 7pt !important;
        font-weight: 400 !important;
        line-height: 1.1 !important;
    }
    #plainPrintTheme .print-meta-grid strong {
        color: #111111 !important;
        font-weight: 400 !important;
    }
    #plainPrintTheme .print-notice {
        margin: 0 0 4px !important;
        padding: 2px 4px !important;
        font-size: 7pt !important;
    }
    #plainPrintTheme table {
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        border-collapse: collapse !important;
        table-layout: auto !important;
        font-size: 7pt !important;
        line-height: 1.1 !important;
    }
    #plainPrintTheme table th,
    #plainPrintTheme table td {
        height: auto !important;
        min-height: 0 !important;
        padding: 2px 3px !important;
        border: 1px solid #b8b8b8 !important;
        color: #111111 !important;
        font-size: 7pt !important;
        line-height: 1.1 !important;
        vertical-align: top !important;
        overflow-wrap: anywhere !important;
        background: #ffffff !important;
    }
    #plainPrintTheme table th {
        text-align: center !important;
        font-weight: 700 !important;
        white-space: normal !important;
        border-bottom: 1px solid #444444 !important;
        text-transform: none !important;
    }
    #plainPrintTheme table tbody tr:nth-child(even) td {
        background: #f7f7f7 !important;
    }
    #plainPrintTheme table td {
        text-align: left !important;
        font-weight: 400 !important;
    }
    #plainPrintTheme table th.numeric,
    #plainPrintTheme table td.numeric {
        text-align: right !important;
        white-space: nowrap !important;
        font-variant-numeric: tabular-nums !important;
    }
    #plainPrintTheme table tfoot td,
    #plainPrintTheme table tr.total-row td,
    #plainPrintTheme table tr.excel-total-row td,
    #plainPrintTheme table tr.subtotal-row td,
    #plainPrintTheme table tr.grand-total-row td,
    #plainPrintTheme table tr.excel-grand-total-row td,
    #plainPrintTheme table tr.excel-combined-total-row td {
        background: #eeeeee !important;
        font-weight: 700 !important;
        border-top: 1px solid #444444 !important;
    }
    #plainPrintTheme table td strong,
    #plainPrintTheme table td b {
        font-weight: 400 !important;
    }
    #plainPrintTheme table tfoot strong,
    #plainPrintTheme table tr.total-row strong,
    #plainPrintTheme table tr.excel-total-row strong,
    #plainPrintTheme table tr.subtotal-row strong,
    #plainPrintTheme table tr.grand-total-row strong,
    #plainPrintTheme table tr.excel-grand-total-row strong,
    #plainPrintTheme table tr.excel-combined-total-row strong {
        font-weight: 700 !important;
    }
    #plainPrintTheme table .status-pill,
    #plainPrintTheme table [class*="status-"],
    #plainPrintTheme table [class*="badge"],
    #plainPrintTheme table [class*="pill"],
    #plainPrintTheme table .journal-account-badge {
        display: inline !important;
        padding: 0 !important;
        margin: 0 !important;
        border: 0 !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        background: transparent !important;
        color: #111111 !important;
        font: inherit !important;
        font-weight: 400 !important;
        text-transform: none !important;
    }
    #plainPrintTheme table svg,
    #plainPrintTheme table button,
    #plainPrintTheme table .btn,
    #plainPrintTheme table .action-column {
        display: none !important;
    }
    #plainPrintTheme table thead {
        display: table-header-group !important;
    }
    #plainPrintTheme table tr {
        height: auto !important;
        page-break-inside: avoid !important;
        break-inside: avoid !important;
    }
    #plainPrintTheme.portrait table.report-print-table {
        table-layout: fixed !important;
    }
    #plainPrintTheme.portrait table.report-print-table th,
    #plainPrintTheme.portrait table.report-print-table td {
        padding: 2px 2px !important;
        font-size: 6.8pt !important;
    }
    #plainPrintTheme.portrait table.report-print-table th.numeric,
    #plainPrintTheme.portrait table.report-print-table td.numeric {
        font-size: 6.6pt !important;
    }
    #plainPrintTheme .daily-register-print-summary {
        width: 36% !important;
        margin-left: auto !important;
    }
    #plainPrintTheme .daily-register-print-summary th,
    #plainPrintTheme .daily-register-print-summary th.numeric {
        text-align: center !important;
    }
    #plainPrintTheme .daily-register-print-summary tbody tr.daily-register-summary-key td {
        background: #eeeeee !important;
    }
    #plainPrintTheme .daily-register-summary-heading {
        width: 36% !important;
        margin-left: auto !important;
        text-align: right !important;
    }
    #plainPrintTheme.portrait table.inventory-report-print-table th:nth-child(1) { width: 16% !important; }
    #plainPrintTheme.portrait table.inventory-report-print-table th:nth-child(2) { width: 34% !important; }
    #plainPrintTheme.portrait table.inventory-report-print-table th:nth-child(3) { width: 10% !important; }
    #plainPrintTheme.portrait table.inventory-report-print-table th:nth-child(4) { width: 14% !important; }
    #plainPrintTheme.portrait table.inventory-report-print-table th:nth-child(5) { width: 15% !important; }
    #plainPrintTheme.portrait table.inventory-report-print-table th:nth-child(6) { width: 11% !important; }
    #plainPrintTheme,
    #plainPrintTheme * {
        box-shadow: none !important;
        text-shadow: none !important;
    }
    #plainPrintTheme {
        background: #ffffff !important;
        color: #111827 !important;
        font-family: Arial, Inter, sans-serif !important;
        font-size: 9pt !important;
    }
    #plainPrintTheme * {
        background-color: transparent !important;
    }
    #plainPrintTheme .print-header {
        display: flex !important;
        align-items: flex-end !important;
        justify-content: space-between !important;
        gap: 20px !important;
        margin: 0 0 9px !important;
        padding: 0 0 6px !important;
        border: 0 !important;
        border-bottom: 1px solid #9ca3af !important;
        background: #ffffff !important;
    }
    #plainPrintTheme .print-header-left {
        min-width: 0;
        flex: 1 1 auto;
    }
    #plainPrintTheme .print-header-right {
        flex: 0 0 auto;
        text-align: right;
    }
    #plainPrintTheme .print-resort {
        font-size: 11pt !important;
        letter-spacing: 0.3px !important;
    }
    #plainPrintTheme .print-title {
        margin-top: 1px !important;
        font-size: 10pt !important;
    }
    #plainPrintTheme .print-subtitle {
        margin-top: 1px !important;
        font-size: 8pt !important;
    }
    #plainPrintTheme .print-meta-grid {
        display: flex !important;
        flex-direction: column !important;
        align-items: flex-end !important;
        gap: 2px !important;
        margin: 0 !important;
        padding: 0 !important;
        border: 0 !important;
        background: #ffffff !important;
        font-size: 8pt !important;
        text-align: right !important;
    }
    #plainPrintTheme .print-period,
    #plainPrintTheme .print-generated-at {
        display: block !important;
    }
    #plainPrintTheme .print-notice {
        margin: 0 0 6px !important;
        padding: 0 !important;
        border: 0 !important;
        background: #ffffff !important;
    }
    #plainPrintTheme table {
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        border-collapse: collapse !important;
        table-layout: auto !important;
        font-family: Arial, Inter, sans-serif !important;
        font-size: 9pt !important;
    }
    #plainPrintTheme thead {
        display: table-header-group !important;
    }
    #plainPrintTheme thead th {
        padding: 4px 6px !important;
        border: 0 !important;
        border-top: 1px solid #6b7280 !important;
        border-bottom: 1px solid #6b7280 !important;
        color: #111827 !important;
        font-size: 8.5pt !important;
        font-weight: 700 !important;
        text-align: left !important;
        vertical-align: bottom !important;
    }
    #plainPrintTheme tbody td,
    #plainPrintTheme tbody th {
        padding: 4px 6px !important;
        border: 0 !important;
        color: #111827 !important;
        font-size: 9pt !important;
        vertical-align: top !important;
        overflow-wrap: anywhere !important;
    }
    #plainPrintTheme .numeric {
        text-align: right !important;
        white-space: nowrap !important;
        font-variant-numeric: tabular-nums !important;
    }
    #plainPrintTheme .print-zero-value {
        color: #9ca3af !important;
    }
    #plainPrintTheme tbody tr.print-date-group-start td,
    #plainPrintTheme tbody tr.print-date-group-start th {
        border-top: 1px solid #d1d5db !important;
    }
    #plainPrintTheme tr {
        break-inside: avoid !important;
        page-break-inside: avoid !important;
    }
    #plainPrintTheme tfoot td,
    #plainPrintTheme tfoot th,
    #plainPrintTheme .excel-total-row td,
    #plainPrintTheme .excel-total-row th {
        padding: 5px 6px !important;
        border: 0 !important;
        border-top: 1px solid #6b7280 !important;
        border-bottom: 3px double #374151 !important;
        color: #111827 !important;
        font-size: 9pt !important;
        font-weight: 700 !important;
        background: #ffffff !important;
    }
    #plainPrintTheme .section-row td,
    #plainPrintTheme .subsection-row td,
    #plainPrintTheme .subtotal-row td,
    #plainPrintTheme .grand-total-row td {
        border: 0 !important;
        border-top: 1px solid #d1d5db !important;
        background: #ffffff !important;
    }
    #plainPrintTheme table tbody tr:nth-child(even) td,
    #plainPrintTheme table tr.excel-combined-total-row td,
    #plainPrintTheme .daily-register-print-summary tbody tr.daily-register-summary-key td,
    #plainPrintTheme .daily-register-print-summary tbody tr.daily-register-summary-key:last-child td,
    #plainPrintTheme .daily-register-print-table .register-status-paid,
    #plainPrintTheme .daily-register-print-table .register-status-partial,
    #plainPrintTheme .daily-register-print-table .register-status-unpaid {
        border: 0 !important;
        background: #ffffff !important;
    }
    #plainPrintTheme .print-footer {
        display: flex !important;
        justify-content: space-between !important;
        gap: 18px !important;
        margin-top: 10px !important;
        padding-top: 6px !important;
        border-top: 1px solid #d1d5db !important;
        color: #374151 !important;
        font-size: 8pt !important;
    }
    #plainPrintTheme .print-signatures {
        display: flex !important;
        gap: 24px !important;
        white-space: nowrap !important;
    }
    #plainPrintTheme.center-header .print-header {
        flex-direction: column !important;
        align-items: center !important;
        justify-content: center !important;
        gap: 2px !important;
        text-align: center !important;
    }
    #plainPrintTheme.center-header .print-header-left,
    #plainPrintTheme.center-header .print-header-right {
        width: 100% !important;
        flex: 0 0 auto !important;
        text-align: center !important;
    }
    #plainPrintTheme.center-header .print-meta-grid {
        align-items: center !important;
        text-align: center !important;
    }
    #plainPrintTheme table.expense-report-print-table {
        width: 100% !important;
        table-layout: fixed !important;
        font-size: 7.5pt !important;
    }
    #plainPrintTheme table.expense-report-print-table th,
    #plainPrintTheme table.expense-report-print-table td {
        padding: 3px 4px !important;
        font-size: 7.5pt !important;
        line-height: 1.2 !important;
        vertical-align: top !important;
        white-space: normal !important;
        overflow-wrap: anywhere !important;
        background: #ffffff !important;
    }
    #plainPrintTheme table.expense-report-print-table th:nth-child(1),
    #plainPrintTheme table.expense-report-print-table td:nth-child(1) { width: 9% !important; }
    #plainPrintTheme table.expense-report-print-table th:nth-child(2),
    #plainPrintTheme table.expense-report-print-table td:nth-child(2) { width: 17% !important; }
    #plainPrintTheme table.expense-report-print-table th:nth-child(3),
    #plainPrintTheme table.expense-report-print-table td:nth-child(3) { width: 28% !important; }
    #plainPrintTheme table.expense-report-print-table th:nth-child(4),
    #plainPrintTheme table.expense-report-print-table td:nth-child(4),
    #plainPrintTheme table.expense-report-print-table th:nth-child(5),
    #plainPrintTheme table.expense-report-print-table td:nth-child(5),
    #plainPrintTheme table.expense-report-print-table th:nth-child(6),
    #plainPrintTheme table.expense-report-print-table td:nth-child(6) { width: 8.5% !important; }
    #plainPrintTheme table.expense-report-print-table th:nth-child(7),
    #plainPrintTheme table.expense-report-print-table td:nth-child(7),
    #plainPrintTheme table.expense-report-print-table th:nth-child(8),
    #plainPrintTheme table.expense-report-print-table td:nth-child(8) { width: 10% !important; }
    #plainPrintTheme table.expense-report-print-table th.numeric,
    #plainPrintTheme table.expense-report-print-table td.numeric {
        text-align: right !important;
        white-space: nowrap !important;
        font-variant-numeric: tabular-nums !important;
    }
</style>
</head>
<body id="plainPrintTheme" class="accounting-report ${orientation}${centerHeadings ? ' center-headings' : ''}${centerHeader ? ' center-header' : ''}${reportClass}">
    <div class="print-header">
        <div class="print-header-left">
            <div class="print-resort">${escapeHtml(window.KatungganSettings?.businessName || '')}</div>
            ${businessDetails ? `<div class="print-business-details">${businessDetails}</div>` : ''}
            <div class="print-title">${escapeHtml(title)}</div>
            ${subtitle ? `<div class="print-subtitle">${escapeHtml(subtitle)}</div>` : ''}
        </div>
        <div class="print-header-right">
            <div class="print-meta-grid">
                ${metaHtml}
                ${showPrintTimestamp ? `<div class="print-generated-at">Printed on: <strong>${escapeHtml(generatedAt)}</strong></div>` : ''}
            </div>
        </div>
    </div>
    ${noticeHtml}
    ${tableHtml}
    ${showSignatureFooter ? `<div class="print-footer"><span>Printed on ${escapeHtml(generatedAt)}</span><div class="print-signatures"><span>Prepared by: __________________</span><span>Verified by: __________________</span></div></div>` : ''}
</body>
</html>`;

        let iframe = document.getElementById('plainReportPrintFrame');
        if (!iframe) {
            iframe = document.createElement('iframe');
            iframe.id = 'plainReportPrintFrame';
            iframe.style.position = 'fixed';
            iframe.style.right = '0';
            iframe.style.bottom = '0';
            iframe.style.width = '0';
            iframe.style.height = '0';
            iframe.style.border = '0';
            iframe.style.visibility = 'hidden';
            document.body.appendChild(iframe);
        }

        const doc = iframe.contentWindow.document;
        doc.open();
        doc.write(fullHtml);
        doc.close();

        setTimeout(function () {
            iframe.contentWindow.focus();
            iframe.contentWindow.print();
        }, 200);
    };
})(window);
