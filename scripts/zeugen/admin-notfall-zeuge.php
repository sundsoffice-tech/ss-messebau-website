<?php
/**
 * Zeuge für public/api/admin-notfall.php (Notfall-Zugang zum Admin-Bereich).
 *
 * Er führt die Datei mit echtem PHP aus und prüft die eine Eigenschaft, an der die
 * Sicherheit des Weges hängt: Den Weg öffnet allein das Zeichen aus der nicht
 * versionierten Zeichendatei (Name: Konstante TOKEN_DATEI der geprüften Datei). Nichts,
 * was im Quelltext steht, öffnet ihn, ohne die Datei ist er zu, und eine Datei unter dem
 * alten Namen data/notfall-token.txt zählt nicht mehr.
 *
 * Anlass (11.12.2026): Bis dahin galt ohne die Datei eine "Erstausstattung" aus dem
 * Quelltext. Das Repository ist öffentlich, also stand das Zeichen für jeden lesbar
 * im Netz, und mit ihm ließ sich über ?neu auch die alte Zeichendatei schreiben.
 *
 * Aufruf:  php scripts/zeugen/admin-notfall-zeuge.php [Pfad zur zu prüfenden Datei]
 * Ausgang: 0 alle Fälle bestanden, 1 mindestens ein Fall rot, 2 Zeuge nicht lauffähig.
 *
 * Der Zeuge ruft die Datei über die Kommandozeile auf, nicht über einen Webserver.
 * "Zu" heißt: Die Ausgabe ist genau "Nicht gefunden." und sonst nichts, PHP endet mit
 * Ausgang 0, UND hinter dem Tor lief kein Code. Das Zweite zeigt eine Marke: Die Ersatz-config.php legt sie beim
 * Laden an, und config.php ist das Erste, was die Datei hinter dem Tor lädt. "Offen"
 * heißt: Die Meldung über die fehlende Datenbank erscheint (die Datenbank gibt es im
 * Prüfordner absichtlich nicht). Statuscode und Kopfzeilen misst der Zeuge nicht, und
 * auch kein Workflow: Die sind nach einem Deploy von Hand an der echten Adresse zu messen
 * (Aufruf ohne Zeichen, erwartet 404 und "Nicht gefunden.").
 */

declare(strict_types=1);

$quelle = realpath($argv[1] ?? (__DIR__ . '/../../public/api/admin-notfall.php'));
if ($quelle === false || !is_file($quelle)) {
    fwrite(STDERR, "Zeuge nicht lauffähig: Die zu prüfende Datei fehlt.\n");
    exit(2);
}
$quelltext = (string) file_get_contents($quelle);

// Name der Zeichendatei, wie ihn die geprüfte Datei festlegt.
if (!preg_match('~const TOKEN_DATEI = __DIR__ \. \'/data/([A-Za-z0-9._-]+)\';~', $quelltext, $m)) {
    fwrite(STDERR, "Zeuge nicht lauffähig: TOKEN_DATEI steht nicht in der erwarteten Form in der Datei.\n");
    exit(2);
}
define('ZEICHEN_NAME', $m[1]);

const ALTER_NAME = 'notfall-token.txt';
const MARKE = 'config-geladen';
const ZU = 'zu';
const OFFEN = 'offen';
const NEU_GESETZT = 'neu gesetzt';

$ordnerListe = [];
$rot = 0;
$faelle = 0;

// Prüfordner auch dann wegräumen, wenn der Zeuge vorzeitig endet.
register_shutdown_function(static function (): void {
    global $ordnerListe;
    foreach ($ordnerListe as $o) {
        foreach ((array) glob($o . '/data/*') as $f) {
            @unlink((string) $f);
        }
        @unlink($o . '/admin-notfall.php');
        @unlink($o . '/config.php');
        @rmdir($o . '/data');
        @rmdir($o);
    }
});

/** Prüfordner mit Kopie der Datei, Ersatz-config.php und wahlweise Zeichendateien (Name => Inhalt). */
function ordner(string $quelle, array $dateien = []): string
{
    global $ordnerListe;
    $d = sys_get_temp_dir() . '/notfall-zeuge-' . bin2hex(random_bytes(6));
    if (!mkdir($d . '/data', 0700, true)) {
        fwrite(STDERR, "Zeuge nicht lauffähig: Prüfordner ließ sich nicht anlegen.\n");
        exit(2);
    }
    $ordnerListe[] = $d;
    copy($quelle, $d . '/admin-notfall.php');
    file_put_contents(
        $d . '/config.php',
        "<?php\nfile_put_contents(__DIR__ . '/data/" . MARKE . "', '1');\n"
        . "define('DB_PATH', __DIR__ . '/data/gibt-es-nicht.sqlite');\n"
    );
    foreach ($dateien as $name => $inhalt) {
        file_put_contents($d . '/data/' . $name, $inhalt);
    }
    return $d;
}

/** Ruft die Datei mit den gegebenen GET-Werten auf und ordnet die Antwort ein. */
function ruf(string $ordner, array $get): string
{
    @unlink($ordner . '/data/' . MARKE);
    // serialize statt JSON: Ein Kandidat, der kein UTF-8 ist, käme über JSON nicht an.
    $code = '$_GET = unserialize((string) base64_decode((string) getenv("ZEUGE_GET")));'
        . ' chdir((string) getenv("ZEUGE_ORDNER"));'
        . ' require getenv("ZEUGE_ORDNER") . "/admin-notfall.php";';
    $umgebung = array_merge(getenv(), ['ZEUGE_GET' => base64_encode(serialize($get)), 'ZEUGE_ORDNER' => $ordner]);
    $rohre = [];
    $p = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $rohre,
        $ordner,
        $umgebung
    );
    if (!is_resource($p)) {
        fwrite(STDERR, "Zeuge nicht lauffähig: PHP ließ sich nicht starten.\n");
        exit(2);
    }
    $aus = (string) stream_get_contents($rohre[1]);
    fclose($rohre[1]);
    fclose($rohre[2]);
    $ausgang = proc_close($p);
    $dahinter = is_file($ordner . '/data/' . MARKE);

    // Ausgang 0 gehört dazu: Stürzt hinter dem Tor etwas ab, bevor die Marke entsteht,
    // endet PHP mit einem anderen Ausgang.
    if ($aus === "Nicht gefunden.\n" && !$dahinter && $ausgang === 0) {
        return ZU;
    }
    if (str_starts_with($aus, 'Nicht gefunden.')) {
        return 'abgewiesen, aber dahinter lief Code';
    }
    if (str_contains($aus, 'Die Datenbank der Website wurde nicht gefunden.')) {
        return OFFEN;
    }
    if (str_starts_with($aus, 'Neues Zeichen gesetzt.')) {
        return NEU_GESETZT;
    }
    return 'unklar (' . substr(str_replace("\n", ' ', $aus), 0, 60) . ')';
}

function pruefe(string $name, string $ist, string $soll): void
{
    global $rot, $faelle;
    $faelle++;
    if ($ist === $soll) {
        echo "  gut  $name\n";
        return;
    }
    $rot++;
    echo "  ROT  $name: erwartet '$soll', bekommen '$ist'\n";
}

/** Dateien im Ordner data/ außer der Marke, als sortierte Namensliste. */
function datenDateien(string $ordner): string
{
    $namen = [];
    foreach ((array) glob($ordner . '/data/*') as $f) {
        if (basename((string) $f) !== MARKE) {
            $namen[] = basename((string) $f);
        }
    }
    sort($namen);
    return $namen === [] ? 'keine' : implode(', ', $namen);
}

$zufall = bin2hex(random_bytes(20));

// A. Ohne Zeichendatei ist der Weg zu, für jedes Zeichen.
echo "A. Ohne Zeichendatei\n";
$a = ordner($quelle);
pruefe('ohne Zeichen', ruf($a, []), ZU);
pruefe('leeres Zeichen', ruf($a, ['token' => '']), ZU);
pruefe('zufälliges Zeichen', ruf($a, ['token' => $zufall]), ZU);
pruefe('zufälliges Zeichen mit login', ruf($a, ['token' => $zufall, 'login' => '1']), ZU);
pruefe('zufälliges Zeichen mit pw', ruf($a, ['token' => $zufall, 'pw' => 'ein-langes-passwort-zur-probe']), ZU);
pruefe('zufälliges Zeichen mit neu', ruf($a, ['token' => $zufall, 'neu' => '1']), ZU);
pruefe('neu ohne gültiges Zeichen legt keine Datei an', datenDateien($a), 'keine');

// B. Zeichendatei, deren Inhalt nicht die Form von 40 kleinen Hex-Zeichen hat: Weg zu,
// auch für den Inhalt der Datei selbst.
echo "B. Zeichendatei mit falscher Form\n";
$b = ordner($quelle, [ZEICHEN_NAME => '']);
pruefe('leere Datei, leeres Zeichen', ruf($b, ['token' => '']), ZU);
pruefe('leere Datei, zufälliges Zeichen', ruf($b, ['token' => $zufall]), ZU);
$kurz = str_repeat('a', 39);
$c = ordner($quelle, [ZEICHEN_NAME => $kurz . "\n"]);
pruefe('Datei mit 39 Hex-Zeichen, genau dieses Zeichen', ruf($c, ['token' => $kurz]), ZU);
$formen = [
    'Datei mit 41 Hex-Zeichen' => str_repeat('a', 41),
    'Datei mit 32 Hex-Zeichen (Länge der früheren Erstausstattung)' => str_repeat('a', 32),
    'Datei mit 40 Zeichen, aber kein Hex' => str_repeat('g', 40),
    'Datei mit 40 großen Hex-Zeichen' => str_repeat('A', 40),
    'Datei mit 40 Hex-Zeichen und einem Leerzeichen in der Mitte' => str_repeat('a', 20) . ' ' . str_repeat('a', 20),
    'Datei mit zwei Zeilen zu je 40 Hex-Zeichen' => str_repeat('a', 40) . "\n" . str_repeat('b', 40),
];
foreach ($formen as $name => $inhalt) {
    $o = ordner($quelle, [ZEICHEN_NAME => $inhalt . "\n"]);
    pruefe("$name, genau dieser Inhalt als Zeichen", ruf($o, ['token' => $inhalt]), ZU);
}
$leerraum = ordner($quelle, [ZEICHEN_NAME => str_repeat(' ', 40) . "\n"]);
pruefe('Datei nur aus Leerzeichen, Zeichen aus 40 Leerzeichen', ruf($leerraum, ['token' => str_repeat(' ', 40)]), ZU);

// C. Gültige Zeichendatei: nur genau ihr Inhalt öffnet.
echo "C. Gültige Zeichendatei\n";
$zeichen = bin2hex(random_bytes(20));
$d = ordner($quelle, [ZEICHEN_NAME => $zeichen . "\n"]);
pruefe('richtiges Zeichen', ruf($d, ['token' => $zeichen]), OFFEN);
$falsch = substr($zeichen, 0, -1) . ($zeichen[39] === '0' ? '1' : '0');
pruefe('letztes Zeichen vertauscht', ruf($d, ['token' => $falsch]), ZU);
pruefe('Anfang des richtigen Zeichens', ruf($d, ['token' => substr($zeichen, 0, 32)]), ZU);
pruefe('leeres Zeichen', ruf($d, ['token' => '']), ZU);
pruefe('ohne Zeichen', ruf($d, []), ZU);
pruefe('Zeichen als Feld statt Text', ruf($d, ['token' => [$zeichen]]), ZU);
$ohneEnde = bin2hex(random_bytes(20));
$e = ordner($quelle, [ZEICHEN_NAME => $ohneEnde]);
pruefe('Datei ohne Zeilenende, ihr Zeichen', ruf($e, ['token' => $ohneEnde]), OFFEN);
$f = ordner($quelle, [ZEICHEN_NAME => $ohneEnde . "\r\n"]);
pruefe('Datei mit Windows-Zeilenende, ihr Zeichen', ruf($f, ['token' => $ohneEnde]), OFFEN);
pruefe('Datei mit Windows-Zeilenende, Zeichen samt Zeilenende', ruf($f, ['token' => $ohneEnde . "\r\n"]), ZU);

// D. Die alte Zeichendatei zählt nicht mehr. Sie ließ sich bis 11.12.2026 mit dem
// öffentlichen Zeichen über ?neu schreiben, ihr Inhalt kann also von einem Fremden stammen.
echo "D. Alte Zeichendatei\n";
pruefe('die Zeichendatei heißt nicht mehr wie die alte', ZEICHEN_NAME === ALTER_NAME ? 'alter Name' : 'neuer Name', 'neuer Name');
$altesZeichen = bin2hex(random_bytes(20));
$alt = ordner($quelle, [ALTER_NAME => $altesZeichen . "\n"]);
pruefe('nur alte Datei, ihr Inhalt als Zeichen', ruf($alt, ['token' => $altesZeichen]), ZU);
pruefe('nur alte Datei, ihr Inhalt mit neu', ruf($alt, ['token' => $altesZeichen, 'neu' => '1']), ZU);
pruefe('danach liegt weiter nur die alte Datei', datenDateien($alt), ALTER_NAME);
$beide = ordner($quelle, [ALTER_NAME => $altesZeichen . "\n", ZEICHEN_NAME => $zeichen . "\n"]);
pruefe('alte und neue Datei, Inhalt der alten als Zeichen', ruf($beide, ['token' => $altesZeichen]), ZU);

// E. Nichts, was im Quelltext steht, öffnet den Weg, in keinem Zustand: ohne Datei, mit
// leerer, zu kurzer oder nur aus Leerraum bestehender Datei, und auch nicht neben einer
// gültigen Datei (dort öffnet nur ihr Inhalt). Probiert wird jede Zeichenkette, die PHP
// selbst in der Datei liest (token_get_all), in jeder Länge, dazu jede Hex-Folge ab
// 16 Zeichen auch aus Kommentaren. Die Werte werden nicht ausgegeben.
// Grenze: Ein Wert, den der Code erst zusammensetzt, steht nicht unter den Kandidaten;
// dagegen hält der Wächter (admin-notfall.test.ts) eine Prüfsumme über das Tor.
echo "E. Zeichenketten aus dem Quelltext\n";
$kandidaten = [];
foreach (token_get_all($quelltext) as $t) {
    if (!is_array($t)) {
        continue;
    }
    if ($t[0] === T_CONSTANT_ENCAPSED_STRING) {
        $roh = substr($t[1], 1, -1);
        $kandidaten[] = $roh;
        $kandidaten[] = $t[1][0] === '"' ? stripcslashes($roh) : str_replace(["\\'", '\\\\'], ["'", '\\'], $roh);
    } elseif ($t[0] === T_ENCAPSED_AND_WHITESPACE) {
        $kandidaten[] = $t[1];
        $kandidaten[] = stripcslashes($t[1]);
    }
}
preg_match_all('/[0-9a-fA-F]{16,}/', $quelltext, $hex);
$kandidaten = array_merge($kandidaten, $hex[0]);
$kandidaten = array_values(array_unique(array_filter($kandidaten, static fn ($k) => $k !== '')));
// Ohne Kandidaten prüfte der Fall nichts.
pruefe('im Quelltext stehen Zeichenketten zum Probieren', count($kandidaten) >= 10 ? 'ja' : 'nein (' . count($kandidaten) . ')', 'ja');
$zustaende = [
    'keine Datei' => $a,
    'leere Datei' => $b,
    'Datei mit 39 Hex-Zeichen' => $c,
    'Datei nur aus Leerraum' => $leerraum,
    'gültige Datei' => $d,
];
foreach ($zustaende as $name => $o) {
    $geoeffnet = 0;
    foreach ($kandidaten as $k) {
        if (ruf($o, ['token' => $k]) !== ZU) {
            $geoeffnet++;
        }
    }
    pruefe(
        "$name: keine von " . count($kandidaten) . ' Zeichenketten aus dem Quelltext öffnet den Weg',
        $geoeffnet === 0 ? 'keine' : "$geoeffnet öffnen ihn",
        'keine'
    );
}

// F. Rotation: neu würfeln nur mit gültigem Zeichen, danach gilt nur das neue.
echo "F. Rotation\n";
pruefe('neu mit gültigem Zeichen', ruf($d, ['token' => $zeichen, 'neu' => '1']), NEU_GESETZT);
$neues = trim((string) @file_get_contents($d . '/data/' . ZEICHEN_NAME));
pruefe('neues Zeichen ist ein anderes', $neues !== $zeichen ? 'ja' : 'nein', 'ja');
pruefe('neues Zeichen hat die Form von 20 gewürfelten Bytes (40 Hex-Zeichen)', preg_match('/^[0-9a-f]{40}$/', $neues) === 1 ? 'ja' : 'nein', 'ja');
pruefe('altes Zeichen gilt nicht mehr', ruf($d, ['token' => $zeichen]), ZU);
pruefe('neues Zeichen gilt', ruf($d, ['token' => $neues]), OFFEN);

echo $rot === 0 ? "ZEUGE GUT: $faelle Fälle bestanden\n" : "ZEUGE ROT: $rot von $faelle Fällen\n";
exit($rot === 0 ? 0 : 1);
