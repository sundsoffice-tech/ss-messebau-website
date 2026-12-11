<?php
/**
 * S&S Messebau - Notfall-Zugang zum Admin-Bereich über das Netz
 *
 * Zweck: Das Passwort des Admin-Benutzers neu setzen, ohne SSH-Kennwort.
 * Der Weg ist ein einmaliges, langes Zeichen (TOKEN). Ohne das richtige Zeichen
 * antwortet die Datei mit Status 404 und dem Text "Nicht gefunden.".
 *
 * Aufrufe:
 *   ?token=...            zeigt die Benutzernamen
 *   ?token=...&pw=...     setzt das Passwort (bei mehreren Benutzern zusätzlich &name=...)
 *   ?token=...&login=1    meldet sofort an und leitet in den Admin-Bereich
 *
 * Der neue Hash hat dieselben Kosten wie in auth.php (10), damit die Anmeldung
 * gleich lange rechnet. Ein neuer Hash beendet alle offenen Sitzungen.
 */

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex');

/**
 * Zeichen, das den Weg öffnet. Es steht NICHT im Quelltext, weil das Repository
 * öffentlich ist: Gültig ist allein der Inhalt von data/notfall-zeichen-2026-12.txt.
 * Die Datei liegt neben der Datenbank, ist nicht versioniert und überlebt Deploys.
 *
 * Fehlt die Datei oder hat ihr Inhalt nicht genau die Form TOKEN_MUSTER (40 kleine
 * Hex-Zeichen, so wie ?neu und der Befehl unten sie würfeln), ist der Weg zu: Jede
 * Anfrage bekommt 404. Die Form lässt kein von Hand getipptes Wort zu und auch nicht
 * die frühere Erstausstattung (die hatte 32 Zeichen).
 *
 * Vom 17.11. bis 11.12.2026 galt ohne Datei eine Erstausstattung aus dem Quelltext;
 * die stand damit im öffentlichen Repository und in seinem Verlauf und gilt nie mehr.
 * Mit ihr ließ sich über ?neu auch die damalige Datei data/notfall-token.txt
 * schreiben. Was dort liegt, kann also von einem Fremden stammen: Deshalb trägt die
 * Datei seit 11.12.2026 einen neuen Namen, und die alte wird nicht mehr gelesen.
 *
 * Ein neues Zeichen legt an, wer am Server angemeldet ist (siehe
 * admin-passwort-setzen.sh für den Weg ohne Netz). Erst in eine Zwischendatei, damit
 * bei einem Fehler keine halbe Datei liegt; eine leere oder kaputte Datei heißt nur,
 * dass der Weg zu bleibt:
 *   cd domains/sunds-messebau.de/public_html/api && umask 077 \
 *     && openssl rand -hex 20 > data/notfall-zeichen.neu \
 *     && mv data/notfall-zeichen.neu data/notfall-zeichen-2026-12.txt
 *
 * Diese Änderung nicht zurücknehmen (kein git revert): Das brächte die öffentliche
 * Erstausstattung zurück. Stört der Weg, wird diese Datei ganz entfernt.
 */
const TOKEN_DATEI = __DIR__ . '/data/notfall-zeichen-2026-12.txt';
const TOKEN_MUSTER = '/\A[0-9a-f]{40}\z/';
const PASSWORT_MIN_BYTES = 12;
const PASSWORT_MAX_BYTES = 72;

function abbruch(string $meldung, int $code = 400): void
{
    http_response_code($code);
    echo $meldung, "\n";
    exit;
}

/** Gültiges Zeichen: nur aus der Datei. Leer heißt: Der Weg ist zu. */
function gueltigesToken(): string
{
    if (is_file(TOKEN_DATEI)) {
        $inhalt = trim((string) @file_get_contents(TOKEN_DATEI));
        if (preg_match(TOKEN_MUSTER, $inhalt) === 1) {
            return $inhalt;
        }
    }
    return '';
}

$gegeben = (string) ($_GET['token'] ?? '');
$gueltig = gueltigesToken();
if ($gueltig === '' || $gegeben === '' || !hash_equals($gueltig, $gegeben)) {
    abbruch('Nicht gefunden.', 404);
}

require_once __DIR__ . '/config.php';

// Neues Zeichen würfeln (nur mit gültigem Zeichen erreichbar). Ab dann gilt nur noch das neue.
if (isset($_GET['neu'])) {
    $neues = bin2hex(random_bytes(20));
    if (@file_put_contents(TOKEN_DATEI, $neues . "\n") === false) {
        abbruch('Die Datei ' . TOKEN_DATEI . ' ließ sich nicht schreiben.', 500);
    }
    echo "Neues Zeichen gesetzt. Das alte gilt nicht mehr.\n", $neues, "\n";
    exit;
}

if (!is_file(DB_PATH)) {
    abbruch('Die Datenbank der Website wurde nicht gefunden.', 500);
}

try {
    $db = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout=5000');
    $admins = $db->query('SELECT id, username, display_name FROM admin_users ORDER BY id')->fetchAll();
} catch (Throwable $e) {
    abbruch('Datenbank nicht lesbar: ' . $e->getMessage(), 500);
}

if (count($admins) === 0) {
    abbruch('Es gibt keinen Admin-Benutzer.', 500);
}

// Kurzweg in den Admin-Bereich: Sitzung hier aufbauen und weiterleiten.
if (isset($_GET['login'])) {
    require_once __DIR__ . '/auth.php';

    $name = (string) ($_GET['name'] ?? '');
    $zeile = null;
    foreach ($admins as $kandidat) {
        if ($name === '' || $kandidat['username'] === $name) {
            $zeile = $kandidat;
            break;
        }
    }
    if ($zeile === null) {
        abbruch('Benutzername nicht gefunden.', 400);
    }

    $hashAbruf = $db->prepare('SELECT password_hash FROM admin_users WHERE id = :id');
    $hashAbruf->execute([':id' => (int) $zeile['id']]);
    $hash = (string) $hashAbruf->fetchColumn();

    startSession();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $zeile['id'];
    $_SESSION['username'] = (string) $zeile['username'];
    $_SESSION['display_name'] = (string) ($zeile['display_name'] ?? '');
    $_SESSION['pw_marke'] = sitzungsMarke($hash);

    header('Location: /admin', true, 302);
    exit;
}

$passwort = (string) ($_GET['pw'] ?? '');
if ($passwort === '') {
    $namen = array_column($admins, 'username');
    echo "Benutzer: ", implode(', ', $namen), "\n";
    echo "Zum Setzen: ?token=...&pw=<neues Passwort>", count($namen) > 1 ? "&name=<Benutzer>" : '', "\n";
    exit;
}

$name = (string) ($_GET['name'] ?? '');
if ($name === '') {
    if (count($admins) !== 1) {
        abbruch('Mehrere Benutzer, bitte &name= angeben.', 400);
    }
    $name = (string) $admins[0]['username'];
}

$treffer = array_values(array_filter($admins, static fn(array $z): bool => $z['username'] === $name));
if (count($treffer) !== 1) {
    abbruch('Benutzername nicht eindeutig.', 400);
}

if (preg_match('/^[\x20-\x7E]*$/D', $passwort) !== 1) {
    abbruch('Nur ASCII-Zeichen ohne Umlaute verwenden.', 400);
}
if (strlen($passwort) < PASSWORT_MIN_BYTES || strlen($passwort) > PASSWORT_MAX_BYTES) {
    abbruch('Passwort muss 12 bis 72 Zeichen haben.', 400);
}

$id = (int) $treffer[0]['id'];
$hash = password_hash($passwort, PASSWORD_BCRYPT, ['cost' => 10]);
$stmt = $db->prepare("UPDATE admin_users SET password_hash = :hash, updated_at = datetime('now') WHERE id = :id");
$stmt->execute([':hash' => $hash, ':id' => $id]);
if ($stmt->rowCount() !== 1) {
    abbruch('Der Eintrag ließ sich nicht ändern.', 500);
}

$neu = $db->prepare('SELECT password_hash FROM admin_users WHERE id = :id');
$neu->execute([':id' => $id]);
if (!password_verify($passwort, (string) $neu->fetchColumn())) {
    abbruch('Gegenprobe fehlgeschlagen.', 500);
}

echo "OK. Passwort für '", $name, "' gesetzt. Alle alten Sitzungen sind beendet.\n";
