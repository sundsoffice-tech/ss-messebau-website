// @vitest-environment node
import { describe, it, expect } from 'vitest'
import { readFileSync } from 'node:fs'
import { spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { resolve } from 'node:path'

// Wächter für den Notfall-Zugang zum Admin-Bereich (public/api/admin-notfall.php).
// Das Repository ist öffentlich. Ein Zeichen, das im Quelltext steht, kennt deshalb jeder,
// und vom 17.11. bis 11.12.2026 öffnete genau so eines ("Erstausstattung") den Admin-Bereich,
// solange auf dem Server keine eigene Zeichendatei lag. Seitdem gilt allein die nicht
// versionierte Datei data/notfall-zeichen-2026-12.txt; fehlt sie, ist der Weg zu. Die alte
// Datei data/notfall-token.txt wird nicht mehr gelesen, weil sie sich mit dem öffentlichen
// Zeichen schreiben ließ.
//
// Drei Stufen:
// 1. Am Text, immer: In der Datei steht keine lange Hex-Folge und kein Rückfall auf einen
//    festen Wert, und vor dem Tor wird nichts geladen.
// 2. Prüfsumme über das Tor, immer: Jede Änderung vom Anfang der Datei bis zum Ende des
//    neu-Zweigs (alles, was bis zum Tor läuft) macht diesen Fall rot. Das ist Absicht. Wer das Tor ändert, lässt den Zeugen
//    und eine Rotprobe (Mutanten des Tors, jeder muss rot werden) laufen und trägt erst dann
//    die neue Prüfsumme ein. Fehlerklassen, die der Zeuge nicht sieht (zusammengesetzte
//    Werte, loser Vergleich), fängt nur diese Stufe.
// 3. Am Verhalten, mit echtem PHP (scripts/zeugen/admin-notfall-zeuge.php): Ohne gültige
//    Zeichendatei wird jedes Zeichen abgewiesen, auch jede Zeichenkette aus dem Quelltext,
//    und hinter dem Tor läuft dabei kein Code.
//    In der CI (GitHub-Runner bringen PHP mit) ist diese Stufe Pflicht; fehlt PHP dort,
//    ist der Fall rot statt übersprungen.

const wurzel = resolve(__dirname, '../../..')
const datei = resolve(wurzel, 'public/api/admin-notfall.php')
const zeuge = resolve(wurzel, 'scripts/zeugen/admin-notfall-zeuge.php')
// Zeilenenden vereinheitlichen: Unter Windows checkt Git die Datei mit CRLF aus.
const quelltext = readFileSync(datei, 'utf8').replace(/\r\n/g, '\n')

const TOR_ANFANG = '<?php'
const TOR_ENDE = 'if (!is_file(DB_PATH))'
const TOR_SHA256 = 'e794b617d091dd024bfc45cd826c2b634b5e11a86452085502149db3dad5ddd8'

const phpDa = spawnSync('php', ['-v'], { encoding: 'utf8' }).status === 0
const inCi = process.env.CI === 'true'

describe('admin-notfall.php: kein Zeichen im Quelltext', () => {
  it('enthält keine Hex-Folge ab 32 Zeichen', () => {
    expect(quelltext).not.toMatch(/[0-9a-fA-F]{32,}/)
  })

  it('kennt keinen Rückfall auf einen festen Wert', () => {
    expect(quelltext).not.toMatch(/ERSTSATZ/)
    // gueltigesToken() gibt genau zweimal etwas zurück: den Inhalt der Datei oder nichts.
    const funktion = quelltext.match(/function gueltigesToken\(\): string\s*\{[\s\S]*?\n\}/)
    expect(funktion).not.toBeNull()
    const rueckgaben = [...funktion![0].matchAll(/return\s+([^;]+);/g)].map((m) => m[1].trim())
    expect(rueckgaben).toEqual(['$inhalt', "''"])
  })

  it('nimmt als Zeichen nur genau 40 kleine Hex-Zeichen an', () => {
    expect(quelltext).toContain("const TOKEN_MUSTER = '/\\A[0-9a-f]{40}\\z/';")
    expect(quelltext).toContain('if (preg_match(TOKEN_MUSTER, $inhalt) === 1) {')
  })

  it('liest nicht mehr die alte Zeichendatei', () => {
    const name = quelltext.match(/const TOKEN_DATEI = __DIR__ \. '\/data\/([A-Za-z0-9._-]+)';/)
    expect(name).not.toBeNull()
    expect(name![1]).not.toBe('notfall-token.txt')
  })

  it('weist ohne gültiges Zeichen ab, bevor etwas anderes geladen wird', () => {
    const pruefung = quelltext.indexOf("$gueltig === ''")
    expect(pruefung).toBeGreaterThan(-1)
    // Kommentare zählen nicht: Dort darf das Wort "require" stehen.
    const ohneKommentare = quelltext
      .slice(0, pruefung)
      .replace(/\/\*[\s\S]*?\*\//g, '')
      .replace(/^\s*\/\/.*$/gm, '')
    expect(ohneKommentare).not.toMatch(/\b(require|include)(_once)?\b/)
  })

  it('würfelt ein neues Zeichen aus 20 Zufallsbytes', () => {
    const neuZweig = quelltext.match(/if \(isset\(\$_GET\['neu'\]\)\) \{[\s\S]*?\n\}/)
    expect(neuZweig).not.toBeNull()
    expect(neuZweig![0]).toContain('$neues = bin2hex(random_bytes(20));')
  })
})

describe('admin-notfall.php: Prüfsumme über das Tor', () => {
  it('das Tor ist unverändert seit der letzten Prüfung mit Zeuge und Rotprobe', () => {
    const anfang = quelltext.indexOf(TOR_ANFANG)
    const ende = quelltext.indexOf(TOR_ENDE)
    expect(anfang, 'Vor dem ersten <?php darf nichts stehen: Es läge außerhalb der Prüfsumme.').toBe(0)
    expect(ende).toBeGreaterThan(anfang)
    const summe = createHash('sha256').update(quelltext.slice(anfang, ende), 'utf8').digest('hex')
    expect(
      summe,
      'Das Tor wurde geändert. Zeuge und Rotprobe laufen lassen, dann TOR_SHA256 nachziehen.'
    ).toBe(TOR_SHA256)
  })
})

describe('admin-notfall.php: Verhalten mit echtem PHP', () => {
  it('PHP ist in der CI vorhanden', () => {
    if (inCi) {
      expect(phpDa, 'In der CI muss PHP da sein, sonst läuft der Zeuge nicht').toBe(true)
    }
  })

  // Der Zeuge startet mehrere hundert PHP-Prozesse; die Vorgabe von 5 s je Fall reicht nicht.
  it.runIf(phpDa)('der Zeuge besteht alle Fälle', () => {
    const lauf = spawnSync('php', [zeuge, datei], { encoding: 'utf8', timeout: 240_000 })
    expect(lauf.stdout + lauf.stderr).toContain('ZEUGE GUT')
    expect(lauf.status).toBe(0)
  }, 250_000)
})
