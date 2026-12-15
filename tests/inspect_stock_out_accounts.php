<?php
require_once __DIR__ . '/../app/database.php';

$st = $pdo->query("DESCRIBE inventory_items");
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
    echo "{$c['Field']} ({$c['Type']})\n";
}
