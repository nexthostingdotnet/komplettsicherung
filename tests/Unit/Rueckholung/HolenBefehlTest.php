<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Command\Holen;
use OCA\Komplettsicherung\Lauf\Laufablage;
use OCA\Komplettsicherung\Lauf\Laufdienst;
use OCA\Komplettsicherung\Lauf\LaufFehler;
use OCA\Komplettsicherung\Rueckholung\Dateien\Rueckhollauf;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzText;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;
use Symfony\Component\Console\Tester\CommandTester;

/** Auf der Befehlszeile stehen Sätze, keine Codes. */
final class HolenBefehlTest extends Kerntest {
	/** @param list<array{code: string, zahl: int, beispiele: list<string>}> $hinweise */
	private function ausgabe(array $hinweise): string {
		$dienst = $this->createStub(Laufdienst::class);
		$dienst->method('holen')->willReturn(1);
		$laeufe = $this->createStub(Laufablage::class);
		$laeufe->method('lesen')->willReturn(['id' => 1, 'aufgabe' => Laufablage::HOLEN, 'ausloeser' => 'occ', 'zustand' => Laufablage::FERTIG, 'begonnen' => 1, 'geaendert' => 1, 'beendet' => 1, 'naechster' => 0,
			'versuche' => 0, 'abstuerze' => 0, 'abbruch' => false, 'fehler' => null, 'stand_name' => null, 'ergebnis' => ['zaehler' => ['dateien' => 0, 'bytes' => 0], 'hinweise' => $hinweise]]);
		$t = new CommandTester(new Holen($this->sprachen(), $dienst, $laeufe));
		self::assertSame(1, $t->execute(['stand' => 's', 'pfade' => ['daten/alice']]));
		return $t->getDisplay();
	}

	public function testSaetzeStattCodes(): void {
		$codes = array_filter((new \ReflectionClass(Rueckhollauf::class))->getConstants(), static fn (mixed $c): bool => is_string($c) && str_starts_with($c, 'holen_'));
		self::assertGreaterThan(6, count($codes));
		foreach ($codes as $code) {
			foreach ([1, 3] as $zahl) {
				$aus = $this->ausgabe([['code' => $code, 'zahl' => $zahl, 'beispiele' => ['daten/alice/files/a.txt']]]);
				self::assertStringNotContainsString('holen_', $aus);
				self::assertStringNotContainsString('{count}', $aus);
				self::assertMatchesRegularExpression('/\b' . $zahl . '\b/', $aus);
				self::assertStringContainsString('daten/alice/files/a.txt', $aus);
			}
		}
		self::assertStringContainsString('3 files are damaged in the backup and were not restored. Try an older backup.', $this->ausgabe([['code' => 'holen_daten_beschaedigt', 'zahl' => 3, 'beispiele' => []]]));
	}

	public function testUnbekannterStand(): void {
		$dienst = $this->createStub(Laufdienst::class);
		$dienst->method('holen')->willReturn(1);
		$laeufe = $this->createStub(Laufablage::class);
		$laeufe->method('lesen')->willReturn(['id' => 1, 'aufgabe' => Laufablage::HOLEN, 'ausloeser' => 'occ', 'zustand' => Laufablage::FEHLER, 'begonnen' => 1, 'geaendert' => 1, 'beendet' => 1, 'naechster' => 0,
			'versuche' => 0, 'abstuerze' => 0, 'abbruch' => false, 'fehler' => LaufFehler::KEIN_STAND, 'stand_name' => null, 'ergebnis' => []]);
		$t = new CommandTester(new Holen($this->sprachen(), $dienst, $laeufe));
		self::assertSame(1, $t->execute(['stand' => 's', 'pfade' => ['daten/alice']]));
		self::assertStringContainsString('There is no backup with this ID in the storage.', $t->getDisplay());
		self::assertStringContainsString('occ komplettsicherung:liste', $t->getDisplay());
		self::assertStringNotContainsString('Restored', $t->getDisplay());
	}

	/** Jede Art von Hinweis aus der Datenbank, auch künftige */
	public function testHinweiseZurDatenbank(): void {
		$arten = [];
		foreach (glob(__DIR__ . '/../../../lib/Datenbank/*.php') ?: [] as $datei) {
			preg_match_all("/->hinweis\\('([a-z_]+)'/", (string)file_get_contents($datei), $m);
			$arten = [...$arten, ...$m[1]];
		}
		$arten = array_unique($arten);
		self::assertGreaterThan(5, count($arten));
		foreach ($arten as $art) {
			$text = GanzText::hinweis($this->sprachen()->get(''), ['art' => $art, 'tabelle' => 'oc_x']);
			self::assertMatchesRegularExpression('/ \([A-Z ]{4,}\)\.$/', $text);
		}
	}
}
