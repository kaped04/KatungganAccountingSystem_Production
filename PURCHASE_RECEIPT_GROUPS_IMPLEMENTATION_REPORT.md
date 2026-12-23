# Purchase Receipt Groups Implementation Report

## Changes

- Replaced the wide Receive Items table with compact, responsive receipt groups. Each group records an actual supplier/store, invoice number and optional date/scan, receipt date and time, and remarks. The first group is prefilled with the PO's original supplier; the PO supplier itself is not changed.
- Reworked each group's item selector as a compact five-column table: Item, Status, Qty Ordered, Qty Received, and Total Cost (₱). The selection checkbox and Select All control are horizontally aligned in the Item column; only pending, eligible PO lines are returned to this popup. Previously received lines are excluded from both the popup data and the server-side receiving validation.
- Added per-item received quantity and actual total-cost inputs, per-group totals, and an overall total. Received quantity is blank by default and supports the PO schema's three-decimal precision without a maximum quantity cap. Items are not selected by default; disabled inputs are muted, selected rows are highlighted, and each group's Receipt Details appear below its table. The browser prevents duplicate item assignment across groups; the server independently validates assignments and numeric precision.
- Kept quantity uncapped for an eligible pending line. A positive delivered quantity—including an overage—is stored as delivered, accepted, and received; that same quantity updates inventory and the PO line. A line with any prior saved receipt is no longer eligible for another receipt, even when its original ordered quantity was not reached. The entered actual total cost remains attached to that receipt line and feeds the existing cash/AP journal and supplier-invoice matching flows.
- Persisted one `stock_receipts` header per populated group and linked that group's `stock_receipt_items`, invoice scan, supplier, costs, and receipt date. Existing inventory movements, weighted costs, journal source drafts, audit history, and PO status updates continue through the existing workflows.
- Preserved the existing paid-on-receiving Cash treatment and payment reference behavior. Existing supplier-invoice matching continues to use the receipt item rows.
- Updated Purchase Order Details to show only pending PO lines in one table under the existing Received Items heading. Its columns remain Item Name, Qty Ordered, Qty Received / Qty Pending, Status, and Actual Line Total / PO Line Total; pending quantities and PO line amounts come from saved PO data. Previously received lines remain in Delivery & Receiving History, not this table. The Supplier Invoice & Payment Records section and Short-Close Remaining Quantities action were removed from this modal only; invoice, payment, and short-close workflows remain available elsewhere.
- Prevented mouse-wheel changes to Qty Ordered and made newly added PO line items scroll into view and focus the Product/Item Name field.
- Item-level receiving status shows Received when any saved quantity is positive, regardless of the ordered amount, and Pending when none is saved. The overall PO status continues to reflect the order's remaining fulfillment.
- Purchase Order Details preserves original ordered quantities and PO pricing while showing saved actual received quantities and line totals. Successful receiving redirects to a fresh PO Details fetch.
- Aligned receipt-row checkboxes and item names with a fixed checkbox column so every selection control stays level with its item label.
- The Purchase Orders list now hides orders whose saved PO lines are all physically received, even if an old PO status is stale. Orders awaiting excess approval and POs with remaining quantities stay visible; supplier invoices and outstanding payables remain available and unchanged.
- Financial Reports now combine posted General Ledger balances with clearly labeled provisional P&L amounts from unposted saved collections and expenses. Source totals are grouped through active P&L account mappings, collection detail totals are checked against their saved headers, and sources already represented by a posted journal entry are not counted twice. The screen, print status, and CSV mark these reports Preliminary while unposted sources remain; no journal or operational records are created or changed.
- Receiving groups display the newest active group first and earlier groups underneath in their original order. Earlier groups are read-only and show only their assigned items. An item assigned in one group is hidden from the other groups' available item lists; removing or deselecting it makes it available again.
- Delivery history now shows one compact five-column item table within each receipt group: Item (with unit in brackets and an item-level status badge), Qty Ordered, Qty Received, Unit Cost, and Total Cost. Quantity cells contain numbers only; the separate Unit and Receipt Group columns are removed. Supplier and invoice details remain scoped to their own group.
- Replaced direct scan links with an authenticated attachment endpoint. It supports the saved PDF/JPG/JPEG/PNG/WEBP formats, validates the stored relative path and detected MIME type, and serves scans inline without returning a server filesystem path. Direct access to the invoice storage folder is denied.

## Files changed

- `app/purchase_inventory.php`
- `public/general_ledger.php`
- `public/purchases.php`
- `public/js/purchases.js`
- `public/css/purchases.css`
- `public/receipt_attachment.php`
- `storage/invoices/.htaccess`
- `PURCHASE_RECEIPT_GROUPS_IMPLEMENTATION_REPORT.md`

## Database migration

No migration was needed. The existing schema already stores supplier, invoice number/date/scan, receipt date/time, receipt total, and remarks on `stock_receipts`, with multiple item rows in `stock_receipt_items`. No table was dropped, truncated, or recreated.

## Staging verification

All integration checks used `katunggan_accounting_staging`. It had no pre-existing PO, inventory, receipt, stock-movement, journal, invoice, or supplier-payment records. Test fixtures were created inside database transactions and rolled back; the staging tables remain empty.

- Receiving across three groups succeeded: two suppliers, the same supplier using two invoices, and multiple items in one group.
- Partial, exact-order, and over-order receipt quantities succeeded for previously unreceived eligible lines. Decimal quantities (including 1.500 and 2.250), per-item costs, group totals, and the overall total reconciled.
- Inventory movements and weighted-average/last-purchase cost fields updated as expected within the test transaction.
- Receipt lines remained available to the existing unbilled supplier-invoice matching query; supplier/invoice details and the existing Paid/Cash amount reconciled.
- Two valid uploaded scans were attached to the matching supplier/invoice receipt headers. Upload files were removed after the rollback test.
- Four temporary journal entries were checked for balance using staging's existing mappings: debit Inventory (account 1200), credit Cash on Hand (account 1000). The journal posting helper was exercised inside the rollback-only transaction.
- Validation accepted positive decimal quantities above the original ordered amount for eligible lines, preserved blank quantity as unreceived, accepted explicit zero cost, and rejected duplicate assignments and quantity precision beyond three decimals. The current workflow also rejects any line that already has a saved receipt.
- The prior over-receiving tests confirmed Pending, Partially Received PO, and Received PO states. In this follow-up, received item lines are shown as Received when quantity is positive, even below ordered; a line with no saved receipt remains Pending.
- Earlier over-receiving checks covered partial, exact, and over-ordered quantities. The prior 4.000 then 8.000 repeat-line scenario is superseded: the current server rejects the second receipt because the PO item already has a saved receipt.
- A separate decimal overage test entered 1.500 units at ₱15.75 total; the saved unit cost was ₱10.50, the stock movement retained 1.500 and ₱15.75, and the balanced journal posted ₱15.75 to Inventory and Cash. Empty quantity was rejected. All test rows rolled back; the scoped staging tables were empty afterward.
- The latest Details/history integration test received 45 of 50 units and 30 of 60 units in two supplier/invoice groups while leaving another item unreceived. Actual line totals/unit costs (₱99/₱2.20 and ₱45/₱1.50), original PO costs/quantities, distinct group links, pending status, inventory quantities, and balanced journal postings were verified. The one-row-per-receipt-item history join returned no duplicate rows.
- Four temporary scans were linked to separate staging receipt rows; JPG, PNG, WEBP, and PDF MIME/path resolution passed, and traversal paths were rejected. Test files and database rows were removed/rolled back.
- The updated JavaScript syntax check passed; the item table uses the saved `quantity_ordered` field and the receive-input wheel guard also blurs focused receiving quantity inputs. Responsive table overflow is limited to the small-screen table wrapper; the modal body scrolls between its fixed header and footer.
- `php -l` passed for all three changed PHP files; `node --check public/js/purchases.js` and `git diff --check` passed.
- The latest staging rollback test recorded 4.500 of 10 ordered for one PO item and confirmed it had a Received item status while the overall PO remained Partially Received. The actual 4.500 quantity and ₱30.00 cost appeared in one stock movement; a second pending item remained selectable and was received as 2.250 at ₱11.25 in its own receipt group. A repeat submission for the first item was rejected, and exactly one receipt and GL source were created per group. All fixture rows were rolled back; the PO, receipt, movement, and journal tables returned to zero rows.
- A separate staging query test confirmed the receivable-item count excludes a line with a saved partial receipt, includes the untouched pending line, and the receipt-history join still returns the actual saved partial quantity and cost. Its fixture also rolled back cleanly.
- A staging rollback test exercised the new report-source mappings with a ₱123.45 collection split between Food and Beverage and a ₱5.67 Electricity expense; mapped totals resolved to Revenue accounts 4000/4010 and OPEX account 6010. A separate staging rollback fixture confirmed a fully received PO is hidden while a partially received PO remains visible. Both tests rolled back and left operational tables empty.
- A read-only production data reconciliation confirmed ₱84,606.05 in saved collection revenue, ₱800.00 in COS, and ₱17,000.00 in OPEX for the inspected period. Twelve unposted source transactions mapped to P&L accounts with no detail-reconciliation or P&L-mapping issues. These totals remain Preliminary until the sources are posted to the General Ledger.
- The pending-only API data, combined PO Details filtering, five-column history output, and aligned checkbox/item cell were checked against the saved receipt aggregation and current UI code. Production data was inspected for reconciliation; no production records were changed.

## Remaining verification limits

Authenticated browser tests were not run: the page bootstrap is hard-restricted to `katunggan_accounting_production`, so invoking the page or attachment endpoint would violate the staging-only requirement. Transactional application tests used `katunggan_accounting_staging`; production was queried read-only only to reconcile the saved financial source totals. The endpoint's permission checks and inline response were reviewed in code. The receipt/invoice matching path was checked, but a separate supplier invoice/payment transaction and a real browser PDF/image render were not exercised.
