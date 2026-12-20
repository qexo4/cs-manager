<?php
// =========================================================================
// WYCENA EKWIPUNKU CS2 (Skinport) - wszystko w PLN
//
// Steam blokuje serwer Render (błąd 429), więc ekwipunki pobiera skrypt
// sync_inventories.php uruchamiany na komputerze, a strona dostaje gotową listę
// przedmiotów (receive_inventory.php) i wycenia ją cenami ze Skinportu.
// =========================================================================

const INV_SKINPORT_TTL = 3600;  // cache listy cen Skinport (sekundy)

// -------------------------------------------------------------------------
// 1. MIGRACJA: nowe kolumny w accounts
// -------------------------------------------------------------------------
function inventoryEnsureSchema(PDO $pdo): void
{
    $exists = $pdo->query(
        "SELECT 1 FROM information_schema.columns
         WHERE table_name = 'accounts' AND column_name = 'inv_skinport_pln'"
    )->fetch();

    if (!$exists) {
        $pdo->exec("ALTER TABLE accounts
            ADD COLUMN IF NOT EXISTS inv_skinport_pln NUMERIC(12,2),
            ADD COLUMN IF NOT EXISTS inv_items        INTEGER,
            ADD COLUMN IF NOT EXISTS inv_unpriced     INTEGER,
            ADD COLUMN IF NOT EXISTS inv_updated_at   TIMESTAMP,
            ADD COLUMN IF NOT EXISTS inv_error        TEXT");
    }
}

// -------------------------------------------------------------------------
// 2. Zabezpieczenie endpointów dla skryptu: token w nagłówku X-Sync-Token
//    Token = zmienna środowiskowa SYNC_TOKEN ustawiona w Render (min. 20 znaków)
// -------------------------------------------------------------------------
function inventoryRequireSyncToken(): void
{
    $expected = (string) getenv('SYNC_TOKEN');
    $given    = (string) ($_SERVER['HTTP_X_SYNC_TOKEN'] ?? '');

    if (strlen($expected) < 20 || !hash_equals($expected, $given)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Zły albo nieustawiony token (SYNC_TOKEN).']);
        exit;
    }
}

// -------------------------------------------------------------------------
// 3. HTTP (curl)
// -------------------------------------------------------------------------
function inventoryHttpGet(string $url, array $headers = [], string $encoding = ''): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_ENCODING       => $encoding,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; CS-Manager/1.0)',
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error  = curl_error($ch);
    curl_close($ch);

    return ['status' => $status, 'body' => $body === false ? '' : $body, 'error' => $error];
}

// -------------------------------------------------------------------------
// 4. Skinport: jedna lista cen całego rynku w PLN (cache w pliku)
// -------------------------------------------------------------------------
function inventorySkinportPrices(): array
{
    $cacheFile = sys_get_temp_dir() . '/skinport_pln_cache.json';

    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < INV_SKINPORT_TTL) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($cached) && $cached) {
            return $cached;
        }
    }

    // Skinport wymaga nagłówka Accept-Encoding: br
    $res = inventoryHttpGet(
        'https://api.skinport.com/v1/items?app_id=730&currency=PLN',
        ['Accept: application/json'],
        'br, gzip'
    );

    $list = json_decode($res['body'], true);
    if ($res['status'] !== 200 || !is_array($list)) {
        // jeśli mamy stary cache, użyj go zamiast wywalać błąd
        if (is_file($cacheFile)) {
            $old = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($old) && $old) {
                return $old;
            }
        }
        throw new RuntimeException('Skinport: błąd HTTP ' . $res['status'] . ' ' . $res['error']);
    }

    $prices = [];
    foreach ($list as $row) {
        if (empty($row['market_hash_name'])) {
            continue;
        }
        // min_price = najtańsza oferta; gdy brak ofert bierzemy sugerowaną cenę
        $p = $row['min_price'] ?? $row['suggested_price'] ?? $row['median_price'] ?? null;
        if ($p !== null) {
            $prices[$row['market_hash_name']] = (float) $p;
        }
    }

    file_put_contents($cacheFile, json_encode($prices));
    return $prices;
}

// -------------------------------------------------------------------------
// 5. Wycena listy przedmiotów [market_hash_name => ilość] i zapis do konta
// -------------------------------------------------------------------------
function inventoryStoreValuation(PDO $pdo, int $accountId, array $items): array
{
    $check = $pdo->prepare("SELECT 1 FROM accounts WHERE id = ?");
    $check->execute([$accountId]);
    if (!$check->fetch()) {
        throw new RuntimeException('Nie ma takiego konta.');
    }

    $prices = inventorySkinportPrices();

    $total = 0.0;
    $count = 0;
    $unpriced = 0;
    foreach ($items as $name => $qty) {
        $qty = (int) $qty;
        $count += $qty;
        if (isset($prices[$name])) {
            $total += $prices[$name] * $qty;
        } else {
            $unpriced += $qty;
        }
    }

    $upd = $pdo->prepare("UPDATE accounts SET
            inv_skinport_pln = :v, inv_items = :i, inv_unpriced = :u,
            inv_updated_at = NOW(), inv_error = NULL
        WHERE id = :id");
    $upd->execute(['v' => round($total, 2), 'i' => $count, 'u' => $unpriced, 'id' => $accountId]);

    return [
        'skinport_pln' => round($total, 2),
        'items'        => $count,
        'unpriced'     => $unpriced,
    ];
}

function inventoryStoreError(PDO $pdo, int $accountId, string $message): void
{
    $stmt = $pdo->prepare("UPDATE accounts SET inv_error = :e WHERE id = :id");
    $stmt->execute(['e' => mb_substr($message, 0, 300), 'id' => $accountId]);
}
