<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Datenbank;

use OCA\Komplettsicherung\Datenbank\Dezimalzahl;
use OCA\Komplettsicherung\Datenbank\Spalte;
use OCA\Komplettsicherung\Datenbank\Tabelle;
use OCA\Komplettsicherung\Datenbank\Umsetzung;
use OCA\Komplettsicherung\Datenbank\Verbindung;
use OCA\Komplettsicherung\Datenbank\Zeilenform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Derselbe Wert sieht je nach Datenbank anders aus. Der Prüfwert gleicht nur das an, was wirklich dasselbe bedeutet. */
final class WerteTest extends TestCase {
	private static function spalte(string $art): Spalte {
		return match ($art) {
			'char' => new Spalte('w', Spalte::TEXT, 'char(40)', 40, festeLaenge: true),
			'varchar' => new Spalte('w', Spalte::TEXT, 'varchar(40)', 40),
			'dezimal' => new Spalte('w', Spalte::DEZIMAL, 'decimal(20,6)', 0, [20, 6]),
			'gleit' => new Spalte('w', Spalte::GLEIT, 'double', 64),
			'json' => new Spalte('w', Spalte::JSON, 'json'),
			'zeit' => new Spalte('w', Spalte::ZEITPUNKT, 'datetime'),
		};
	}

	private static function pruefwert(string $art, int|float|string|null $w): string {
		return (new Zeilenform(new Tabelle('t', [self::spalte($art)])))->pruefwert([$w]);
	}

	/** @return iterable<string, array{string, int|float|string|null, int|float|string|null}> */
	public static function gleiche(): iterable {
		yield 'CHAR von PostgreSQL aufgefüllt' => ['char', str_pad('abc', 40), 'abc'];
		yield 'CHAR leer' => ['char', str_repeat(' ', 40), ''];
		yield 'Exponent' => ['dezimal', '-1.0e-6', '-0.000001'];
		yield 'Nullen am Ende' => ['dezimal', '12.500000', 12.5];
		yield 'minus null' => ['dezimal', '-0.000000', 0];
		yield 'Gleitkomma minus null' => ['gleit', -0.0, 0.0];
		yield 'JSON in anderer Reihenfolge' => ['json', '{"b":1,"a":[1,2]}', '{"a": [1, 2], "b": 1}'];
	}

	#[DataProvider('gleiche')]
	public function testGleicheBedeutung(string $art, int|float|string|null $a, int|float|string|null $b): void {
		self::assertSame(self::pruefwert($art, $a), self::pruefwert($art, $b));
	}

	/** @return iterable<string, array{string, int|float|string|null, int|float|string|null}> */
	public static function verschiedene(): iterable {
		yield 'CHAR, Leerzeichen vorn' => ['char', ' abc', 'abc'];
		yield 'CHAR, anderer Umbruch' => ['char', "abc\t", 'abc'];
		yield 'CHAR, ein Zeichen' => ['char', 'abd', 'abc'];
		yield 'VARCHAR behält Leerzeichen' => ['varchar', 'abc ', 'abc'];
		yield 'leer und NULL' => ['varchar', '', null];
		yield 'Dezimal, letzte Stelle' => ['dezimal', '12345678901234.123456', '12345678901234.123457'];
		yield 'Dezimal, Vorzeichen' => ['dezimal', '-0.000001', '0.000001'];
		yield 'Dezimal, Zehnerpotenz' => ['dezimal', '1.0e-6', '1.0e-5'];
		yield 'Gleitkomma, letztes Bit' => ['gleit', 0.1 + 0.2, 0.3];
		yield 'JSON, leere Liste und leeres Objekt' => ['json', '[]', '{}'];
		yield 'JSON, Reihenfolge der Liste' => ['json', '[1,2]', '[2,1]'];
		yield 'Zeit, eine Sekunde' => ['zeit', '2026-12-23 10:00:00', '2026-12-23 10:00:01'];
		yield '4-Byte-Zeichen' => ['varchar', '😀', '😁'];
	}

	#[DataProvider('verschiedene')]
	public function testVerfaelschungFaelltAuf(string $art, int|float|string|null $a, int|float|string|null $b): void {
		self::assertNotSame(self::pruefwert($art, $a), self::pruefwert($art, $b));
	}

	/** @return iterable<string, array{array<string, string>}> */
	public static function einstellungen(): iterable {
		yield 'siebzehn Stellen' => [['serialize_precision' => '17', 'precision' => '17']];
		yield 'sechs Stellen' => [['serialize_precision' => '6', 'precision' => '6']];
		yield 'andere Kodierung' => [['default_charset' => 'ISO-8859-1', 'date.timezone' => 'Asia/Kathmandu']];
	}

	/** @param array<string, string> $werte */
	private static function mitIni(array $werte, callable $f): mixed {
		$vorher = [];
		$ort = setlocale(LC_ALL, '0');
		foreach ($werte as $k => $w) {
			$vorher[$k] = ini_set($k, $w);
			self::assertNotFalse($vorher[$k], $k);
		}
		setlocale(LC_ALL, 'de_DE.UTF-8', 'de_DE', 'C.utf8');
		try {
			return $f();
		} finally {
			setlocale(LC_ALL, (string)$ort);
			foreach ($vorher as $k => $w) {
				ini_set($k, (string)$w);
			}
		}
	}

	/** Gesichert wird auf einem Server, geholt auf einem anderen: Was in der php.ini steht, darf an keiner Zahl etwas ändern */
	#[DataProvider('einstellungen')]
	public function testKeineEinstellungAendertEinenWert(array $werte): void {
		$t = new Tabelle('t', [self::spalte('gleit'), new Spalte('d', Spalte::DEZIMAL, 'numeric'), new Spalte('x', Spalte::TEXT, 'text'), new Spalte('j', Spalte::JSON, 'json')]);
		$zahlen = [0.1, 0.1 + 0.2, 1 / 3, 5.0, -0.0, 1.0e25, 1.0e-7, 5.0e-324, PHP_FLOAT_MAX, 1234567.891, 1766480400.1234];
		mt_srand(5);
		for ($i = 0; $i < 300; $i++) {
			$zahlen[] = mt_rand() / 7 * 10.0 ** mt_rand(-20, 20);
		}
		$zeilen = array_map(static fn (float $f): array => [$f, $f, 'ä/"' . "\u{2028}", '{"b":[0.1,1e25,2.50,{}],"a/ä":{"1":[],"x":null}}'], $zahlen);
		$schreiben = static fn (): array => array_map(static fn (array $z): array => (new Zeilenform($t))->schreiben($z), $zeilen);
		$form = static fn (array $json): array => array_map(static function (array $x) use ($t): array {
			$f = new Zeilenform($t);
			$w = $f->lesen($x[0])[0];
			return [$w, $f->pruefwert($w), (new Umsetzung($t, $t, Verbindung::MYSQL, Verbindung::PGSQL))->zeile($w, [])];
		}, $json);
		$hier = $schreiben();
		$dort = self::mitIni($werte, $schreiben);
		self::assertSame($hier, $dort, 'gesichert');
		$geholt = $form($hier);
		self::assertSame($geholt, self::mitIni($werte, static fn (): array => $form($hier)), 'geholt');
		foreach ($zahlen as $i => $f) {
			self::assertSame([$f, $f], [$geholt[$i][0][0], $geholt[$i][0][1]], 'genau dieselbe Zahl');
			self::assertSame($hier[$i][1], $geholt[$i][1]);
		}
	}

	/** So stand es bisher in jeder Sicherung, die mit der Vorgabe von PHP entstand: Sie bleibt lesbar. */
	public function testSchreibweiseBleibt(): void {
		$t = new Tabelle('t', [new Spalte('g', Spalte::GLEIT, 'double', 64), self::spalte('json')]);
		$j = '{"b":[0.10,1e25,-0.0,3.0,"ä/\\u2028"],"a":{},"1":[],"":null}';
		$z = (new Zeilenform($t))->schreiben([5.0, $j]);
		self::assertSame('[5.0,' . json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ']', $z[0]);
		$json = '{"":null,"1":[],"a":{},"b":[0.1,1.0e+25,-0.0,3.0,"ä\/\u2028"]}';
		$json = str_replace(['-0.0', '3.0'], ['-0', '3'], $json);
		self::assertSame(hash('sha256', '1:5;' . strlen($json) . ':' . $json . ';', true), $z[1]);
	}

	/** @return iterable<string, array{string, ?string}> */
	public static function zahlen(): iterable {
		yield 'klein' => ['-1.0e-6', '-0.000001'];
		yield 'groß' => ['1.5E+20', '150000000000000000000'];
		yield 'Nullen' => ['-00.500', '-0.5'];
		yield 'null' => ['-0.0', '0'];
		yield 'keine Zahl' => ['abc', null];
		yield 'NaN' => ['NaN', null];
	}

	#[DataProvider('zahlen')]
	public function testDezimalzahl(string $roh, ?string $rein): void {
		self::assertSame($rein, Dezimalzahl::rein($roh));
	}

	/** @return iterable<string, array{0: string, 1: Spalte, 2: Spalte, 3: int|float|string, 4: int|float|string|null, 5: bool, 6?: string}> Ziel, Spalten, Wert, erwartet, genau, Quelle */
	public static function umgesetzte(): iterable {
		$d = self::spalte('dezimal');
		$g = self::spalte('gleit');
		yield 'Dezimal passt in SQLite' => [Verbindung::SQLITE, $d, $d, '-0.000001', -1.0e-6, true];
		yield 'Dezimal passt nicht in SQLite' => [Verbindung::SQLITE, $d, $d, '12345678901234.123456', 12345678901234.123, false];
		yield 'Exponent nach PostgreSQL' => [Verbindung::PGSQL, $d, $d, -1.0e-6, '-0.000001', true];
		yield 'zu viele Stellen' => [Verbindung::MYSQL, $d, $d, '0.0000004', '0', false];
		yield 'zu groß' => [Verbindung::MYSQL, $d, $d, '1e20', '99999999999999.999999', false];
		yield 'NaN nach MariaDB' => [Verbindung::MYSQL, $g, $g, NAN, null, false];
		yield 'CHAR aus PostgreSQL' => [Verbindung::MYSQL, self::spalte('char'), self::spalte('char'), str_pad('abc', 40), 'abc', true];
		yield 'CHAR aus SQLite' => [Verbindung::MYSQL, self::spalte('char'), self::spalte('char'), 'abc  ', 'abc', false, Verbindung::SQLITE];
		yield 'CHAR aus SQLite, volle Länge' => [Verbindung::PGSQL, self::spalte('char'), self::spalte('char'), str_pad('abc', 40), 'abc', false, Verbindung::SQLITE];
		yield 'VARCHAR nach CHAR' => [Verbindung::PGSQL, self::spalte('varchar'), self::spalte('char'), 'abc ', 'abc', false, Verbindung::MYSQL];
		yield 'CHAR aus SQLite nach VARCHAR' => [Verbindung::MYSQL, self::spalte('char'), self::spalte('varchar'), 'abc ', 'abc ', true, Verbindung::SQLITE];
		$wahr = new Spalte('w', Spalte::WAHR, 'BOOLEAN');
		yield 'leerer Text als Wahrheitswert' => [Verbindung::MYSQL, $wahr, $wahr, '', 0, false, Verbindung::SQLITE];
		yield 'false als Wahrheitswert' => [Verbindung::MYSQL, $wahr, $wahr, 'false', 0, true, Verbindung::SQLITE];
		$z = self::spalte('zeit');
		$tag = new Spalte('w', Spalte::DATUM, 'date');
		yield 'Jahr 0 nach PostgreSQL' => [Verbindung::PGSQL, $z, $z, '0000-05-06 07:08:09', '0001-01-01 00:00:00', false, Verbindung::MYSQL];
		yield 'Tag im Jahr 0 nach PostgreSQL' => [Verbindung::PGSQL, $tag, $tag, '0000-05-06', '0001-01-01', false, Verbindung::MYSQL];
		yield 'Jahr 0 nach MariaDB' => [Verbindung::MYSQL, $z, $z, '0000-05-06 07:08:09', '0000-05-06 07:08:09', true, Verbindung::SQLITE];
		yield 'Jahr 0 durch die Zeitzone' => [Verbindung::PGSQL, $z, $z, '0001-01-01 00:30:00+02', '0001-01-01 00:00:00', false, Verbindung::SQLITE];
		yield 'Jahr 10000 durch die Zeitzone' => [Verbindung::MYSQL, $z, $z, '9999-12-31 23:30:00-02', '9999-12-31 23:59:59', false, Verbindung::PGSQL];
		yield 'unmögliche Zeitzone' => [Verbindung::PGSQL, $z, $z, '2026-01-01 00:00:00+99:99', null, false, Verbindung::SQLITE];
		$j = self::spalte('json');
		$tief = static fn (int $n): string => str_repeat('[', $n) . str_repeat(']', $n);
		yield 'JSON, gerade noch flach genug' => [Verbindung::MYSQL, $j, $j, $tief(31), $tief(31), true];
		yield 'JSON, zu tief für MariaDB' => [Verbindung::MYSQL, $j, $j, $tief(32), '"' . $tief(32) . '"', false];
		yield 'JSON, nur für PHP gültig' => [Verbindung::PGSQL, $j, $j, '{"a": True}', '"{\\"a\\": True}"', false, Verbindung::SQLITE];
		yield 'JSON, große Buchstaben nur im Text' => [Verbindung::PGSQL, $j, $j, '{"A\\"B": [1E5, "TRUE", true]}', '{"A\\"B": [1E5, "TRUE", true]}', true, Verbindung::SQLITE];
		yield 'JSON, tief für PostgreSQL' => [Verbindung::PGSQL, $j, $j, $tief(100), $tief(100), true, Verbindung::MYSQL];
		yield 'zu langer Text' => [Verbindung::PGSQL, self::spalte('varchar'), self::spalte('varchar'), str_repeat('ü', 41), str_repeat('ü', 40), false];
		yield 'Null-Byte nach PostgreSQL' => [Verbindung::PGSQL, self::spalte('varchar'), self::spalte('varchar'), "a\0b", 'ab', false];
	}

	#[DataProvider('umgesetzte')]
	public function testUmsetzungMeldetWasNichtPasst(string $art, Spalte $von, Spalte $nach, int|float|string $w, int|float|string|null $soll, bool $genau, string $quelle = Verbindung::PGSQL): void {
		$u = new Umsetzung(new Tabelle('t', [$von]), new Tabelle('t', [$nach]), $art, $quelle);
		self::assertSame($soll, $u->zeile([$w], [])[0][0]);
		self::assertNull($u->zeile([null], [])[0][0]);
		self::assertSame($genau ? [] : ['w' => 1], $u->angepasst());
	}
}
