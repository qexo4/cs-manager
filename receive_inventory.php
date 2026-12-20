<?php
// Odbiera listę przedmiotów (albo błąd) od skryptu sync_inventories.php,
// wycenia ją cenami ze Skinportu i zapisuje w koncie. Wymaga tokenu SYNC_TOKEN.
//
// POST JSON: {"id": 12, "items": {"AK-47 | Redline (Field-Tested)": 1, ...}}
//        lub {"id": 12, "error": "tekst błędu"}

require_once 'config.php';
require_once 'inventory.php';

inventoryRequireSyncToken();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Tylko POST.']);
    exit;
}

$in = json_decode((string) file_get_contents('php://input'), true);
$id = (int) ($in['id'] ?? 0);
if (!is_array($in) || $id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Nieprawidłowe dane.']);
    exit;
}

try {
    inventoryEnsureSchema($pdo);

    if (!empty($in['error'])) {
        inventoryStoreError($pdo, $id, (string) $in['error']);
        echo json_encode(['ok' => true, 'stored' => 'error']);
        exit;
    }

    $items = [];
    foreach (($in['items'] ?? []) as $name => $qty) {
        $name = (string) $name;
        $qty = (int) $qty;
        if ($name === '' || strlen($name) > 200 || $qty <= 0 || $qty > 100000) {
            continue;
        }
        $items[$name] = $qty;
        if (count($items) > 20000) {
            break;
        }
    }

    echo json_encode(['ok' => true] + inventoryStoreValuation($pdo, $id, $items));
} catch (Throwable $e) {
    inventoryStoreError($pdo, $id, $e->getMessage());
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
