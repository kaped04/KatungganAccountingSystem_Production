<?php
declare(strict_types=1);

/**
 * Central application preferences stored in app_security_settings for existing
 * installations. Only the allowlisted presentation/runtime settings are read.
 */
function app_general_setting_keys(): array
{
    return [
        'system_name', 'business_name', 'business_address', 'business_contact',
        'business_email', 'currency_code', 'currency_symbol', 'date_format',
        'time_zone', 'default_landing_page',
    ];
}

/**
 * Escape a value for visible HTML text and use one placeholder for absent values.
 * Numeric zero and non-empty Unicode text are preserved as supplied.
 */
function app_display_value(mixed $value): string
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return "\u{2014}";
    }
    if (is_bool($value)) {
        $value = $value ? '1' : '0';
    }
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function app_general_settings(PDO $pdo, bool $refresh = false): array
{
    static $cache = [];
    $cacheKey = spl_object_id($pdo);
    if ($refresh) unset($cache[$cacheKey]);
    if (isset($cache[$cacheKey])) return $cache[$cacheKey];

    $settings = [];
    try {
        $keys = app_general_setting_keys();
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $statement = $pdo->prepare("SELECT setting_key, setting_value FROM app_security_settings WHERE setting_key IN ({$placeholders})");
        $statement->execute($keys);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings[(string)$row['setting_key']] = (string)$row['setting_value'];
        }
    } catch (Throwable $error) {
        error_log('Unable to read General Settings: ' . $error->getMessage());
    }
    return $cache[$cacheKey] = $settings;
}

function app_general_setting(PDO $pdo, string $key, string $missingValue = ''): string
{
    if (!in_array($key, app_general_setting_keys(), true)) return $missingValue;
    return app_general_settings($pdo)[$key] ?? $missingValue;
}

function app_currency_symbols(): array
{
    return [
        'PHP' => '₱', 'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥',
        'SGD' => 'S$', 'AUD' => 'A$', 'CAD' => 'C$', 'NZD' => 'NZ$', 'IDR' => 'Rp',
        'THB' => '฿', 'MYR' => 'RM', 'VND' => '₫', 'KRW' => '₩', 'CNY' => '¥',
    ];
}

function app_currency_symbol(?PDO $pdo = null): string
{
    $pdo ??= $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO) return '';
    $settings = app_general_settings($pdo);
    $code = strtoupper(trim((string)($settings['currency_code'] ?? '')));
    $symbol = trim((string)($settings['currency_symbol'] ?? ''));
    $knownSymbol = app_currency_symbols()[$code] ?? '';
    return $knownSymbol !== '' ? $knownSymbol : $symbol;
}

function app_money(float|int|string|null $amount, ?PDO $pdo = null, int $decimals = 2): string
{
    if ($amount === null || (is_string($amount) && trim($amount) === '')) return app_display_value(null);
    $pdo ??= $GLOBALS['pdo'] ?? null;
    $number = number_format((float)$amount, max(0, min(6, $decimals)));
    $symbol = app_currency_symbol($pdo);
    return $symbol === '' ? $number : $symbol . $number;
}

function app_compact_money(float|int|string $amount, ?PDO $pdo = null): string
{
    $value = (float)$amount;
    $absolute = abs($value);
    $scale = 1.0;
    $suffix = '';
    if ($absolute >= 1000000000) { $scale = 1000000000; $suffix = 'b'; }
    elseif ($absolute >= 1000000) { $scale = 1000000; $suffix = 'm'; }
    elseif ($absolute >= 1000) { $scale = 1000; $suffix = 'k'; }
    $scaled = $value / $scale;
    $decimals = $suffix === '' ? ($scaled === round($scaled) ? 0 : 2) : (abs($scaled - round($scaled)) < 0.00001 ? 0 : 1);
    $symbol = app_currency_symbol($pdo);
    return $symbol . number_format($scaled, $decimals) . $suffix;
}

function app_date_format(?PDO $pdo = null): string
{
    $pdo ??= $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO) return 'Y-m-d';
    $format = app_general_setting($pdo, 'date_format');
    return in_array($format, ['m-d-Y', 'd-m-Y', 'Y-m-d', 'm/d/Y', 'd/m/Y'], true) ? $format : 'Y-m-d';
}

function app_format_date(string|null $value, ?PDO $pdo = null, bool $includeTime = false): string
{
    if ($value === null || trim($value) === '') return app_display_value(null);
    try {
        $date = new DateTimeImmutable($value, app_time_zone($pdo));
    } catch (Throwable) {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
    $format = app_date_format($pdo);
    return $date->format($includeTime ? $format . ' h:i A' : $format);
}

function app_time_zone(?PDO $pdo = null): DateTimeZone
{
    $pdo ??= $GLOBALS['pdo'] ?? null;
    $name = $pdo instanceof PDO ? app_general_setting($pdo, 'time_zone') : '';
    if ($name === '') return new DateTimeZone('UTC');
    try {
        return new DateTimeZone($name);
    } catch (Throwable) {
        return new DateTimeZone('UTC');
    }
}

function app_apply_time_zone(PDO $pdo): void
{
    $zone = app_time_zone($pdo);
    date_default_timezone_set($zone->getName());
    $offsetSeconds = $zone->getOffset(new DateTimeImmutable('now', $zone));
    $sign = $offsetSeconds < 0 ? '-' : '+';
    $absoluteOffset = abs($offsetSeconds);
    $offset = sprintf('%s%02d:%02d', $sign, intdiv($absoluteOffset, 3600), intdiv($absoluteOffset % 3600, 60));
    try {
        $pdo->exec('SET time_zone = ' . $pdo->quote($offset));
    } catch (Throwable $error) {
        error_log('Unable to align database session time zone: ' . $error->getMessage());
    }
}

function app_landing_destinations(): array
{
    return [
        'index.php' => ['Dashboard', 'view'],
        'collections.php' => ['Collections & Revenue', 'view'],
        'purchases.php' => ['Purchase & Payables', 'view'],
        'inventory.php' => ['Inventory', 'view'],
        'expenses.php' => ['Expenses', 'view'],
        'general_ledger.php' => ['General Ledger', 'view'],
        'general_ledger.php?tab=chart-of-accounts' => ['Chart of Accounts', 'view'],
        'general_ledger.php?tab=financial-reports' => ['Financial Reports', 'view'],
        'settings.php' => ['Settings', 'view'],
    ];
}

function app_update_general_settings(PDO $pdo, array $submitted): array
{
    $required = ['system_name', 'business_name', 'business_address', 'business_contact', 'business_email', 'currency_code', 'date_format', 'time_zone', 'default_landing_page'];
    $values = [];
    foreach ($required as $key) $values[$key] = trim((string)($submitted[$key] ?? ''));
    foreach (['system_name' => 120, 'business_name' => 150, 'business_address' => 200, 'business_contact' => 80, 'business_email' => 150] as $key => $maxLength) {
        if ($key === 'system_name' || $key === 'business_name') {
            if ($values[$key] === '') throw new RuntimeException(ucfirst(str_replace('_', ' ', $key)) . ' is required.');
        }
        if (mb_strlen($values[$key]) > $maxLength) throw new RuntimeException(ucfirst(str_replace('_', ' ', $key)) . " cannot exceed {$maxLength} characters.");
    }
    if ($values['business_email'] !== '' && !filter_var($values['business_email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid business email address.');
    }
    $symbols = app_currency_symbols();
    $values['currency_code'] = strtoupper($values['currency_code']);
    if (!isset($symbols[$values['currency_code']])) throw new RuntimeException('Select a supported currency.');
    $values['currency_symbol'] = $symbols[$values['currency_code']];
    if (!in_array($values['date_format'], ['m-d-Y', 'd-m-Y', 'Y-m-d', 'm/d/Y', 'd/m/Y'], true)) {
        throw new RuntimeException('Select a supported date format.');
    }
    if (!in_array($values['time_zone'], DateTimeZone::listIdentifiers(), true)) {
        throw new RuntimeException('Select a valid time zone.');
    }
    if (!array_key_exists($values['default_landing_page'], app_landing_destinations())) {
        throw new RuntimeException('Select a registered default landing page.');
    }

    $statement = $pdo->prepare('INSERT INTO app_security_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    foreach ($values as $key => $value) $statement->execute([$key, $value]);
    app_general_settings($pdo, true);
    app_apply_time_zone($pdo);
    return $values;
}

function app_brand_value(?PDO $pdo, string $key): string
{
    $pdo ??= $GLOBALS['pdo'] ?? null;
    return $pdo instanceof PDO ? app_general_setting($pdo, $key) : '';
}

function app_page_title(PDO $pdo, string $pageTitle): string
{
    $systemName = app_general_setting($pdo, 'system_name');
    $value = trim($pageTitle) . ' | ' . ($systemName !== '' ? $systemName : 'General Settings Required');
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function app_business_contact_line(PDO $pdo): string
{
    $settings = app_general_settings($pdo);
    $values = array_filter([
        trim((string)($settings['business_contact'] ?? '')),
    ], static fn(string $value): bool => $value !== '');
    return implode(' · ', array_map(static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8'), $values));
}
