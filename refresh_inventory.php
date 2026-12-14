<?php
// Endpoint JSON: odświeża wycenę ekwipunku (Skinport) JEDNEGO konta.
// Wywołanie: refresh_inventory.php?id=123

require_once 'config.php';
require_once 'inventory.php';

header('Content-Type: application/json; charset=utf-8');
set_time_limit(60);

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Brak ID konta.']);
    exit;
}

try {
    inventoryEnsureSchema($pdo);
    echo json_encode(['ok' => true] + inventoryRefreshAccount($pdo, $id));
} catch (Throwable $e) {
    $msg = $e->getMessage();
    if (strpos($msg, 'odświeżone przed chwilą') === false) {
        inventoryStoreError($pdo, $id, $msg);
    }
    echo json_encode(['ok' => false, 'error' => $msg]);
}
