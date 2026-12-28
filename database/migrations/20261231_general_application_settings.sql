-- Persist the General Settings values that drive application presentation.
-- Existing organization_name is copied once so the saved business name is kept.
INSERT IGNORE INTO app_security_settings (setting_key, setting_value)
SELECT 'business_name', setting_value
FROM app_security_settings
WHERE setting_key = 'organization_name';

INSERT IGNORE INTO app_security_settings (setting_key, setting_value)
SELECT 'currency_code', setting_value
FROM app_security_settings
WHERE setting_key = 'currency_symbol'
  AND setting_value IN ('PHP','USD','EUR','GBP','JPY','SGD','AUD','CAD','NZD','IDR','THB','MYR','VND','KRW','CNY');

INSERT IGNORE INTO app_security_settings (setting_key, setting_value) VALUES
('system_name', 'Katunggan Accounting Management System'),
('business_name', 'Katunggan Beach Resort'),
('business_address', ''),
('business_contact', ''),
('business_email', ''),
('currency_code', 'PHP'),
('currency_symbol', '₱'),
('date_format', 'm-d-Y'),
('time_zone', 'Asia/Manila'),
('default_landing_page', 'index.php');

UPDATE app_security_settings
SET setting_value = CASE setting_value
    WHEN 'PHP' THEN '₱' WHEN 'USD' THEN '$' WHEN 'EUR' THEN '€' WHEN 'GBP' THEN '£'
    WHEN 'JPY' THEN '¥' WHEN 'SGD' THEN 'S$' WHEN 'AUD' THEN 'A$' WHEN 'CAD' THEN 'C$'
    WHEN 'NZD' THEN 'NZ$' WHEN 'IDR' THEN 'Rp' WHEN 'THB' THEN '฿' WHEN 'MYR' THEN 'RM'
    WHEN 'VND' THEN '₫' WHEN 'KRW' THEN '₩' WHEN 'CNY' THEN '¥' ELSE setting_value END
WHERE setting_key = 'currency_symbol'
  AND setting_value IN ('PHP','USD','EUR','GBP','JPY','SGD','AUD','CAD','NZD','IDR','THB','MYR','VND','KRW','CNY');

DELETE FROM app_security_settings WHERE setting_key = 'organization_name';
