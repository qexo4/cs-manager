<?php
// =========================================================================
// SYNC EKWIPUNKÓW CS2 -> cs-manager      (uruchamiaj na SWOIM komputerze)
//
// Pobiera ekwipunki kont ze Steama z Twojego domowego IP (Render jest blokowany)
// i wysyła listę przedmiotów na stronę, która liczy wartość ze Skinportu.
//
// Uruchomienie (XAMPP):
//   C:\xampp\php\php.exe sync_inventories.php              <- wszystkie konta
//   C:\xampp\php\php.exe sync_inventories.php herecomes    <- konta z "herecomes" w nazwie
//   C:\xampp\php\php.exe sync_inventories.php --force      <- ignoruj "świeże" wyceny
// =========================================================================

// ---------- USTAWIENIA (wpisz swoje) ----------
$SITE_URL = getenv('CS_SITE_URL') ?: 'https://cs-manager.onrender.com';
$TOKEN    = getenv('CS_SYNC_TOKEN') ?: 'WKLEJ_TUTAJ_TOKEN';   // ten sam co SYNC_TOKEN w Render
$STEAM    = getenv('CS_STEAM_BASE') ?: 'https://steamcommunity.com';
$DELAY    = 6;      // sekundy przerwy między kontami (żeby Steam nie blokował)
$FRESH    = 3600;   // konta wycenione krócej niż tyle sekund temu pomijamy (użyj --force)
// ----------------------------------------------

if (!function_exists('curl_init')) {
    exit("Brak rozszerzenia curl w PHP. W XAMPP: odkomentuj ';extension=curl' w php.ini.\n");
}
if ($TOKEN === 'WKLEJ_TUTAJ_TOKEN' || strlen($TOKEN) < 20) {
    exit("Wpisz token w pliku (zmienna \$TOKEN) - taki sam jak SYNC_TOKEN w Render.\n");
}

function http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 90): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) CS-Manager-Sync/1.0',
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
    }
    $resp = curl_exec($ch);
    $res = ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => $resp === false ? '' : $resp, 'error' => curl_error($ch)];
    curl_close($ch);
    return $res;
}

function site(string $method, string $path, ?array $payload = null): array
{
    global $SITE_URL, $TOKEN;
    $headers = ['X-Sync-Token: ' . $TOKEN, 'Accept: application/json'];
    $body = null;
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($payload);
    }
    $res = http($method, rtrim($SITE_URL, '/') . '/' . $path, $headers, $body);
    $data = json_decode($res['body'], true);
    if ($res['status'] === 0) {
        throw new RuntimeException('Brak połączenia ze stroną: ' . $res['error']);
    }
    if (!is_array($data)) {
        throw new RuntimeException('Strona zwróciła nieprawidłową odpowiedź (HTTP ' . $res['status'] . ').');
    }
    if (empty($data['ok'])) {
        throw new RuntimeException($data['error'] ?? ('Błąd HTTP ' . $res['status']));
    }
    return $data;
}

class SteamRateLimit extends RuntimeException {}

function steamIdFromUrl(string $url): ?string
{
    global $STEAM;
    $url = trim($url);
    if (preg_match('~/profiles/(\d{17})~', $url, $m)) return $m[1];
    if (preg_match('~^\d{17}$~', $url)) return $url;
    if (preg_match('~/id/([A-Za-z0-9_\-]+)~', $url, $m)) {
        $res = http('GET', $STEAM . '/id/' . $m[1] . '/?xml=1');
        if ($res['status'] === 429) throw new SteamRateLimit('Steam: 429 przy odczycie profilu.');
        if (preg_match('~<steamID64>(\d{17})</steamID64>~', $res['body'], $mm)) return $mm[1];
    }
    return null;
}

// zwraca [market_hash_name => ilość] albo rzuca wyjątek z opisem
function steamInventory(string $steamId): array
{
    global $STEAM;
    $desc = [];
    $assets = [];
    $start = null;

    for ($page = 0; $page < 10; $page++) {
        $url = $STEAM . "/inventory/$steamId/730/2?l=english&count=1000" . ($start ? "&start_assetid=$start" : '');
        $res = http('GET', $url);

        if ($res['status'] === 429) {
            throw new SteamRateLimit('Steam: za dużo zapytań (429).');
        }
        if (in_array($res['status'], [401, 403, 404, 500], true) || trim($res['body']) === 'null') {
            throw new RuntimeException('Ekwipunek prywatny lub niedostępny - ustaw go jako publiczny w ustawieniach prywatności Steam.');
        }
        if ($res['status'] !== 200) {
            throw new RuntimeException('Steam: błąd HTTP ' . $res['status'] . ' ' . $res['error']);
        }
        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            throw new RuntimeException('Steam: nieprawidłowa odpowiedź.');
        }

        foreach ($data['descriptions'] ?? [] as $d) {
            $desc[$d['classid'] . '_' . $d['instanceid']] = $d;
        }
        foreach ($data['assets'] ?? [] as $a) {
            $assets[] = $a;
        }

        if (empty($data['more_items']) || empty($data['last_assetid'])) {
            break;
        }
        $start = $data['last_assetid'];
        sleep(3);
    }

    $items = [];
    foreach ($assets as $a) {
        $d = $desc[$a['classid'] . '_' . $a['instanceid']] ?? null;
        if (!$d || empty($d['marketable']) || empty($d['market_hash_name'])) {
            continue;
        }
        $name = $d['market_hash_name'];
        $items[$name] = ($items[$name] ?? 0) + (int) ($a['amount'] ?? 1);
    }
    return $items;
}

// ---------------- GŁÓWNA CZĘŚĆ ----------------
$filter = null;
$force = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') $force = true;
    else $filter = mb_strtolower($arg);
}

echo "Pobieram listę kont ze strony (jeśli Render spał, może to potrwać ~1 min)...\n";
try {
    $accounts = site('GET', 'sync_accounts.php')['accounts'];
} catch (Throwable $e) {
    exit("BŁĄD: " . $e->getMessage() . "\n");
}

$todo = [];
foreach ($accounts as $acc) {
    if ($filter !== null && mb_strpos(mb_strtolower($acc['name']), $filter) === false) continue;
    if (!$force && $filter === null && !empty($acc['inv_updated_at'])
        && (time() - strtotime($acc['inv_updated_at'])) < $FRESH) {
        continue; // świeżo wyceniane (czas serwera może się różnić o strefę - użyj --force w razie potrzeby)
    }
    $todo[] = $acc;
}

$total = count($todo);
echo "Kont do przetworzenia: $total (wszystkich: " . count($accounts) . ")\n\n";

$ok = 0; $fail = 0; $sum = 0.0;
foreach ($todo as $i => $acc) {
    $label = sprintf('[%d/%d] %s', $i + 1, $total, $acc['name']);

    if (empty($acc['steam_url'])) {
        echo "$label: pomijam - brak linku do profilu Steam.\n";
        continue;
    }

    try {
        $steamId = steamIdFromUrl($acc['steam_url']);
        if (!$steamId) {
            throw new RuntimeException('Nie udało się odczytać SteamID z linku profilu.');
        }
        $items = steamInventory($steamId);
        $r = site('POST', 'receive_inventory.php', ['id' => $acc['id'], 'items' => $items]);
        $ok++;
        $sum += $r['skinport_pln'];
        echo sprintf("%s: %s zł (%d szt.%s)\n", $label, number_format($r['skinport_pln'], 2, ',', ' '), $r['items'],
            $r['unpriced'] ? ', bez wyceny: ' . $r['unpriced'] : '');
    } catch (SteamRateLimit $e) {
        echo "$label: " . $e->getMessage() . "\n";
        echo "\nSteam chwilowo blokuje Twoje IP. Poczekaj 10-15 minut i uruchom skrypt ponownie -\n";
        echo "konta już wycenione zostaną pominięte.\n";
        break;
    } catch (Throwable $e) {
        $fail++;
        echo "$label: BŁĄD - " . $e->getMessage() . "\n";
        try { site('POST', 'receive_inventory.php', ['id' => $acc['id'], 'error' => $e->getMessage()]); } catch (Throwable $e2) {}
    }

    if ($i < $total - 1) sleep($DELAY);
}

echo sprintf("\nGotowe. Wycenione: %d, błędy: %d, suma tej partii: %s zł\n", $ok, $fail, number_format($sum, 2, ',', ' '));
