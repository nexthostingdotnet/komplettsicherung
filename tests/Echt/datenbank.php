<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Datenbankteil an einer echten Test-Nextcloud ausprobieren:
 *   php datenbank.php <web-ordner> tabellen                    legt ungewöhnliche Tabellen an (fremde App, gleiches Präfix)
 *   php datenbank.php <web-ordner> ohne-eigen                  nimmt weg, was nur dieselbe Datenbankart genau kennt
 *   php datenbank.php <web-ordner> sichern <ablage> [budget]   Dump, Budget in Sekunden je Aufruf (0 = sofort um)
 *   php datenbank.php <web-ordner> pruefen <ablage>            Dump in neue Tabellen einspielen, prüfen, wieder wegwerfen
 *   php datenbank.php <web-ordner> tauschen <ablage>           einspielen und umschalten
 *   php datenbank.php <web-ordner> zurueck <ablage>            umschalten, Tabellen ändern wie ein Upgrade, wieder zurück
 *   php datenbank.php <web-ordner> last <sekunden>            schreibt dauernd Umbuchungen in drei Tabellen
 *   php datenbank.php <web-ordner> last-pruefen <ablage>       passen die drei Tabellen im Dump zusammen?
 *   php datenbank.php <web-ordner> million | last-weg          Tabelle mit 1 Mio. Zeilen anlegen | Lasttabellen löschen
 */

use OCA\Komplettsicherung\Datenbank\BlockZeilen;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\DatenbankRueckholung;
use OCA\Komplettsicherung\Datenbank\DatenbankSicherung;
use OCA\Komplettsicherung\Datenbank\Dump;
use OCA\Komplettsicherung\Datenbank\Einspielort;
use OCA\Komplettsicherung\Datenbank\SchemaLeser;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Echt\TestAblage;

define('OC_CONSOLE', 1);
[, $web, $was] = $argv;
require $web . '/lib/base.php';
\OC::$server->get(\OCP\App\IAppManager::class)->loadApp('komplettsicherung');
require __DIR__ . '/TestAblage.php';
$fabrik = \OCP\Server::get(VerbindungFabrik::class);
$start = microtime(true);
$messen = static function (string $text) use ($start): void {
	printf("%s: %.1f s, Spitze %.0f MB\n", $text, microtime(true) - $start, memory_get_peak_usage(true) / 1048576);
};

try {
	if ($was === 'tabellen') {
		$db = $fabrik->neu();
		$db->sitzung(true);
		$p = $db->praefix;
		$liste = (require __DIR__ . '/tabellen.php')($db->art, $p);
		foreach ($liste as $sql) {
			$db->ausfuehren($sql);
		}
		$alle = '';
		for ($i = 0; $i < 256; $i++) {
			$alle .= chr($i);
		}
		$s = $db->vorbereiten("INSERT INTO {$p}fremd_lob (id, daten, notiz) VALUES (?, ?, ?)");
		foreach ([1 => $alle, 2 => '', 3 => random_bytes(9 * 1024 * 1024), 4 => str_repeat("\0", 5000)] as $id => $daten) {
			$s->bindValue(1, $id, PDO::PARAM_INT);
			$s->bindValue(2, $daten, PDO::PARAM_LOB);
			$s->bindValue(3, "Größe 😀 \"'\\ \u{2028} " . strlen($daten));
			$s->execute();
		}
		$messen(count($liste) . ' Befehle');
	} elseif ($was === 'ohne-eigen') {
		$db = $fabrik->neu();
		foreach (['eigen', 'typen'] as $t) {
			$db->ausfuehren("DROP TABLE IF EXISTS {$db->praefix}fremd_$t");
		}
	} elseif ($was === 'last') {
		// Umbuchungen: Summe aller Konten bleibt 0, und zaehler.wert ist immer die Zahl der Buchungen
		$db = $fabrik->neu();
		$db->sitzung(true);
		$p = $db->praefix;
		foreach (['a_konto', 'm_buchung', 'z_zaehler'] as $t) {
			$db->ausfuehren("DROP TABLE IF EXISTS {$p}last_$t");
		}
		$db->ausfuehren("CREATE TABLE {$p}last_a_konto (id INT NOT NULL PRIMARY KEY, stand INT NOT NULL)");
		$db->ausfuehren("CREATE TABLE {$p}last_m_buchung (id INT NOT NULL PRIMARY KEY, von INT NOT NULL, text VARCHAR(500))");
		$db->ausfuehren("CREATE TABLE {$p}last_z_zaehler (id INT NOT NULL PRIMARY KEY, wert INT NOT NULL)");
		$db->ausfuehren("INSERT INTO {$p}last_z_zaehler VALUES (1, 0)");
		for ($i = 0; $i < 200; $i++) {
			$db->ausfuehren("INSERT INTO {$p}last_a_konto VALUES (?, 0)", [$i]);
		}
		if ($db->art === 'sqlite') {
			$db->ausfuehren('PRAGMA busy_timeout = 20000');
		}
		$ende = microtime(true) + (float)$argv[3];
		for ($n = 1; microtime(true) < $ende; $n++) {
			$db->ausfuehren($db->art === 'sqlite' ? 'BEGIN IMMEDIATE' : ($db->art === 'mysql' ? 'START TRANSACTION' : 'BEGIN'));
			$db->ausfuehren("UPDATE {$p}last_a_konto SET stand = stand - 1 WHERE id = ?", [random_int(0, 99)]);
			$db->ausfuehren("INSERT INTO {$p}last_m_buchung VALUES (?, 1, ?)", [$n, str_repeat('x', 400)]);
			$db->ausfuehren("UPDATE {$p}last_a_konto SET stand = stand + 1 WHERE id = ?", [random_int(100, 199)]);
			$db->ausfuehren("UPDATE {$p}last_z_zaehler SET wert = wert + 1");
			$db->festschreiben();
		}
		$messen(($n - 1) . ' Buchungen');
	} elseif ($was === 'last-pruefen') {
		$ablage = new TestAblage($argv[3]);
		$dump = Dump::lesen($ablage, json_decode((string)file_get_contents($argv[3] . '/ergebnis.json'), true));
		$lesen = static function (string $t) use ($ablage, $dump): array {
			return array_map(static fn (string $z): array => json_decode($z, true),
				iterator_to_array(BlockZeilen::lesen($ablage, 't', $dump->inhalte[$t]['bloecke']), false));
		};
		$summe = array_sum(array_column($lesen('last_a_konto'), 1));
		$buchungen = count($lesen('last_m_buchung'));
		$zaehler = $lesen('last_z_zaehler')[0][1];
		echo ($summe === 0 && $buchungen === $zaehler ? 'stimmig' : 'NICHT stimmig') . ": Summe $summe, Buchungen $buchungen, Zähler $zaehler\n";
	} elseif ($was === 'million') {
		$db = $fabrik->neu();
		$db->sitzung(true);
		$t = $db->praefix . 'last_million';
		$db->ausfuehren("DROP TABLE IF EXISTS $t");
		$db->ausfuehren("CREATE TABLE $t (id " . match ($db->art) {
			'mysql' => 'BIGINT AUTO_INCREMENT PRIMARY KEY',
			'pgsql' => 'BIGSERIAL PRIMARY KEY',
			default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
		} . ', pfad VARCHAR(4000), name VARCHAR(250), etag VARCHAR(40), groesse BIGINT, mtime BIGINT)');
		$db->beginnen();
		$s = $db->vorbereiten("INSERT INTO $t (pfad, name, etag, groesse, mtime) VALUES " . implode(', ', array_fill(0, 500, '(?, ?, ?, ?, ?)')));
		for ($i = 0; $i < 2000; $i++) {
			$w = [];
			for ($j = 0; $j < 500; $j++) {
				$h = md5((string)($i * 500 + $j));
				array_push($w, "files/Ordner $i/$h/Dokument größer $j.pdf", "Dokument größer $j.pdf", $h, $i * $j, 1790000000 + $j);
			}
			$s->execute($w);
		}
		$db->festschreiben();
		$db->ausfuehren("CREATE INDEX {$t}_etag ON $t (etag)");
		$messen('1 Mio. Zeilen angelegt');
	} elseif ($was === 'last-weg') {
		$db = $fabrik->neu();
		foreach (['a_konto', 'm_buchung', 'z_zaehler', 'million'] as $t) {
			$db->ausfuehren("DROP TABLE IF EXISTS {$db->praefix}last_$t");
		}
	} elseif ($was === 'sichern') {
		$ablage = new TestAblage($argv[3]);
		$sicherung = \OCP\Server::get(DatenbankSicherung::class);
		$stand = [];
		$n = 0;
		do {
			$r = $sicherung->schritt($ablage, $stand, new Zeitbudget(isset($argv[4]) ? (int)$argv[4] : null));
			$stand = json_decode(json_encode($r['stand'], JSON_THROW_ON_ERROR), true);
			$n++;
		} while (!$r['fertig']);
		file_put_contents($argv[3] . '/ergebnis.json', json_encode($r['ergebnis'], JSON_THROW_ON_ERROR));
		$d = Dump::lesen($ablage, $r['ergebnis']);
		$messen(sprintf('Dump in %d Teilen, genau=%s, %d Tabellen, %d Zeilen, %.1f MB, Blöcke neu %d / schon da %d', $n,
			json_encode($r['genau']), count($d->tabellen), $d->zeilen(), $d->bytes() / 1e6, $ablage->geschrieben, $ablage->vorhanden));
		foreach ($r['ergebnis']['hinweise'] as $h) {
			echo '  Hinweis ' . $h['art'] . ': ' . $h['tabelle'] . "\n";
		}
	} else {
		$ablage = new TestAblage($argv[3]);
		$dump = Dump::lesen($ablage, json_decode((string)file_get_contents($argv[3] . '/ergebnis.json'), true));
		$db = $fabrik->neu();
		$db->sitzung(false);
		$probe = $db->maskiert($fabrik->praefix() . 'ks_probe');
		if ($was === 'zurueck') {
			// Nicht in der Sicherung, aber jetzt da
			$db->ausfuehren("CREATE TABLE $probe (id INTEGER PRIMARY KEY)");
			$db->ausfuehren("INSERT INTO $probe VALUES (7)");
		}
		$jetzt = [];
		foreach (SchemaLeser::fuer($db)->lesen() as $t) {
			$jetzt[$t->name] = $t;
		}
		$db->schliessen();
		$ort = Einspielort::fuer($fabrik, bin2hex(random_bytes(4)), array_keys($dump->tabellen), array_keys($jetzt));
		$r = new DatenbankRueckholung();
		$n = 0;
		$fremd = $r->einspielen($ablage, $dump, $ort, $jetzt, [], static function () use (&$n): void {
			$n++;
		});
		$messen("$n Tabellen eingespielt und geprüft");
		foreach ($r->hinweise() as $h) {
			echo '  Hinweis ' . $h['art'] . ': ' . $h['tabelle'] . "\n";
		}
		if ($was === 'zurueck') {
			\OCP\Server::get(\OCP\IDBConnection::class)->close();
			$ort->umschalten($fremd);
			$db = $fabrik->neu();
			$db->sitzung(false);
			$db->ausfuehren("CREATE TABLE $probe (id INTEGER PRIMARY KEY)");
			$db->ausfuehren('DROP TABLE ' . $db->maskiert($fabrik->praefix() . 'privacy_admins'));
			$db->schliessen();
			$ort->zurueck(array_map(static fn ($t): array => $t->fremdschluessel, $jetzt));
			$db = $fabrik->neu();
			$db->sitzung(false);
			$danach = [];
			foreach (SchemaLeser::fuer($db)->lesen() as $t) {
				$danach[$t->name] = $t;
			}
			$inhalt = $db->wert("SELECT id FROM $probe");
			$db->ausfuehren("DROP TABLE $probe");
			$db->schliessen();
			ksort($jetzt);
			ksort($danach);
			if ($inhalt !== '7' || array_keys($jetzt) !== array_keys($danach)) {
				fwrite(STDERR, "FEHLER: nach dem Zurück fehlt etwas\n");
				exit(1);
			}
			$messen('umgeschaltet, Tabellen geändert und alles zurück');
		} elseif ($was === 'tauschen') {
			\OCP\Server::get(\OCP\IDBConnection::class)->close();
			$ort->umschalten($fremd);
			$messen('umgeschaltet');
		} else {
			$ort->zurueck([]);
		}
	}
} catch (DatenbankFehler $e) {
	fwrite(STDERR, 'DatenbankFehler ' . $e->getMessage() . ' ' . $e->stelle() . "\n" . $e->getTraceAsString() . "\n");
	exit(1);
}
