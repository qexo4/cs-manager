<?php
// =========================================================================
// WYCENA EKWIPUNKU CS2 (Skinport) - wszystko w PLN
// Lista przedmiotów: steamdataapi.com (Steam blokuje serwer Render). Ceny: Skinport.
// =========================================================================

const INV_APP_ID       = 730;   // CS2
const INV_SKINPORT_TTL = 3600;  // cache listy cen Skinport (sekundy)
const INV_MIN_INTERVAL = 600;   // min. odstęp (s) między odświeżeniami jednego konta (API i tak trzyma kopię 10 min)
const STEAMDATA_BASE   = 'https://steamdataapi.com/api/v1'; // zewnętrzne API do ekwipunków (Render jest blokowany przez Steam)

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
// 2. HTTP (curl)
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
// 3. Identyfikator konta z linku do profilu (bez pytania Steama)
//    /profiles/7656...  -> SteamID64,  /id/nazwa -> vanity name
// -------------------------------------------------------------------------
function inventoryAccountRef(string $steamUrl): ?string
{
    $steamUrl = trim($steamUrl);

    if (preg_match('~/profiles/(\d{17})~', $steamUrl, $m)) {
        return $m[1];
    }
    if (preg_match('~^\d{17}$~', $steamUrl)) {
        return $steamUrl;
    }
    if (preg_match('~/id/([A-Za-z0-9_\-]+)~', $steamUrl, $m)) {
        return $m[1];
    }
    return null;
}

// -------------------------------------------------------------------------
// 4. Ekwipunek CS2 przez steamdataapi.com -> [market_hash_name => ilość]
//    Klucz API: zmienna środowiskowa STEAMDATA_API_KEY (ustawiana w Render)
// -------------------------------------------------------------------------
function inventoryFetchItems(string $accountRef): array
{
    $key = getenv('STEAMDATA_API_KEY');
    if (!$key) {
        throw new RuntimeException('Brak klucza API: ustaw zmienną STEAMDATA_API_KEY w Render (Environment).');
    }

    $base = getenv('STEAMDATA_BASE_URL') ?: STEAMDATA_BASE;
    $url  = $base . '/inventory/' . rawurlencode($accountRef) . '?game=cs2';

    $res = null;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $res = inventoryHttpGet($url, ['Authorization: Bearer ' . $key, 'Accept: application/json']);

        // 503 rate_limited = chwilowe, API prosi o ponowienie za moment
        if ($res['status'] === 503 && $attempt < 2) {
            sleep(3);
            continue;
        }
        break;
    }

    $data = json_decode($res['body'], true);
    $apiError = is_array($data) ? (string) ($data['error'] ?? '') : '';

    switch (true) {
        case $res['status'] === 403 && $apiError === 'inventory_private':
            throw new RuntimeException('Ekwipunek jest prywatny - ustaw go jako publiczny w ustawieniach prywatności Steam.');
        case $res['status'] === 401:
            throw new RuntimeException('API odrzuciło klucz (401) - sprawdź STEAMDATA_API_KEY w Render.');
        case $res['status'] === 429:
            throw new RuntimeException('Limit zapytań API wyczerpany (429' . ($apiError ? ': ' . $apiError : '') . ') - sprawdź plan na steamdataapi.com.');
        case $res['status'] === 503:
            throw new RuntimeException('API chwilowo przeciążone (503) - spróbuj za chwilę.');
        case $res['status'] !== 200:
            throw new RuntimeException('API ekwipunku: błąd HTTP ' . $res['status'] . ($apiError ? ' (' . $apiError . ')' : '') . ' ' . $res['error']);
    }

    if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
        throw new RuntimeException('API ekwipunku: nieprawidłowa odpowiedź.');
    }

    $items = [];
    foreach ($data['items'] as $it) {
        $name = $it['marketHashName'] ?? '';
        if ($name === '') {
            continue;
        }
        $items[$name] = ($items[$name] ?? 0) + 1;
    }
    return $items;
}

// -------------------------------------------------------------------------
// 5. Skinport: jedna lista cen całego rynku w PLN (cache w pliku)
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
        'https://api.skinport.com/v1/items?app_id=' . INV_APP_ID . '&currency=PLN',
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
// 6. GŁÓWNA FUNKCJA: wycena jednego konta
// -------------------------------------------------------------------------
function inventoryRefreshAccount(PDO $pdo, int $accountId): array
{
    $stmt = $pdo->prepare("SELECT id, name, steam_url, inv_updated_at FROM accounts WHERE id = ?");
    $stmt->execute([$accountId]);
    $acc = $stmt->fetch();
    if (!$acc) {
        throw new RuntimeException('Nie ma takiego konta.');
    }
    if (empty($acc['steam_url'])) {
        throw new RuntimeException('Konto nie ma linku do profilu Steam.');
    }

    // ochrona przed spamowaniem Steama
    if (!empty($acc['inv_updated_at']) && (time() - strtotime($acc['inv_updated_at'])) < INV_MIN_INTERVAL) {
        throw new RuntimeException('Konto było odświeżone przed chwilą - poczekaj chwilę.');
    }

    $ref = inventoryAccountRef($acc['steam_url']);
    if (!$ref) {
        throw new RuntimeException('Nie udało się odczytać SteamID z linku profilu.');
    }

    $items  = inventoryFetchItems($ref);
    $prices = inventorySkinportPrices();

    $total = 0.0;
    $count = 0;
    $unpriced = 0;
    foreach ($items as $name => $qty) {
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
