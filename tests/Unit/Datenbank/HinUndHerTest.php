<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Datenbank;

use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\DatenbankRueckholung;
use OCA\Komplettsicherung\Datenbank\DatenbankSicherung;
use OCA\Komplettsicherung\Datenbank\Dump;
use OCA\Komplettsicherung\Datenbank\Einspielort;
use OCA\Komplettsicherung\Datenbank\SchemaLeser;
use OCA\Komplettsicherung\Datenbank\TabellenLeser;
use OCA\Komplettsicherung\Datenbank\Verbindung;
use OCA\Komplettsicherung\Datenbank\VerbindungFabrik;
use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Tests\Echt\TestAblage;
use OCA\Komplettsicherung\Tests\Ordner;
use PHPUnit\Framework\TestCase;

/** Sichern, einspielen, umschalten und zurück mit einer echten SQLite-Datei */
final class HinUndHerTest extends TestCase {
	use Ordner;

	private VerbindungFabrik $fabrik;
	private TestAblage $ablage;
	private string $db;

	protected function setUp(): void {
		$o = $this->ordner();
		$this->db = $o . '/owncloud.db';
		$this->ablage = new TestAblage($o . '/ablage');
		$fabrik = $this->createStub(VerbindungFabrik::class);
		$fabrik->method('art')->willReturn(Verbindung::SQLITE);
		$fabrik->method('praefix')->willReturn('oc_');
		$fabrik->method('datei')->willReturn($this->db);
		$fabrik->method('neu')->willReturnCallback(fn (): Verbindung => Verbindung::sqliteDatei($this->db, 'oc_'));
		$this->fabrik = $fabrik;
		$p = $this->pdo();
		$p->exec('PRAGMA journal_mode = WAL');
		$p->exec("CREATE TABLE oc_leute (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(64) DEFAULT 'x' NOT NULL, bild BLOB, wert DOUBLE)");
		$p->exec('CREATE UNIQUE INDEX leute_name ON oc_leute (name)');
		$p->exec('CREATE TABLE oc_ohne (a VARCHAR(20), b INTEGER)');
		$p->exec('CREATE TABLE oc_paar (a VARCHAR(20) NOT NULL, b INTEGER NOT NULL, c CLOB, PRIMARY KEY (a, b))');
		$p->exec('CREATE TABLE oc_file_locks (id INTEGER PRIMARY KEY NOT NULL)');
		$p->exec('CREATE TABLE andere (id INTEGER PRIMARY KEY NOT NULL)');
		$p->beginTransaction();
		$s = $p->prepare('INSERT INTO oc_leute (name, bild, wert) VALUES (?, ?, ?)');
		for ($i = 0; $i < 700; $i++) {
			$s->bindValue(1, "Jürgen 😀 '\"\\ $i");
			$s->bindValue(2, $i % 3 === 0 ? null : random_bytes(500), \PDO::PARAM_LOB);
			$s->bindValue(3, $i / 7);
			$s->execute();
		}
		$p->commit();
		$p->exec('DELETE FROM oc_leute WHERE id > 690');
		$p->exec("INSERT INTO oc_ohne VALUES ('a', 1), ('a', 1), (NULL, NULL), ('', 0)");
		$p->exec("INSERT INTO oc_paar VALUES ('a', 1, ''), ('a', 2, NULL), ('ä', 1, 'x')");
		$p->exec('INSERT INTO oc_file_locks VALUES (5)');
	}

	private function pdo(): \PDO {
		return new \PDO('sqlite:' . $this->db);
	}

	private function abdruck(): string {
		$p = $this->pdo();
		$aus = [];
		foreach (['oc_leute', 'oc_ohne', 'oc_paar'] as $t) {
			$aus[] = $p->query("SELECT * FROM $t ORDER BY 1, 2")->fetchAll(\PDO::FETCH_NUM);
		}
		return hash('sha256', serialize($aus));
	}

	/** @return array{array<string, mixed>, int} */
	private function sichern(?int $sekunden): array {
		$teile = 0;
		$stand = [];
		do {
			$r = (new DatenbankSicherung($this->fabrik))->schritt($this->ablage, $stand, new Zeitbudget($sekunden));
			$stand = json_decode(json_encode($r['stand'], JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
			self::assertLessThan(20, ++$teile);
		} while (!$r['fertig']);
		self::assertSame($teile === 1, $r['genau']);
		self::assertIsArray($r['ergebnis']);
		return [$r['ergebnis'], $teile];
	}

	private function einspielen(array $ergebnis): Einspielort {
		$dump = Dump::lesen($this->ablage, $ergebnis);
		$ort = Einspielort::fuer($this->fabrik, '0123abcd', array_map(strval(...), array_keys($dump->tabellen)), ['leute', 'ohne', 'paar', 'file_locks']);
		$fertig = [];
		(new DatenbankRueckholung())->einspielen($this->ablage, $dump, $ort, [], [], static function (string $t) use (&$fertig): void {
			$fertig[] = $t;
		});
		self::assertCount(4, $fertig);
		return $ort;
	}

	public function testInEinemStueckUndZurueck(): void {
		$vorher = $this->abdruck();
		[$e] = $this->sichern(null);
		$this->pdo()->exec("UPDATE oc_leute SET name = 'anders' WHERE id = 3");
		$geaendert = $this->abdruck();
		$ort = $this->einspielen($e);
		self::assertSame($geaendert, $this->abdruck(), 'Einspielen ändert die laufende Datenbank nicht');
		$ort->umschalten([]);
		self::assertSame($vorher, $this->abdruck());
		self::assertSame('0', (string)$this->pdo()->query('SELECT COUNT(*) FROM oc_file_locks')->fetchColumn(), 'flüchtiger Inhalt bleibt draußen');
		$this->pdo()->exec("INSERT INTO oc_leute (name) VALUES ('neu')");
		self::assertSame('701', (string)$this->pdo()->query('SELECT MAX(id) FROM oc_leute')->fetchColumn(), 'der Zähler läuft hinter gelöschten Zeilen weiter');
		$ort->umschalten([]);
		$ort->zurueck([]);
		self::assertSame($geaendert, $this->abdruck());
		self::assertSame([], glob($this->db . '.ks*'));
	}

	/** SQLite rechnet Text ungenau in Gleitkommazahlen um; so kämen viele Werte nicht so zurück, wie sie waren. */
	public function testJedeZahlKommtGenauZurueck(): void {
		$p = $this->pdo();
		$p->exec('CREATE TABLE oc_zahlen (id INTEGER PRIMARY KEY NOT NULL, g DOUBLE, d NUMERIC(20, 6), i BIGINT)');
		$bytes = static fn (float $f): string => 'x\'' . bin2hex(pack('E', $f)) . '\'';
		$p->sqliteCreateFunction('zahl', static fn (string $b): float => unpack('E', $b)[1], 1);
		mt_srand(7);
		$werte = [5.0e-324, PHP_FLOAT_MAX, -PHP_FLOAT_MAX, 0.1 + 0.2, 1 / 3, -1.0e-6, 12345678901234.123];
		for ($i = 0; $i < 400; $i++) {
			$werte[] = mt_rand() / 7;
		}
		foreach ($werte as $i => $f) {
			$p->exec("INSERT INTO oc_zahlen VALUES ($i, zahl(" . $bytes($f) . '), zahl(' . $bytes($f) . '), ' . (PHP_INT_MAX - $i) . ')');
		}
		$p = null;
		$alle = fn (): string => serialize($this->pdo()->query('SELECT * FROM oc_zahlen ORDER BY id')->fetchAll(\PDO::FETCH_NUM));
		$vorher = $alle();
		$dump = Dump::lesen($this->ablage, $this->sichern(null)[0]);
		$ort = Einspielort::fuer($this->fabrik, '0123abcd', array_map(strval(...), array_keys($dump->tabellen)), ['leute', 'ohne', 'paar', 'file_locks', 'zahlen']);
		$angepasst = [];
		(new DatenbankRueckholung())->einspielen($this->ablage, $dump, $ort, [], [], static function (string $_, array $werte) use (&$angepasst): void {
			$angepasst += $werte;
		});
		$ort->umschalten([]);
		self::assertSame($vorher, $alle());
		self::assertSame([], $angepasst);
	}

	/** Eine Dezimalzahl ist in SQLite ein float. Als Schlüssel zum Weiterlesen gerundet, fehlten Zeilen, oder sie kämen doppelt. */
	public function testDezimalzahlAlsSchluessel(): void {
		$this->pdo()->exec('CREATE TABLE oc_dez (d NUMERIC(20, 10) PRIMARY KEY NOT NULL) WITHOUT ROWID;
			WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 12000) INSERT INTO oc_dez SELECT 123456789 + i * 0.000001234567 FROM n');
		$db = $this->fabrik->neu();
		foreach (SchemaLeser::fuer($db)->lesen() as $t) {
			if ($t->name === 'dez') {
				// Die Vorgabe von PHP; PHPUnit stellt sie um
				$vorher = ini_set('precision', '14');
				$n = array_map(static fn (array $z): string => serialize($z[0]), iterator_to_array((new TabellenLeser($db, $t, 'oc_dez'))->lesen(), false));
				ini_set('precision', (string)$vorher);
				self::assertSame([12000, 12000], [count($n), count(array_unique($n))]);
				return;
			}
		}
		self::fail('Tabelle fehlt');
	}

	/** kill -9 zwischen zwei Handgriffen: Der nächste Aufruf räumt auf, was der vorige liegen ließ, und nichts anderes */
	public function testResteNachAbbruch(): void {
		$vorher = $this->abdruck();
		[$e] = $this->sichern(null);
		$neu = $this->db . '.ksneu-0123abcd';
		$kopie = $this->db . '.ksvorher-0123abcd';
		$fremd = $this->db . '.ksvorher-ffffffff';
		file_put_contents($fremd, 'gehört jemand anderem');

		$ort = $this->einspielen($e);
		$ort->umschalten([]);
		touch($neu . '.angelegt');
		$ort->umschalten([]);
		self::assertSame([$kopie, $fremd], glob($this->db . '.ks*'), 'nach dem Umbenennen abgebrochen');
		self::assertFileExists($kopie);

		copy($this->db, $neu . '.verworfen');
		$ort->zurueck([]);
		copy($this->db, $neu . '.verworfen');
		$ort->zurueck([]);
		self::assertSame([$fremd], glob($this->db . '.ks*'), 'beim Zurück nach dem Umbenennen abgebrochen');

		$ort = $this->einspielen($e);
		self::assertTrue(link($this->db, $kopie));
		$ort->zurueck([]);
		self::assertSame([$fremd], glob($this->db . '.ks*'), 'beim Umschalten vor dem Umbenennen abgebrochen');
		self::assertSame($vorher, $this->abdruck());
	}

	public function testInVielenTeilen(): void {
		$vorher = $this->abdruck();
		[$e, $teile] = $this->sichern(0);
		self::assertGreaterThan(1, $teile);
		$this->einspielen($e)->umschalten([]);
		self::assertSame($vorher, $this->abdruck());
	}

	public function testOhneWal(): void {
		$this->pdo()->exec('PRAGMA journal_mode = DELETE');
		$vorher = $this->abdruck();
		[$e] = $this->sichern(null);
		$this->einspielen($e)->umschalten([]);
		self::assertSame($vorher, $this->abdruck());
	}

	public function testVeraenderteSicherungWirdAbgelehnt(): void {
		[$e] = $this->sichern(null);
		foreach ($e['tabellen'] as &$t) {
			if ($t['name'] === 'paar') {
				$t['pruefsumme'] = str_repeat('0', strlen($t['pruefsumme']));
			}
		}
		unset($t);
		$vorher = $this->abdruck();
		try {
			$this->einspielen($e);
			self::fail('nicht abgelehnt');
		} catch (DatenbankFehler $f) {
			self::assertSame(DatenbankFehler::PRUEFSUMME, $f->getMessage());
			self::assertSame('paar', $f->stelle());
		}
		self::assertSame($vorher, $this->abdruck());
	}

	public function testFalscheZeilenzahl(): void {
		[$e] = $this->sichern(null);
		foreach ($e['tabellen'] as &$t) {
			$t['zeilen'] += $t['name'] === 'ohne' ? 1 : 0;
		}
		unset($t);
		$this->expectExceptionMessage(DatenbankFehler::ZEILENZAHL);
		$this->einspielen($e);
	}
}
