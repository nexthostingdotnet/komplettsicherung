<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ablage;

use OCA\Komplettsicherung\Ablage\Aufbewahrung;
use PHPUnit\Framework\TestCase;

final class AufbewahrungTest extends TestCase {
	private const REGELN = ['tage' => 7, 'wochen' => 4, 'monate' => 6];

	/** @return array{id: string, zeit: int, vollstaendig: bool, beschaedigt: bool, lesbar: bool, zukunft: bool} */
	private static function stand(string $zeit, array $mehr = []): array {
		return $mehr + ['id' => $zeit, 'zeit' => (new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')))->getTimestamp(), 'vollstaendig' => true, 'beschaedigt' => false, 'lesbar' => true, 'zukunft' => false];
	}

	/** @return list<string> was bleibt */
	private static function bleibt(array $staende, array $regeln = self::REGELN): array {
		$weg = Aufbewahrung::auswaehlen($staende, $regeln, new \DateTimeZone('Europe/Berlin'))['loeschen'];
		return array_values(array_diff(array_column($staende, 'id'), $weg));
	}

	public function testEinJahrTaeglich(): void {
		$alle = [];
		for ($t = new \DateTimeImmutable('2025-12-23 02:00'), $i = 0; $i < 365; $i++) {
			$alle[] = self::stand($t->modify('-' . $i . ' days')->format('Y-m-d H:i'));
		}
		$b = self::bleibt($alle);
		self::assertSame([
			// 7 Tage
			'2025-12-23 02:00', '2025-12-22 02:00', '2025-12-21 02:00', '2025-12-20 02:00', '2025-12-19 02:00', '2025-12-18 02:00', '2025-12-17 02:00',
			// 4 Wochen (diese, die davor schon oben)
			'2025-12-14 02:00', '2025-12-07 02:00',
			// 6 Monate
			'2025-11-30 02:00', '2025-10-31 02:00', '2025-09-30 02:00', '2025-08-31 02:00', '2025-07-31 02:00',
		], $b);
	}

	public function testDreiNeuesteVollstaendigeBleibenImmer(): void {
		$alle = [self::stand('2025-12-23 03:00', ['vollstaendig' => false]), self::stand('2025-12-23 02:00', ['vollstaendig' => false]),
			self::stand('2025-01-03 02:00'), self::stand('2025-01-02 02:00'), self::stand('2025-01-01 02:00'), self::stand('2024-12-31 02:00')];
		$b = self::bleibt($alle, ['tage' => 1, 'wochen' => 0, 'monate' => 0]);
		self::assertSame(['2025-12-23 03:00', '2025-01-03 02:00', '2025-01-02 02:00', '2025-01-01 02:00'], $b);
	}

	public function testVollstaendigerGehtVorUnvollstaendigem(): void {
		$b = self::bleibt([self::stand('2025-12-23 20:00', ['vollstaendig' => false]), self::stand('2025-12-22 20:00', ['vollstaendig' => false]), self::stand('2025-12-22 02:00'),
			self::stand('2025-12-21 02:00'), self::stand('2025-12-20 02:00'), self::stand('2025-12-19 02:00')], ['tage' => 2, 'wochen' => 0, 'monate' => 0]);
		self::assertContains('2025-12-22 02:00', $b);
		self::assertNotContains('2025-12-22 20:00', $b);
	}

	public function testBeschaedigterVerdraengtKeinenHeilen(): void {
		$kaputt = ['beschaedigt' => true];
		$b = self::bleibt([self::stand('2025-12-23 20:00', $kaputt), self::stand('2025-12-23 02:00'), self::stand('2025-12-22 02:00', $kaputt), self::stand('2025-12-21 02:00', $kaputt),
			self::stand('2025-12-20 02:00'), self::stand('2025-12-19 02:00'), self::stand('2025-12-18 02:00')], ['tage' => 1, 'wochen' => 0, 'monate' => 0]);
		self::assertSame(['2025-12-23 20:00', '2025-12-23 02:00', '2025-12-20 02:00', '2025-12-19 02:00'], $b);
	}

	/** Gibt es keine drei heilen, bleiben trotzdem drei: Vielleicht lassen sich die beschädigten noch heilen */
	public function testDreiBleibenAuchWennKeinerHeilIst(): void {
		$kaputt = ['beschaedigt' => true];
		$alle = [self::stand('2025-12-23 02:00', $kaputt), self::stand('2025-12-22 02:00', $kaputt), self::stand('2025-12-21 02:00', $kaputt), self::stand('2025-12-20 02:00', $kaputt)];
		$regeln = ['tage' => 1, 'wochen' => 0, 'monate' => 0];
		self::assertSame(['2025-12-23 02:00', '2025-12-22 02:00', '2025-12-21 02:00'], self::bleibt($alle, $regeln));
		$alle[] = self::stand('2025-12-19 02:00');
		self::assertSame(['2025-12-23 02:00', '2025-12-22 02:00', '2025-12-19 02:00'], self::bleibt($alle, $regeln));
		self::assertSame(1, Aufbewahrung::auswaehlen($alle, $regeln, new \DateTimeZone('UTC'))['heil']);
	}

	public function testUnlesbareUndZukuenftigeZaehlenNieMit(): void {
		$alle = [self::stand('2030-01-01 00:00', ['zukunft' => true]), self::stand('2025-12-24 00:00', ['lesbar' => false])];
		for ($i = 20; $i > 0; $i--) {
			$alle[] = self::stand(sprintf('2025-12-%02d 02:00', $i));
		}
		$r = Aufbewahrung::auswaehlen($alle, ['tage' => 5, 'wochen' => 0, 'monate' => 0], new \DateTimeZone('UTC'));
		self::assertSame(1, $r['unlesbar']);
		self::assertSame(1, $r['zukunft']);
		self::assertCount(15, $r['loeschen']);
		self::assertNotContains('2030-01-01 00:00', $r['loeschen']);
		self::assertNotContains('2025-12-24 00:00', $r['loeschen']);
	}

	public function testLeereListe(): void {
		self::assertSame([], Aufbewahrung::auswaehlen([], self::REGELN, new \DateTimeZone('UTC'))['loeschen']);
	}
}
