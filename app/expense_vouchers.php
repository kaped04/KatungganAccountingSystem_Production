<?php

declare(strict_types=1);

function ex_unique_voucher_reference(PDO $pdo, string $prefix, array $reserved = []): string
{
    $date = date('Ymd');
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $candidate = sprintf('%s-%s-%04d', $prefix, $date, random_int(1, 9999));
        if (isset($reserved[$candidate])) continue;
        $check = $pdo->prepare('SELECT 1 FROM expenses WHERE reference_number=? LIMIT 1');
        $check->execute([$candidate]);
        if ($check->fetchColumn() === false) return $candidate;
    }
    throw new RuntimeException('Unable to generate a unique voucher reference. Please try again.');
}
