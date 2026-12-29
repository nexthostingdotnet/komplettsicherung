<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Oberflaeche;

use OCA\Komplettsicherung\Lauf\Zeitbudget;
use OCA\Komplettsicherung\Oberflaeche\Pfadtext;
use OCA\Komplettsicherung\Oberflaeche\Suche;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;

final class SucheTest extends Kerntest {
	private string $stand = '';

	protected function setUp(): void {
		parent::setUp();
		foreach (['Fotos/Urlaub/Meer.jpg', 'Fotos/Urlaub/Berge.jpg', 'Fotos/meer-alt.jpg', 'Fotos.txt', 'zuletzt/Ärger im MEER.txt', 'zuletzt/tief/tiefer/meer'] as $n) {
			$this->datei('alice/files/' . $n, $n);
		}
		$this->datei('bob/files/Meer von Bob.txt', 'b');
		$this->einrichten();
		$this->stand = (string)$this->sichere()['stand'];
	}

	/** @return array{list<string>, int} Pfade und Zahl der Anfragen */
	private function alle(string $begriff, string $in, ?int $sekunden): array {
		$pfade = [];
		$ab = null;
		for ($n = 1; $n < 100; $n++) {
			$r = $this->dienst(Suche::class)->suchen($this->stand, $begriff, $in, $ab, new Zeitbudget($sekunden));
			array_push($pfade, ...array_column($r['treffer'], 'pfad'));
			$ab = $r['weiter'];
			if ($ab === null) {
				return [$pfade, $n];
			}
		}
		self::fail('nimmt kein Ende');
	}

	public function testInEinemZugUndInKleinstenStueckenDasselbe(): void {
		$soll = ['daten/alice/files/Fotos/Urlaub/Meer.jpg', 'daten/alice/files/Fotos/meer-alt.jpg', 'daten/alice/files/zuletzt/tief/tiefer/meer', 'daten/alice/files/zuletzt/Ärger im MEER.txt'];
		[$ganz, $einmal] = $this->alle('meer', 'daten/alice/files', null);
		self::assertSame(1, $einmal);
		self::assertEqualsCanonicalizing($soll, $ganz);
		// Budget 0: jede Anfrage schafft genau einen Eintrag
		[$stueckweise, $anfragen] = $this->alle('meer', 'daten/alice/files', 0);
		self::assertSame($ganz, $stueckweise);
		self::assertGreaterThan(10, $anfragen);
		self::assertCount(5, $this->alle('MEER', 'daten', 0)[0]);
		self::assertSame([], $this->alle('gibt es nicht', 'daten', null)[0]);
		self::assertSame(['daten/alice/files/zuletzt/Ärger im MEER.txt'], $this->alle('ÄRGER', 'daten', null)[0]);
	}

	public function testFalscheAnfragen(): void {
		foreach ([[' ', 'daten', null], ['x', '', null], ['x', 'daten/alice', 'daten/bob/files'], ['x', 'daten/../config', null]] as [$begriff, $in, $ab]) {
			try {
				$this->dienst(Suche::class)->suchen($this->stand, $begriff, $in, $ab, new Zeitbudget(null));
				self::fail("$begriff $in");
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testPfadeOhneUtf8(): void {
		foreach (['daten/alice/files/ü.txt', "daten/alice/files/\xFC.txt", 'base64:eHg='] as $roh) {
			$text = Pfadtext::hin($roh);
			self::assertNotFalse(json_encode($text));
			self::assertSame($roh, Pfadtext::her($text));
		}
		self::assertSame('daten/a', Pfadtext::hin('daten/a'));
		self::assertSame('?.txt', Pfadtext::anzeige("\xFC.txt"));
		$this->expectException(\InvalidArgumentException::class);
		Pfadtext::her('base64:***');
	}
}
