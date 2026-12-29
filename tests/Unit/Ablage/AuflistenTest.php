<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\GeduldigesZiel;
use OCA\Komplettsicherung\Ablage\Namen;
use OCA\Komplettsicherung\Ablage\Wiederholer;
use OCA\Komplettsicherung\Ziel\Speicherziel;
use OCA\Komplettsicherung\Ziel\ZielFehler;
use OCA\Komplettsicherung\Ziel\Zielname;
use PHPUnit\Framework\TestCase;

/** Ein Ziel, das ohne Ende Namen liefert, darf weder den Speicher füllen noch den Lauf festhalten. */
final class AuflistenTest extends TestCase {
	public function testOhneEnde(): void {
		$ziel = $this->createStub(Speicherziel::class);
		$ziel->method('auflisten')->willReturnCallback(static function (string $ordner): \Generator {
			for ($i = 0; ; $i++) {
				yield $ordner . '/' . $i => 1;
			}
		});
		$g = new GeduldigesZiel($ziel, new Wiederholer(static function (float $s): void {
		}));
		foreach ([Namen::STAENDE => 10000, Namen::INDEX => 100000, Namen::LOESCHEN => 100000] as $ordner => $grenze) {
			$zahl = 0;
			try {
				foreach ($g->auflisten($ordner) as $_) {
					$zahl++;
				}
				self::fail('kein Ende');
			} catch (ZielFehler $e) {
				self::assertSame(ZielFehler::SERVER, $e->getMessage());
			}
			self::assertSame($grenze, $zahl);
		}
	}

	public function testLaengeDerNamen(): void {
		self::assertTrue(Zielname::teilGueltig(str_repeat('a', 255)));
		self::assertFalse(Zielname::teilGueltig(str_repeat('a', 256)));
	}
}
