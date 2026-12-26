/**
 * Katunggan Accounting Management System - Plain Excel-Style Report Printing Engine
 * Generates an isolated, 100% black-and-white spreadsheet document for browser native print preview.
 * Allows users to choose any printer or "Save as PDF" via native browser dialog.
 */
(function (window) {
    'use strict';

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    window.KatungganPlainPrint = function (opts) {
        opts = opts || {};
        const title = opts.title || 'ACCOUNTING REPORT';
        const subtitle = opts.subtitle || '';
        const period = opts.period || 'All dates';
        const generatedDate = new Date();
        const padDatePart = function (value) { return String(value).padStart(2, '0'); };
        const generatedAt = opts.generatedAt || (
            padDatePart(generatedDate.getMonth() + 1) + '-' + padDatePart(generatedDate.getDate()) + '-' + generatedDate.getFullYear() + ', ' +
            generatedDate.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' })
        );
        const orientation = opts.orientation === 'portrait' ? 'portrait' : 'landscape';
        const notice = opts.notice || '';
        const metaItems = opts.meta || [];
        const tableHtml = opts.tableHtml || '';
        const showSystem = opts.showSystem !== false;
        const showGenerated = opts.showGenerated !== false;

        let metaHtml = `<div>Reporting Period: <strong>${escapeHtml(period)}</strong></div>`;
        if (showGenerated) metaHtml += `<div>Generated: <strong>${escapeHtml(generatedAt)}</strong></div>`;
        if (showSystem) {
            metaHtml += '<div>System: <strong>Katunggan Accounting Management System</strong></div>';
        }

        if (Array.isArray(metaItems)) {
            metaItems.forEach(function (m) {
                if (m && m.label && m.value) {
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
<title></title>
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
        overflow-wrap: normal !important;
        word-break: normal !important;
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
        display: inline-block !important;
        max-width: 100% !important;
        margin-right: 3px !important;
        white-space: nowrap !important;
        word-break: keep-all !important;
    }
    body.portrait .print-meta-grid {
        font-size: 7.5pt;
    }
</style>
</head>
<body class="${orientation}">
    <div class="print-header">
        <div class="print-resort">KATUNGGAN COVE RESORT</div>
        <div class="print-title">${escapeHtml(title)}</div>
        ${subtitle ? `<div class="print-subtitle">${escapeHtml(subtitle)}</div>` : ''}
        <div class="print-meta-grid">
            ${metaHtml}
        </div>
    </div>
    ${noticeHtml}
    ${tableHtml}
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
