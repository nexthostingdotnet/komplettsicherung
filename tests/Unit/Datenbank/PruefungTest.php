<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Datenbank;

use OCA\Komplettsicherung\Datenbank\Ausdruck;
use OCA\Komplettsicherung\Datenbank\DatenbankFehler;
use OCA\Komplettsicherung\Datenbank\Fremdschluessel;
use OCA\Komplettsicherung\Datenbank\Name;
use OCA\Komplettsicherung\Datenbank\Spalte;
use OCA\Komplettsicherung\Datenbank\Tabelle;
use OCA\Komplettsicherung\Datenbank\Zeilensumme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Was aus einer fremden Sicherung kommt, darf nie als SQL durchgehen. */
final class PruefungTest extends TestCase {
	/** @return iterable<string, array{string}> */
	public static function boeseNamen(): iterable {
		yield 'leer' => [''];
		yield 'Anführung' => ['a"; DROP TABLE x; --'];
		yield 'Akzent' => ['a`b'];
		yield 'Null' => ["a\0b"];
		yield 'Zeile' => ["a\nb"];
		yield 'zu lang' => [str_repeat('a', 129)];
		yield 'Umbruch am Ende' => ["abc\n"];
	}

	#[DataProvider('boeseNamen')]
	public function testNamenWerdenAbgelehnt(string $name): void {
		$this->expectException(DatenbankFehler::class);
		Name::pruefen($name);
	}

	/** @return iterable<string, array{string, bool}> */
	public static function ausdruecke(): iterable {
		yield 'Rechnung' => ['(`a` + 1) * 2', true];
		yield 'Funktion' => ["lower(concat(name, ' x'))", true];
		yield 'Text mit Semikolon' => ["'a;b'", false];
		yield 'Unterabfrage' => ['(SELECT 1)', false];
		yield 'fremde Funktion' => ['pg_read_file(name)', false];
		yield 'maskierte Funktion' => ['"pg_sleep"(5)', false];
		yield 'Schema davor' => ['pg_catalog.pg_sleep(5)', false];
		yield 'Kommentar' => ['a -- b', false];
		yield 'Kommentar 2' => ['a /* b */', false];
		yield 'Klammer zu viel' => ['a) , (b', false];
		yield 'Umlenkung' => ['a INTO b', false];
		yield 'offener Text' => ["'a", false];
	}

	#[DataProvider('ausdruecke')]
	public function testAusdruecke(string $sql, bool $gut): void {
		self::assertSame($gut, Ausdruck::erlaubt($sql));
	}

	public function testTabelleMitDoppelterSpalte(): void {
		$this->expectException(DatenbankFehler::class);
		new Tabelle('t', [new Spalte('a', Spalte::GANZ, 'int'), new Spalte('A', Spalte::GANZ, 'int')]);
	}

	public function testTabelleMitFremderMaschine(): void {
		$this->expectException(DatenbankFehler::class);
		new Tabelle('t', [new Spalte('a', Spalte::GANZ, 'int')], maschine: 'FEDERATED');
	}

	public function testUnbekannteSpaltenart(): void {
		$a = (new Spalte('a', Spalte::GANZ, 'int'))->alsArray();
		$a['art'] = 'int); DROP TABLE x';
		$this->expectException(DatenbankFehler::class);
		Spalte::ausArray($a);
	}

	public function testFremdschluesselMitErfundenerAktion(): void {
		$a = (new Fremdschluessel('f', ['a'], 'b', ['c'], 'CASCADE', 'NO ACTION'))->alsArray();
		self::assertEquals($a, Fremdschluessel::ausArray($a)->alsArray());
		foreach ($a as $k => $w) {
			if ($w === 'CASCADE') {
				$a[$k] = 'CASCADE; DROP TABLE x';
			}
		}
		$this->expectException(DatenbankFehler::class);
		Fremdschluessel::ausArray($a);
	}

	public function testSummeHaengtNichtAnDerReihenfolgeAberAnDerZahl(): void {
		$summe = static function (string ...$w): string {
			$s = new Zeilensumme();
			array_map(static fn (string $x) => $s->dazu(hash('sha256', $x, true)), $w);
			return $s->hex();
		};
		self::assertSame($summe('a', 'b', 'c'), $summe('c', 'a', 'b'));
		self::assertNotSame($summe('a', 'b'), $summe('a', 'b', 'b'));
		self::assertNotSame($summe('a', 'a'), $summe('b', 'b'));
		$s = new Zeilensumme($summe('a', 'b'));
		$s->dazu(hash('sha256', 'c', true));
		self::assertSame($summe('a', 'b', 'c'), $s->hex(), 'aus einem Zwischenstand fortgesetzt');
	}
}
