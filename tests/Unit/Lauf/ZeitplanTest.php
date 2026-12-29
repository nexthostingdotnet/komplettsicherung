<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Lauf;

use OCA\Komplettsicherung\Lauf\Zeitplan;
use PHPUnit\Framework\TestCase;

final class ZeitplanTest extends TestCase {
	private static function zeit(string $t): int {
		return (new \DateTimeImmutable($t, new \DateTimeZone('Europe/Berlin')))->getTimestamp();
	}

	private static function faellig(string $jetzt, string $letzter, string $seit = '2020-01-01', string $uhr = '02:00'): bool {
		return Zeitplan::faellig(self::zeit($jetzt), $letzter === '' ? 0 : self::zeit($letzter), self::zeit($seit), $uhr, new \DateTimeZone('Europe/Berlin'));
	}

	public function testTaeglich(): void {
		self::assertFalse(self::faellig('2026-12-23 01:59', '2026-12-22 02:03'));
		self::assertTrue(self::faellig('2026-12-23 02:00', '2026-12-22 02:03'));
		self::assertFalse(self::faellig('2026-12-23 23:00', '2026-12-23 02:01'));
	}

	public function testVersaeumtesWirdEinmalNachgeholt(): void {
		self::assertTrue(self::faellig('2026-12-23 14:00', '2026-12-18 02:00'));
		self::assertFalse(self::faellig('2026-12-23 14:05', '2026-12-23 14:00'));
	}

	public function testEinschaltenLoestNichtSofortAus(): void {
		self::assertFalse(self::faellig('2026-12-23 14:00', '', '2026-12-23 13:00'));
		self::assertTrue(self::faellig('2026-12-24 02:00', '', '2026-12-23 13:00'));
	}

	public function testFalscheUhrBlockiertNicht(): void {
		self::assertTrue(self::faellig('2026-12-23 02:05', '2031-01-01 02:00'));
	}

	public function testZeitumstellung(): void {
		// 29.03.2026: 02:30 gibt es nicht. 25.10.2026: 02:30 gibt es zweimal, gesichert wird einmal
		self::assertTrue(self::faellig('2026-03-29 03:31', '2026-03-28 02:30', '2020-01-01', '02:30'));
		$n = 0;
		$letzter = self::zeit('2026-10-24 02:30');
		for ($t = self::zeit('2026-10-25 00:00'); $t < self::zeit('2026-10-26 00:00'); $t += 300) {
			if (Zeitplan::faellig($t, $letzter, 0, '02:30', new \DateTimeZone('Europe/Berlin'))) {
				$letzter = $t;
				$n++;
			}
		}
		self::assertSame(1, $n);
		self::assertSame(self::zeit('2026-10-26 02:30'), Zeitplan::naechsterTermin(self::zeit('2026-10-25 12:00'), '02:30', new \DateTimeZone('Europe/Berlin')));
	}
}
