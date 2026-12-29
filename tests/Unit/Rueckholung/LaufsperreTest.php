<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Lauf\Vermietung;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzFehler;
use OCA\Komplettsicherung\Rueckholung\Ganz\Laufsperre;
use OCA\Komplettsicherung\Tests\Hilfe\Kerntest;

final class LaufsperreTest extends Kerntest {
	public function testLaufUndTauschSchliessenSichAus(): void {
		$miete = $this->dienst(Vermietung::class);
		self::assertTrue($miete->nehmen());
		$sperre = new Laufsperre();
		$gemeldet = 0;
		try {
			$sperre->nehmen($this->daten, 'octest', 1, function () use (&$gemeldet): void {
				$gemeldet++;
			});
			self::fail('Es läuft noch etwas');
		} catch (GanzFehler $e) {
			self::assertSame(GanzFehler::SICHERUNG_LAEUFT, $e->getMessage());
		}
		self::assertSame(1, $gemeldet);
		$miete->freigeben();
		$sperre->nehmen($this->daten, 'octest');
		self::assertFalse($miete->nehmen());
		$sperre->freigeben();
		self::assertTrue($miete->nehmen());
		$miete->freigeben();
	}

	public function testOhneArbeitsordner(): void {
		(new Laufsperre())->nehmen($this->daten, 'nochnie');
		self::assertDirectoryDoesNotExist($this->daten . '/appdata_nochnie');
	}
}
