<?php
// Wycena jest teraz odświeżana skryptem sync_inventories.php uruchamianym na komputerze
// (Steam blokuje serwer Render). Ten plik został zostawiony tylko jako informacja.
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'error' => 'Odświeżanie robi skrypt sync_inventories.php na komputerze.']);
