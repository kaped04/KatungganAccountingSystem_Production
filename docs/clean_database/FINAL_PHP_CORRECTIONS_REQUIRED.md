# FINAL PHP CORRECTIONS REQUIRED FOR COMPATIBILITY

This document lists the actual, minimal PHP source-code corrections necessary for full compatibility between the original application logic and the approved business rules.

**Safety Notice:** In accordance with the absolute safety restrictions, **no modifications have been applied to the original PHP application files**. These corrections are documented here for implementation by the project owner or lead developer after database deployment.

---

## 1. Special Revenue Mapping: Rental Pool Bar -> Pool F&B

### A. Location
- **File:** `app/general_ledger.php`
- **Function:** `gl_post_daily_collections(PDO $pdo, int $reportId, string $businessDate, array $collections, string $postedBy)`
- **Line:** Line 323

### B. Current Behavior
In `app/general_ledger.php`, the application uses a hardcoded fallback mapping array (`$specialRemarks`) when posting collection revenues to the General Ledger:
```php
320:     $specialRemarks = [
321:         'Pool Towel' => ['Pool F&B', 'Pool Towel recorded under Pool F&B.'],
322:         'Corkage' => ['Beverage', 'Corkage recorded under Beverage.'],
323:         'Rental Pool Bar' => ['Room Service', 'Rental Pool Bar recorded under Room Service.'],
324:         'Pool + Lunch Package' => ['Entrance', 'Pool + Lunch Package recorded under Entrance.'],
325:     ];
```
When a collection transaction with remark or category `'Rental Pool Bar'` is posted to the GL, line 323 hardcodes the destination to `'Room Service'`. This contradicts the owner mandate which requires **`Rental Pool Bar -> Pool F&B`**.

### C. Smallest Required Correction
In `app/general_ledger.php`, edit line 323:

**Replace:**
```php
        'Rental Pool Bar' => ['Room Service', 'Rental Pool Bar recorded under Room Service.'],
```

**With:**
```php
        'Rental Pool Bar' => ['Pool F&B', 'Rental Pool Bar recorded under Pool F&B.'],
```

---

## 2. Summary of Other Potential Conflict Areas (Verified Clean / No Code Edits Required)

1. **`stock_movements.movement_type`:**
   - *Status:* **NO CODE EDIT REQUIRED.**
   - *Resolution:* The corrected schema defines `stock_movements.movement_type` as `VARCHAR(50) NOT NULL`. All 11 runtime movement types (`'Stock In'`, `'Stock Out'`, `'purchase_received'`, `'stock_out'`, `'Opening Stock'`, `'Positive Adjustment'`, `'Negative Adjustment'`, `'Correction: Stock In'`, `'Correction: Stock Out'`, `'Purchase Receipt'`, `'Reversal'`) are natively accepted without MariaDB truncation errors.

2. **`guest_deposits.refund_exception_category`:**
   - *Status:* **NO CODE EDIT REQUIRED.**
   - *Resolution:* The corrected schema ENUM explicitly includes all 5 whitelist categories enforced by `public/collections.php:580-586` (`'Severe Weather / Resort Closure'`, `'Medical Emergency'`, `'Government Travel Ban / Natural Calamity'`, `'Resort Operational Disruption'`, `'Authorized Management Discretion'`), preventing exception request rejections.

3. **Multi-Cashier Shift Reports (`daily_sales_reports`):**
   - *Status:* **NO CODE EDIT REQUIRED.**
   - *Resolution:* The composite index on `(business_date, shift)` is non-unique (`KEY idx_business_date_shift`), allowing multiple cashiers to operate independent cash drawers on the same shift without database collision.

4. **Global Receipt Control Numbers (`collections.control_number`):**
   - *Status:* **NO CODE EDIT REQUIRED.**
   - *Resolution:* The corrected schema includes `UNIQUE KEY uq_collections_control_number (control_number)`, guaranteeing that cancelled or submitted receipt control numbers cannot be duplicated across any outlet or date.

5. **Physical Receiving & Optional PO Quantities:**
   - *Status:* **NO CODE EDIT REQUIRED.**
   - *Resolution:* `purchase_order_items.quantity_ordered` is nullable (`DEFAULT NULL`), and `stock_receipt_items.quantity_accepted` accepts any delivered physical quantity ($Q_{\text{received}} > \text{or} < Q_{\text{ordered}}$) as required by warehouse operations.