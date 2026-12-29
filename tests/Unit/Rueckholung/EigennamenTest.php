<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Rueckholung;

use OCA\Komplettsicherung\Quelle\Ausschluss;
use OCA\Komplettsicherung\Quelle\Eigennamen;
use OCA\Komplettsicherung\Rueckholung\Ganz\GanzRueckholung;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/** Sichern und Zurückholen müssen über dieselben Namen gleich entscheiden, sonst geht dazwischen etwas verloren. */
final class EigennamenTest extends TestCase {
	public function testZurueckholenLaesstNichtsAusWasGesichertWird(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('oc1');
		$k = new \ReflectionClass(GanzRueckholung::class);
		$r = $k->newInstanceWithoutConstructor();
		$k->getProperty('config')->setValue($r, $config);
		$bleibt = $k->getMethod('bleibt');
		$a = new Ausschluss('/daten', 'oc1', 'owncloud.db', []);
		$eigene = Eigennamen::kennung('0a1b2c3d');
		$zahl = 0;
		foreach (['anna', 'anna.log', 'team.log.1', 'log.gz', 'updater-anna', 'updater-oc1', 'komplettsicherung-test', 'komplettsicherung-vorher-x', 'komplettsicherung-rueckholung',
			'komplettsicherung-vorher-' . $eigene, 'komplettsicherung-neu-' . $eigene, 'owncloud.db', 'owncloud.db-wal', 'owncloud.db.ksneu-0a1b2c3d', 'owncloud.dbx', 'index.php', 'index.html'] as $n) {
			foreach ([true, false] as $ordner) {
				$weg = $a->regel('daten', $n, $ordner) !== null;
				$zahl += (int)$weg;
				if (!$ordner && in_array($n, ['index.php', 'index.html'], true)) {
					// legt jeder Server selbst an
					self::assertTrue($bleibt->invoke($r, $n, $ordner, 'owncloud.db'));
					continue;
				}
				self::assertSame($weg, $bleibt->invoke($r, $n, $ordner, 'owncloud.db'), $n . ($ordner ? '/' : ''));
			}
		}
		self::assertSame(9, $zahl);
	}
}
