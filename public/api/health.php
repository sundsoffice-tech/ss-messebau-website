<?php
/**
 * S&S Messebau - Health Check Endpoint
 * Returns system health status for monitoring
 */

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Anstoß der Bereinigung (Messdaten nach ihrer Frist, Zähldateien mit
// IP-Bezug): Der Wächter des Hauses ruft diesen Endpunkt regelmäßig ab, deshalb
// läuft sie von hier auch an Tagen ohne Besucher: nach einem vollständigen Lauf
// am selben Tag nicht noch einmal, bei großer Altlast in Teilläufen im Abstand
// von mindestens 60 Sekunden, bis nichts Fälliges mehr da ist; immer erst nach
// dem Ende dieses Skripts. "status" und "checks" hängen davon nicht
// ab: Fehlt die Datei oder scheitert der Lauf, steht das nur im Fehlerprotokoll.
// Sichtbar wird Stillstand in "checks.bereinigung" (unten): "ok" oder
// "ueberfaellig", gelesen aus der Marke des Anstoßes. Lässt sich der Zustand
// nicht bestimmen (Datei fehlt oder ist kaputt), gilt er als überfällig.
$bereinigungZustand = 'ueberfaellig';
try {
    if ((@include_once __DIR__ . '/bereinigung-anstoss.php') !== false
        && function_exists('bereinigungVormerken')) {
        if (function_exists('bereinigungZustand')) {
            $bereinigungZustand = bereinigungZustand();
        }
        bereinigungVormerken();
    }
} catch (\Throwable $e) {
    error_log('Bereinigung: Anstoß aus health.php gescheitert: ' . $e->getMessage());
}

$status = 'ok';
$checks = [];

// Check database connection
try {
    require_once __DIR__ . '/db.php';
    $db = getDB();
    $db->query('SELECT 1');
    $checks['database'] = 'ok';
} catch (Exception $e) {
    $checks['database'] = 'error';
    $status = 'degraded';
}

// Check data directory is writable: echte Schreibprobe. is_writable() prüft nur das Recht am
// Ordner; bei vollem Speicher bliebe das Feld "ok", während etwa die Anmeldung mit 503 antwortet,
// weil sie ihren Versuch nicht zählen kann. Die Probe legt eine Datei neu an, schreibt eine Zeile
// (so viel wie ein Stempel der Anmeldebremse) und entfernt sie wieder. Ihr Name fällt unter das
// Löschmuster rate_limit_*.json der Bereinigung, falls doch einmal eine Probe liegen bleibt.
$dataDir = __DIR__ . '/data';
$checks['data_writable'] = 'error';
try {
    $probeDatei = $dataDir . '/rate_limit_schreibprobe_' . bin2hex(random_bytes(8)) . '.json';
    $probe = @fopen($probeDatei, 'x');
    if ($probe !== false) {
        $probeZeile = time() . "\n";
        if (@fwrite($probe, $probeZeile) === strlen($probeZeile) && @fflush($probe)) {
            $checks['data_writable'] = 'ok';
        }
        fclose($probe);
        @unlink($probeDatei);
    }
} catch (\Throwable $e) {
    // bleibt "error"
}
if ($checks['data_writable'] !== 'ok') {
    $status = 'degraded';
}

// Zustand des KI-Chats: "frei" oder "deckel_erreicht" (Tagesdeckel aus
// chat.php für heute verbraucht, der Chat antwortet allen bis Mitternacht
// Europe/Berlin mit 429). Der Wächter auf sunds-hub prüft auf "chat": "frei"
// (Ziel "Messebau-Website KI-Chat" in ops/sunds-hub/eintragen.py), damit das
// Haus einen geschlossenen Chat bemerkt.
// Hier steht nur der Zustand, nie die Zahl: Der Endpunkt ist öffentlich, und
// die Zahl zeigte Mitbewerbern den Anfragefluss. Die Zahlen liest der
// angemeldete Admin über chat.php?tageszahlen=1.
// "status" bleibt dabei "ok": Ein geschlossener Chat ist keine Störung der
// Website, das Ziel "Messebau-Website API/Datenbank" soll deshalb nicht rot werden.
// Gelesen wird ohne Sperre, damit Abrufe dieses öffentlichen Endpunkts den
// Zähler des Chats nicht aufhalten können. chat.php schreibt "anzahl" und
// "deckel" in die Datei; fehlt sie oder ist sie von gestern, ist der Chat frei.
$checks['chat'] = 'frei';
$chatStand = json_decode((string)@file_get_contents($dataDir . '/chat_tagesdeckel.json'), true);
$chatHeute = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
if (is_array($chatStand)
    && ($chatStand['tag'] ?? null) === $chatHeute
    && is_int($chatStand['anzahl'] ?? null)
    && is_int($chatStand['deckel'] ?? null)
    && $chatStand['deckel'] > 0
    && $chatStand['anzahl'] >= $chatStand['deckel']) {
    $checks['chat'] = 'deckel_erreicht';
}

// Die PHP-Fassung steht hier absichtlich nicht mehr: Der Endpunkt ist
// öffentlich, und die genaue Fassung sagt einem Angreifer, welche bekannten
// Lücken er probieren kann. Gelesen hat das Feld niemand (der Wächter auf
// sunds-hub prüft nur die Zeichenketten zu "status", "database" und "chat",
// siehe ops/sunds-hub/eintragen.py).

// Timestamp
$checks['timestamp'] = gmdate('c');

// Bereinigung: "ok" oder "ueberfaellig" (letzter vollständiger Lauf länger als
// zwei Tage her, siehe bereinigungZustand() in bereinigung-anstoss.php). Der
// Wächter auf sunds-hub prüft auf "bereinigung": "ok" mit einem eigenen Ziel
// (ops/sunds-hub/eintragen.py). "status" und der HTTP-Status bleiben davon
// unberührt: Wer die Bereinigung von außen aufhält, soll damit nicht den
// Alarm für API und Datenbank auslösen können. Hier steht nur der Zustand,
// keine Zahl und kein Zeitpunkt.
$checks['bereinigung'] = $bereinigungZustand;

// Statistik: "ok", "menge", "deckel" oder "zaehler" (statistikZustand() in
// statistik-zaehler.php). "zaehler": Eine Zähldatei von collect.php (Gesamtdeckel
// oder Anteil je Adresse) ist nicht nutzbar oder war es in der letzten halben
// Stunde, collect.php antwortet dann mit 503 und speichert nichts. "deckel": Der
// Gesamtdeckel war in mehreren Minuten einer halben Stunde erreicht, in dieser
// Zeit fehlen der Statistik Ereignisse. "menge": Heute sind ungewöhnlich viele
// Ereignisse angenommen, es fehlt nichts. Wie bei der Bereinigung bleiben "status" und der
// HTTP-Status davon unberührt, und hier steht nur der Zustand, keine Zahl
// (die Zahlen sieht der angemeldete Admin in analytics-status.php). Gelesen
// wird ohne Sperre und ohne Schreiben. Lässt sich der Zustand nicht bestimmen
// (Datei fehlt oder ist kaputt), gilt er als "zaehler".
$statistikZustand = 'zaehler';
try {
    if ((@include_once __DIR__ . '/statistik-zaehler.php') !== false
        && function_exists('statistikZustand')) {
        $statistikZustand = statistikZustand();
    }
} catch (\Throwable $e) {
    error_log('Statistik: Zustand für health.php nicht bestimmbar: ' . $e->getMessage());
}
$checks['statistik'] = $statistikZustand;

echo json_encode([
    'status' => $status,
    'checks' => $checks,
], JSON_PRETTY_PRINT);
