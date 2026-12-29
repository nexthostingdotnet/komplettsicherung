<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\SmbListe;
use PHPUnit\Framework\TestCase;

/** Ausgabe von smbclient 4.19 */
final class SmbListeTest extends TestCase {
	private const LISTE = "  .                                   D        0  Tue Dec 22 23:42:20 2026\n"
		. "  ..                                  D        0  Tue Dec 22 23:42:20 2026\n"
		. "  packs                               D        0  Tue Dec  1 03:04:05 2026\n"
		. "  a.pack                              A   300000  Tue Dec 22 23:42:20 2026\n"
		. "  ohne-merkmal                             12  Tue Dec 22 23:42:20 2026\n"
		. "  mit leer                            A        1  Tue Dec 22 23:42:20 2026\n"
		. "\n\t\t1055762868 blocks of size 1024. 905561812 blocks available\n";

	public function testListe(): void {
		$zeit = gmmktime(23, 42, 20, 12, 22, 2026);
		self::assertSame([
			['name' => 'packs', 'ordner' => true, 'groesse' => 0, 'zeit' => gmmktime(3, 4, 5, 12, 1, 2026)],
			['name' => 'a.pack', 'ordner' => false, 'groesse' => 300000, 'zeit' => $zeit],
			['name' => 'ohne-merkmal', 'ordner' => false, 'groesse' => 12, 'zeit' => $zeit],
		], SmbListe::lesen(self::LISTE));
	}

	public function testPlatz(): void {
		self::assertSame(['frei' => 905561812 * 1024, 'gesamt' => 1055762868 * 1024], SmbListe::platz(self::LISTE));
	}

	public function testAbgebrocheneListe(): void {
		self::assertNull(SmbListe::platz(substr(self::LISTE, 0, 300)));
		self::assertNull(SmbListe::platz(''));
	}
}
