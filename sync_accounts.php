<?php
// Lista kont dla skryptu sync_inventories.php (wymaga tokenu SYNC_TOKEN).

require_once 'config.php';
require_once 'inventory.php';

inventoryRequireSyncToken();
header('Content-Type: application/json; charset=utf-8');

inventoryEnsureSchema($pdo);

$rows = $pdo->query("SELECT id, name, steam_url, inv_updated_at FROM accounts ORDER BY id")->fetchAll();
$out = [];
foreach ($rows as $r) {
    $out[] = [
        'id'             => (int) $r['id'],
        'name'           => $r['name'],
        'steam_url'      => $r['steam_url'],
        'inv_updated_at' => $r['inv_updated_at'],
    ];
}
echo json_encode(['ok' => true, 'accounts' => $out]);
